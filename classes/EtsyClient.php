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
	 * etsy v3 api base url
	 */
	protected static function baseUrl(): string
	{
		return 'https://api.etsy.com/v3/application';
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

		// if no expiry recorded but we have tokens, force a refresh once to set it
		$needsRefresh = ($expAt === 0 && $access !== '' && $refresh !== '')
			|| ($access !== '' && $expAt <= ($now + $skew));

		// if we have a fresh/enough token, use it
		if ($access !== '' && !$needsRefresh) {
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
	 * build etsy auth headers from the current (refreshed) access token
	 */
	protected static function authHeaders(): ?array
	{
		$opts     = option('scottboms.etsy-sdk') ?? [];
		$clientId = (string)($opts['clientId'] ?? '');
		$apiSecret = (string)($opts['apiSecret'] ?? '');
		$token    = static::accessToken();

		if ($clientId === '' || $apiSecret === '' || $token === null) {
			return null;
		}

		return [
			'Authorization' => 'Bearer ' . $token,
			'x-api-key'     => $clientId . ':' . $apiSecret,
			'Accept'        => 'application/json',
		];
	}

	/**
	 * core request with one automatic refresh+retry on 401/403
	 *
	 * @param 'GET'|'POST'|'PUT'|'DELETE' $method
	 * @param string $path      e.g. 'users/me' or "shops/$shopId/listings"
	 * @param array  $query     query params
	 * @param null|array|string $body JSON-encoded by default if array
	 * @param array  $extraHeaders extra headers to merge
	 * @return array{status:int, body:string, headers:array<string,string>}
	 */
	public static function request(string $method, string $path, array $query = [], $body = null, array $extraHeaders = []): array
	{
		$auth = static::authHeaders();
		if ($auth === null) {
			return [
				'status' => 401,
				'body'   => json_encode(['authorized' => false, 'error' => 'Missing clientId, apiSecret or access token'], JSON_UNESCAPED_SLASHES),
				'headers'=> [],
			];
		}

		$url = rtrim(static::baseUrl(), '/') . '/' . ltrim($path, '/');
		if (!empty($query)) {
			$url .= '?' . http_build_query($query);
		}

		$headers = array_merge($auth, $extraHeaders);
		$opts    = ['headers' => $headers, 'timeout' => 30];

		// encode array bodies as JSON by default
		if ($body !== null) {
			if (is_array($body)) {
				$opts['headers']['Content-Type'] = $opts['headers']['Content-Type'] ?? 'application/json';
				$opts['data'] = json_encode($body, JSON_UNESCAPED_SLASHES);
			} else {
				$opts['data'] = $body;
			}
		}

		$call = fn() => match (strtoupper($method)) {
			'POST'   => Remote::post($url, $opts),
			'PUT'    => Remote::request('PUT', $url, $opts),
			'DELETE' => Remote::request('DELETE', $url, $opts),
			default  => Remote::get($url, $opts),
		};

		// first attempt
		$resp = $call();
		$code = $resp->code();

		// refresh + retry once on 401/403
		if (in_array($code, [401, 403], true)) {
			$optsCfg  = option('scottboms.etsy-sdk') ?? [];
			$cacheKey = $optsCfg['cacheKey'] ?? 'tokens';
			$cache    = static::cache();
			$data     = $cache->get($cacheKey) ?? [];
			$refresh  = $data['refresh_token'] ?? '';

			if ($refresh !== '') {
				$new = static::refreshToken(($optsCfg['clientId'] ?? ''), $refresh);
				if (is_array($new)) {
					$now = time();
					$data['access_token']  = $new['access_token']  ?? ($data['access_token'] ?? '');
					$data['refresh_token'] = $new['refresh_token'] ?? ($data['refresh_token'] ?? '');
					$data['expires_at'] = $now + $new['expires_in'] ?? 3600;
					$cache->set($cacheKey, $data);

					// retry with fresh auth headers
					$headers = array_merge(static::authHeaders() ?? [], $extraHeaders);
					$opts['headers'] = $headers;
					$resp = $call();
					$code = $resp->code();
				}
			}
		}

		// return raw body; routes/templates decide how to use it
		return [
			'status'  => $code,
			'body'    => (string)$resp->content(),
			'headers' => [
				'x-ratelimit-limit'     => $resp->header('x-ratelimit-limit') ?? '',
				'x-ratelimit-remaining' => $resp->header('x-ratelimit-remaining') ?? '',
			],
		];
	}


	/**
	 * etsy api v3 get method
	 */
	public static function get(string $path, array $query = [], array $extraHeaders = []): array
	{
		return static::request('GET', $path, $query, null, $extraHeaders);
	}


	/**
	 * etsy api v3 post method
	 */
	public static function post(string $path, array|string $body = [], array $query = [], array $extraHeaders = []): array
	{
		return static::request('POST', $path, $query, $body, $extraHeaders);
	}


	/**
	 * do a GET with current token; if 401/403, try a refresh-and-retry once
	 */
	protected static function getWithAutoRefresh(string $url, array $headers = [], int $timeout = 30)
	{
		// first attempt with current/auto-refreshed token
		$auth = static::authHeaders();
		if ($auth === null) {
			return null; // caller can return a 401 payload
		}
		$resp = Remote::get($url, ['headers' => array_merge($auth, $headers), 'timeout' => $timeout]);

		// if unauthorized, force refresh & retry once
		if (in_array($resp->code(), [401, 403], true)) {
			// force-refresh by clearing expires_at so accessToken() refreshes
			$opts     = option('scottboms.etsy-sdk') ?? [];
			$cacheKey = (string)($opts['cacheKey'] ?? 'tokens');
			$cache    = static::cache();
			$data     = $cache->get($cacheKey) ?? [];
			if (!empty($data['refresh_token'])) {
				$new = static::refreshToken((string)$opts['clientId'], (string)$data['refresh_token']);
				if (is_array($new)) {
					$now = time();
					$data['access_token']  = (string)($new['access_token']  ?? ($data['access_token'] ?? ''));
					$data['refresh_token'] = (string)($new['refresh_token'] ?? ($data['refresh_token'] ?? ''));
					$data['expires_at']    = $now + (int)($new['expires_in'] ?? 3600);
					$cache->set($cacheKey, $data);

					// retry with fresh token
					$auth2 = static::authHeaders();
					if ($auth2 !== null) {
						return Remote::get($url, ['headers' => array_merge($auth2, $headers), 'timeout' => $timeout]);
					}
				}
			}
		}
		return $resp;
	}


	/**
	 * minimal "client" for routes
	 * truthy return means you can call etsy; provides headers
	 *
	 * example use:
	 *   if ($c = EtsyClient::client()) {
	 *     $r = Remote::get('https://api.etsy.com/v3/application/shops/…', [
	 *       'headers' => $c['headers']
	 *     ]);
	 *   }
	 */
	public static function client(): ?array
	{
		$opts     = option('scottboms.etsy-sdk') ?? [];
		$clientId = $opts['clientId'] ?? '';
		$apiSecret = (string)($opts['apiSecret'] ?? '');
		$access   = static::accessToken();

		if ($clientId === '' || $apiSecret === '' || $access === null) {
			return null;
		}

		return [
			'access_token' => $access,
			'client_id'    => $clientId,
			'headers'      => [
				'Authorization' => 'Bearer ' . $access,
				'x-api-key'     => $clientId . ':' . $apiSecret,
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

		$me = static::get('users/me');
		if ($me['status'] !== 200 || empty($me['body'])) {
			return 0;
		}

		$meData = json_decode($me['body'], true) ?: [];
		$userId = $meData['user_id'] ?? 0;
		if ($userId <= 0) {
			return 0;
		}

		$shops = static::get("users/{$userId}/shops");
		if ($shops['status'] !== 200 || empty($shops['body'])) {
			return 0;
		}

		$shopsData = json_decode($shops['body'], true) ?: [];
		$shopId = 0;

		// handle either {results:[{shop_id:…},…]} or a single object
		if (isset($shopsData['results']) && is_array($shopsData['results']) && !empty($shopsData['results'])) {
			$shopId = $shopsData['results'][0]['shop_id'] ?? 0;
		} elseif (is_array($shopsData)) {
			$shopId = $shopsData['shop_id'] ?? 0;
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
	 * call etsy api v3 directly, return raw json + status
	 *
	 * @param int|null $explicitShopId Optionally force a shop id, else resolve from cache/me()
	 * @param array    $query          Optional query params to pass through (e.g. ['limit'=>25,'state'=>'active'])
	 * @return array{status:int, body:string}
	 */
	public static function getListingsByShop(?int $explicitShopId = null, array $query = []): array
	{
		/// ensure we have a usable token + client id
		$opts      = option('scottboms.etsy-sdk') ?? [];
		$clientId  = $opts['clientId'] ?? '';
		$apiSecret = $opts['apiSecret'] ?? '';
		$cacheKey  = $opts['cacheKey'] ?? 'tokens';
		$tokens    = static::cache()->get($cacheKey) ?? [];
		$token     = $tokens['access_token'] ?? '';

		if ($clientId === '' || $apiSecret === '' || $token === '') {
			return ['status' => 401, 'body' => json_encode([
				'authorized' => false,
				'error'      => 'Missing clientId, apiSecret  or access token. Reconnect via /etsy/oauth/start.'
			], JSON_UNESCAPED_SLASHES)];
		}

		$shopId = static::resolveShopId($explicitShopId);
		if ($shopId <= 0) {
			return ['status' => 400, 'body' => json_encode([
				'authorized' => false,
				'error'      => 'No shop_id available. Hit /etsy/shops once to cache it.'
			], JSON_UNESCAPED_SLASHES)];
		}

		// normalize query and caching
		$imagesOn = !in_array(strtolower($query['images'] ?? '1'), ['0','false','no'], true);
		unset($query['images']); // internal-only toggle, not an etsy param

		if ($imagesOn && !isset($query['includes'])) {
			$query['includes'] = 'images';
		}

		// we allow ?refresh=1 to bypass cache;
		// ?debug is not part of etsy params
		$forceRefresh = in_array(strtolower($query['refresh'] ?? '0'), ['1','true','yes'], true);
		unset($query['refresh']);

		// debug tools
		$debug = in_array(strtolower($query['debug'] ?? '0'), ['1','true','yes'], true);
		unset($query['debug']);

		// our hardcoded policy:
		// - if active_only=1 -> use the dedicated /listings/active endpoint
		// - otherwise -> merge ACTIVE + SOLD_OUT from the generic /listings?state=... endpoint (two calls)
		$activeOnly = in_array(strtolower($query['active_only'] ?? '0'), ['1','true','yes'], true);
		unset($query['active_only']);

		// never accept upstream state overrides
		unset($query['state'], $query['states']);

		// build cache key that reflects mode + effective params
		$paramsForKey = $query + ['_mode' => $activeOnly ? 'active_only' : 'active+sold_out'];
		$key   = static::productsKey($shopId, $paramsForKey);
		$cache = static::cache();
		$ttl   = $opts['productsTtl'] ?? 600;

		if (!$forceRefresh) {
			$cached = $cache->get($key);
			if (is_string($cached) && $cached !== '') {
				return ['status' => 200, 'body' => $cached];
			}
		}

		$base = rtrim(static::baseUrl(), '/');

		// helper: GET with auto-refresh
		$get = function (string $url) {
			return static::getWithAutoRefresh($url);
		};

		if ($activeOnly) {
			// single endpoint: /shops/{id}/listings/active
			$q   = $query; // no state param here
			$url = "{$base}/shops/{$shopId}/listings/active" . (empty($q) ? '' : '?' . http_build_query($q));
			$resp = $get($url);

			if ($resp === null) {
				return ['status' => 401, 'body' => json_encode([
					'authorized' => false,
					'error'      => 'Missing clientId or access token. Reconnect via /etsy/oauth/start.'
				], JSON_UNESCAPED_SLASHES)];
			}

			$status = $resp->code();
			$body   = $resp->content();

			if ($status === 200 && $body !== '') {
				$cache->set($key, $body, $ttl);
			}

			if ($debug) {
				return ['status' => 200, 'body' => json_encode([
					'status'  => $status,
					'body'    => $body,
					'headers' => [
						'x-ratelimit-limit'     => $resp->header('x-ratelimit-limit') ?? '',
						'x-ratelimit-remaining' => $resp->header('x-ratelimit-remaining') ?? '',
					],
					'cache'   => ['key' => $key, 'fresh' => true, 'ttl' => $ttl],
				], JSON_UNESCAPED_SLASHES)];
			}

			return ['status' => $status, 'body' => $body];
		}

		// merge ACTIVE + SOLD_OUT using the generic endpoint
		$states = ['active', 'sold_out'];
		$allResults = [];
		$totalCount = 0;
		$lastCode   = 200;
		$lastResp   = null;

		foreach ($states as $state) {
			$q = $query;
			$q['state'] = $state;
			$url = "{$base}/shops/{$shopId}/listings" . (empty($q) ? '' : '?' . http_build_query($q));
			$resp = $get($url);
			if ($resp === null) continue;
			$lastResp = $resp;
			$code = $resp->code();
			$lastCode = $code;

			if ($code !== 200) {
				continue;
			}

			$data = json_decode($resp->content(), true);
			if (isset($data['results']) && is_array($data['results'])) {
				$allResults = array_merge($allResults, $data['results']);
				$totalCount += $data['count'] ?? count($data['results']);
			} elseif (is_array($data)) {
				$allResults = array_merge($allResults, $data);
				$totalCount += count($data);
			}
		}

		$merged = json_encode([
			'count'   => $totalCount,
			'results' => $allResults,
		], JSON_UNESCAPED_SLASHES);

		$cache->set($key, $merged, $ttl);

		if ($debug) {
			return ['status' => 200, 'body' => json_encode([
				'status'  => 200,
				'body'    => $merged,
				'headers' => $lastResp ? [
					'x-ratelimit-limit'     => $lastResp->header('x-ratelimit-limit') ?? '',
					'x-ratelimit-remaining' => $lastResp->header('x-ratelimit-remaining') ?? '',
					] : [],
				'cache'   => ['key' => $key, 'fresh' => true, 'ttl' => $ttl],
			], JSON_UNESCAPED_SLASHES)];
		}

		return ['status' => 200, 'body' => $merged];
	}

}
