<?php

namespace Scottboms\Etsy;

use Kirby\Http\Remote;
use Kirby\Cache\FileCache;
use Kirby\Toolkit\Dir;

class EtsyClient
{
	/**
	 * namespaced cache: site/cache/<host>/scottboms/etsy-sdk
	 */
	public static function cache(): FileCache
	{
		$domain = parse_url(kirby()->url('index'), PHP_URL_HOST) ?? 'default';
		$root = kirby()->roots()->cache() . '/' . $domain . '/scottboms/etsy-sdk';

		if (!is_dir($root)) {
			Dir::make($root);
		}
		// prefix '' so keys map to files (eg. tokens.php, shop:123:listings.php)
		return new FileCache([
			'root'   => $root,
			'prefix' => ''
		]);
	}


	/**
	 * etsy v3 api OAuth token endpoint
	 */
	protected static function tokenEndpoint(): string
	{
		return 'https://api.etsy.com/v3/public/oauth/token';
	}


	/**
	 * try to refresh tokens with the stored refresh_token
	 * returns the new token payload (assoc. array) or null on failure
	 */
	protected static function refreshToken(string $clientId, string $refreshToken): ?array
	{
		// form-encoded per etsy request standards
		$resp = Remote::post(static::tokenEndpoint(), [
			'headers' => [
				'Content-Type' => 'application/x-www-form-urlencoded; charset=utf-8',
				'Accept'       => 'application/json',
			],
			'data' => http_build_query([
				'grant_type'    => 'refresh_token',
				'client_id'     => $clientId,
				'refresh_token' => $refreshToken,
			]),
			'timeout' => 30,
		]);

		if ($resp->code() < 200 || $resp->code() >= 300) {
			return null;
		}

		$payload = json_decode($resp->content(), true);
		return is_array($payload) ? $payload : null;
	}


	/**
	 * fetch a valid access token from cache; auto-refresh if expired/expiring
	 * returns the access token string or null
	 *
	 * cache shape expected at key $cacheKey (default 'tokens'):
	 * [
	 *   'access_token'  => '...',
	 *   'refresh_token' => '...',
	 *   'expires_at'    => 1699999999
	 * ]
	 */
	public static function accessToken(): ?string
	{
		$opts      = option('scottboms.etsy-sdk') ?? [];
		$clientId  = $opts['clientId'] ?? '';
		$cacheKey  = $opts['cacheKey'] ?? 'tokens';

		if ($clientId === '') {
			return null;
		}

		$cache = static::cache();
		$data  = $cache->get($cacheKey) ?? [];
		$access  = $data['access_token'] ?? '';
		$refresh = $data['refresh_token'] ?? '';
		$expAt   = $data['expires_at'] ?? 0;

		$now     = time();
		$skew    = 60; // refresh 1 minute before expiry

		// if we have a fresh/enough token, use it
		if ($access !== '' && $expAt > ($now + $skew)) {
			return $access;
		}

		// try to refresh if we have a refresh_token
		if ($refresh !== '') {
			$new = static::refreshToken($clientId, $refresh);
			if (is_array($new)) {
				// etsy returns: access_token, refresh_token, expires_in, token_type
				$data['access_token']  = $new['access_token']  ?? $access;
				$data['refresh_token'] = $new['refresh_token'] ?? $refresh;
				$data['expires_at']    = $now + ($new['expires_in'] ?? 3600);

				$cache->set($cacheKey, $data);
				return $data['access_token'] ?: null;
			}
		}

		// no valid/refreshable token available
		return null;
	}


	/**
	 * minimal "client" for routes
	 * truthy return means you can call etsy; provides headers
	 *
	 * example use:
	 *   if ($c = EtsyClient::client()) {
	 *     $r = Remote::get('https://openapi.etsy.com/v3/application/shops/…', [
	 *       'headers' => $c['headers']
	 *     ]);
	 *   }
	 */
	public static function client(): ?array
	{
		$opts     = option('scottboms.etsy-sdk') ?? [];
		$clientId = $opts['clientId'] ?? '';
		$access   = static::accessToken();

		if ($clientId === '' || $access === null) {
			return null;
		}

		return [
			'access_token' => $access,
			'client_id'    => $clientId,
			'headers'      => [
				'Authorization' => 'Bearer ' . $access,
				'x-api-key'     => $clientId,
				'Accept'        => 'application/json',
			],
		];
	}


	/**
	 * resolve the current shop_id without the sdk:
	 *  - if explicit given, return it
	 *  - else read from cache
	 *  - else GET /v3/application/users/me -> user_id
	 *         GET /v3/application/users/{user_id}/shops → pick first shop_id
	 *    then cache response
	 */
	public static function resolveShopId(?int $explicit = null): int
	{
		if (!empty($explicit)) {
			return $explicit;
		}

		$cache = static::cache();
		$cached = $cache->get('shop_id');
		if (is_numeric($cached) && $cached > 0) {
			return $cached;
		}

		$client = static::client();
		if (!$client) {
			return 0;
		}

		// who am I?
		$me = Remote::get('https://openapi.etsy.com/v3/application/users/me', [
			'headers' => $client['headers'],
			'timeout' => 30,
		]);

		$meData = json_decode($me->content(), true);
		$userId = $meData['user_id'] ?? 0;
		if ($userId <= 0) {
			return 0;
		}

		// fetch shops for this user
		$shops = Remote::get("https://openapi.etsy.com/v3/application/users/{$userId}/shops", [
			'headers' => $client['headers'],
			'timeout' => 30,
			]);

			$shopsData = json_decode($shops->content(), true);
			$shopId = 0;

			// handle either {results:[{shop_id:…},…]} or a single object
			if (is_array($shopsData)) {
				if (isset($shopsData['results']) && is_array($shopsData['results']) && !empty($shopsData['results'])) {
					$shopId = $shopsData['results'][0]['shop_id'] ?? 0;
				} else {
					$shopId = $shopsData['shop_id'] ?? 0;
				}
			}

			if ($shopId > 0) {
				$cache->set('shop_id', $shopId);
			}

			return $shopId;
		}



	/**
	 * build the combined cache key in the /etsy/products route
	 */
	public static function productsKey(int|string $shopId, array $params = []): string
	{
		$paramsForKey = $params;
		foreach (['includes', 'shop_section_ids'] as $k) {
			if (isset($paramsForKey[$k]) && is_array($paramsForKey[$k])) {
				$arr = $paramsForKey[$k];
				sort($arr);
				$paramsForKey[$k] = $arr;
			}
		}
		ksort($paramsForKey);
		return 'products+images:' . $shopId . ':' . substr(sha1(json_encode($paramsForKey)), 0, 16);
	}


	/**
	 * single page-level combined cache key, no params
	 */
	public function combinedKey(int $shopId): string
	{
		return 'products+images:' . $shopId;
	}


	/**
	 * read the combined listings+images payload from cache (no warming)
	 */
	public static function getProductsFromCache(int|string $shopId, array $params = []): ?array
	{
		$key = static::productsKey($shopId, $params);
		return static::cache()->get($key);
	}


	/**
	 * call Etsy v3 directly, return raw json + status
	 *
	 * @param int|null $explicitShopId Optionally force a shop id, else resolve from cache/me()
	 * @param array    $query          Optional query params to pass through (e.g. ['limit'=>25,'state'=>'active'])
	 * @return array{status:int, body:string}
	 */
	public static function getListingsByShop(?int $explicitShopId = null, array $query = []): array
	{
		// ensure we have a usable token + client id
		$opts      = option('scottboms.etsy-sdk') ?? [];
		$clientId  = $opts['clientId'] ?? '';
		$cacheKey  = $opts['cacheKey'] ?? 'tokens';
		$tokens    = static::cache()->get($cacheKey) ?? [];
		$token     = $tokens['access_token'] ?? '';

		if ($clientId === '' || $token === '') {
			return ['status' => 401, 'body' => json_encode([
				'authorized' => false,
				'error'      => 'Missing clientId or access token. Reconnect via /etsy/oauth/start.'
			], JSON_UNESCAPED_SLASHES)];
		}

		$shopId = static::resolveShopId($explicitShopId);
		if ($shopId <= 0) {
			return ['status' => 400, 'body' => json_encode([
				'authorized' => false,
				'error'      => 'No shop_id available. Hit /etsy/shops once to cache it.'
			], JSON_UNESCAPED_SLASHES)];
		}

		// build v3 url
		// common endpoint: GET /v3/application/shops/{shop_id}/listings
		$base = "https://openapi.etsy.com/v3/application/shops/{$shopId}/listings";

		// default to includes=images unless explicitly disabled (?images=0)
		$imagesOn = !in_array(strtolower($query['images'] ?? '1'), ['0','false','no'], true);
		unset($query['images']); // not an Etsy param

		if ($imagesOn) {
			// only add includes if caller hasn't specified one already
			if (!isset($query['includes'])) {
				$query['includes'] = 'images';
			}
		}

		// pass-through query params
		unset($query['refresh'], $query['debug']); // optional
		$qs  = $query ? ('?' . http_build_query($query)) : '';
		$url = $base . $qs;

		// make the request
		$resp   = Remote::get($url, [
			'headers' => [
				'Authorization' => 'Bearer ' . $token,
				'x-api-key'     => $clientId,
				'Accept'        => 'application/json',
			],
			'timeout' => 30,
		]);

		$status = $resp->code();
		$body   = $resp->content(); // raw json from api

		if ($body === '' || $resp->type() !== 'application/json') {
			$body = $resp->content();
		}

		return ['status' => $status, 'body' => $body];
	}

}
