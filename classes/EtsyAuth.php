<?php

namespace Scottboms\EtsySDK;

use Etsy\Etsy;
use Etsy\OAuth\Client as EtsyOAuthClient;
use Kirby\Cache\FileCache;
use Kirby\Toolkit\Dir;

class EtsyAuth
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
	 * fetch a valid access token (auto-refresh if expired)
	 */
	public static function accessToken(): ?string
	{
		$opts     = option('scottboms.etsy-sdk');
		$clientId = $opts['clientId'] ?? '';
		$cacheKey = $opts['cacheKey'] ?? 'tokens';

		$cache = static::cache();
		$data  = $cache->get($cacheKey);

		if (!$data || empty($data['access_token'])) {
			return null;
		}

		$now = time();
		if (($data['expires_at'] ?? 0) <= $now) {
			// refresh
			if (empty($data['refresh_token'])) {
				return null; // cannot refresh
			}
			$oauth = new EtsyOAuthClient($clientId);
			$result = $oauth->refreshAccessToken($data['refresh_token']);

			$access = null;
			$refresh = null;

			if (is_array($result)) {
				// numeric or associative keys
				$access  = $result[0]                ?? $result['access_token']  ?? $result['accessToken']  ?? null;
				$refresh = $result[1]                ?? $result['refresh_token'] ?? $result['refreshToken'] ?? null;
			} elseif (is_object($result)) {
				// object with common property names
				$access  = $result->access_token  ?? $result->accessToken  ?? null;
				$refresh = $result->refresh_token ?? $result->refreshToken ?? null;
			}

			if (!$access || !$refresh) {
				// don't leak secrets, emit shape for debugging
				error_log('[etsy-sdk] refreshAccessToken: unexpected shape: ' .
					(is_array($result) ? 'array(' . implode(',', array_keys($result)) . ')' : gettype($result)));
				return null; // cannot refresh → caller will treat as no token
			}

			$data['access_token']  = (string)$access;
			$data['refresh_token'] = (string)$refresh;
			$data['expires_at']    = $now + 3600;

			$cache->set($cacheKey, $data);
		}

		return (string)$data['access_token'];
	}


	/**
	 * build an authenticated etsy client ready for api calls
	 */
	public static function client(): ?Etsy
	{
		$opts       = option('scottboms.etsy-sdk');
		$clientId   = $opts['clientId'] ?? '';
		$access     = static::accessToken();

		if ($clientId === '' || $access === null) {
			return null;
		}

		// rhe sdk expects client_id, access_token to create a client
		return new Etsy($clientId, $access);
	}

	/**
	 * helper method to get cached listings and images
	 */
	public static function cachedListingsWithImages(int $shopId, array $params = [], bool $force = false): array
	{
		$cache = static::cache();

		// normalize params like the route
		$paramsForKey = $params;
		foreach (['includes', 'shop_section_ids'] as $k) {
			if (isset($paramsForKey[$k]) && is_array($paramsForKey[$k])) {
				$arr = $paramsForKey[$k]; sort($arr); $paramsForKey[$k] = $arr;
			}
		}
		ksort($paramsForKey);

		$combinedKey = 'listings+images:' . $shopId . ':' . substr(sha1(json_encode($paramsForKey)), 0, 16);

		if (!$force && ($warm = $cache->get($combinedKey))) {
			return $warm; // ['authorized'=>true, 'shop_id'=>..., 'count'=>..., 'listings'=>[...] ]
		}

		// if not cached yet, you can either:
		// a) trigger your internal sdk fetch (duplicate route logic), or
		// b) do a local http call to /etsy/listings?shop_id=...&refresh=1
		// to keep this self-contained, we just return an empty payload
		return [
			'authorized' => false,
			'shop_id'    => $shopId,
			'count'      => 0,
			'listings'   => [],
		];
	}


	/**
	 * build the *same* combined cache key as the /etsy/listings route
	 */
	public static function listingsCombinedKey(int|string $shopId, array $params = []): string
	{
		// normalize like the route
		$paramsForKey = $params;
		foreach (['includes', 'shop_section_ids'] as $k) {
			if (isset($paramsForKey[$k]) && is_array($paramsForKey[$k])) {
				$arr = $paramsForKey[$k];
				sort($arr);
				$paramsForKey[$k] = $arr;
			}
		}
		ksort($paramsForKey);

		return 'listings+images:' . $shopId . ':' . substr(sha1(json_encode($paramsForKey)), 0, 16);
	}


	/**
	 * read the combined listings+images payload from cache (no warming)
	 */
	public static function getCombinedListingsFromCache(int|string $shopId, array $params = []): ?array
	{
		$key = static::listingsCombinedKey($shopId, $params);
		return static::cache()->get($key);
	}
}
