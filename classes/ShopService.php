<?php

namespace Scottboms\EtsySDK;

use Etsy\Resources\Listing;
use Etsy\Resources\ListingImage;
use Etsy\Resources\Shop;
use Etsy\Resources\User;

class ShopService
{
	/**
	 * kirby cache handler
	 */
	private function cache(): \Kirby\Cache\Cache
	{
		return EtsyAuth::cache();
	}

	/**
	 * Resolve shop_id:
	 * 1) explicit param
	 * 2) cached ('shop_id')
	 * 3) from authenticated user via SDK
	 */
	public function resolveShopId(?int $explicit = null): int
	{
		if (!empty($explicit)) {
			return (int)$explicit;
		}

		$cached = $this->cache()->get('shop_id');
		if (is_numeric($cached) && (int)$cached > 0) {
			return (int)$cached;
		}

		// requires EtsyAuth::client() to have initialized the SDK
		$me     = User::me();
		$userId = (int)($me->user_id ?? 0);
		if ($userId <= 0) {
			return 0;
		}

		$shop   = Shop::getByUserId($userId);
		$shopId = 0;
		if (is_object($shop) && property_exists($shop, 'shop_id')) {
			$shopId = (int)$shop->shop_id;
		} elseif (is_array($shop)) {
			$shopId = (int)($shop['shop_id'] ?? 0);
		}

		if ($shopId > 0) {
			$this->cache()->set('shop_id', $shopId);
		}

		return $shopId;
	}

	/**
	 * single, stable page-level combined cache key (no params).
	 */
	public function combinedKey(int $shopId): string
	{
		return 'listings+images:' . $shopId;
	}

	/**
	 * Fetch listings (with images) and normalize to arrays.
	 * Uses/updates the combined cache. If $force=false, returns warm cache when present.
	 * Returns: ['authorized'=>true, 'shop_id'=>..., 'count'=>N, 'listings'=>[ ... ]]
	 */
	public function getCombinedListings(bool $force = false, ?int $explicitShopId = null): array
	{
		if (!EtsyAuth::client()) {
			return ['authorized' => false, 'error' => 'Missing/expired token', 'shop_id' => 0, 'count' => 0, 'listings' => []];
		}

		$shopId = $this->resolveShopId($explicitShopId);
		if ($shopId <= 0) {
			return ['authorized' => false, 'error' => 'No shop_id', 'shop_id' => 0, 'count' => 0, 'listings' => []];
		}

		$key   = $this->combinedKey($shopId);
		$cache = $this->cache();
		$ttl   = (int)(option('scottboms.etsy-sdk.listingsWithImagesTtl') ?? 30);

		if (!$force) {
			if ($warm = $cache->get($key)) {
				return is_array($warm) ? $warm : ['authorized' => true, 'shop_id' => $shopId, 'count' => 0, 'listings' => []];
			}
		}

		// One Etsy call, always including images
		$collection = Listing::allByShop($shopId, ['includes' => ['images']]);

		// Normalize listings to plain arrays
		$listings = [];
		if (is_object($collection) && method_exists($collection, 'toArray')) {
			$listings = $collection->toArray();
		} elseif (is_object($collection) && property_exists($collection, 'data')) {
			$listings = array_map(
			fn($it) => is_object($it) && method_exists($it, 'toArray') ? $it->toArray() : (array)$it,
			$collection->data ?? []
		);
	} elseif (is_array($collection)) {
		$listings = $collection;
	}

	// Normalize nested images on each listing to a plain array of arrays
	if (!empty($listings)) {
		foreach ($listings as &$l) {
			$l = is_array($l)
				? $l
				: (is_object($l) && method_exists($l, 'toArray') ? $l->toArray() : (array)$l);

			$imgs = $l['images'] ?? null;

			if (is_object($imgs) && method_exists($imgs, 'toArray')) {
				$l['images'] = $imgs->toArray();
			} elseif (is_object($imgs) && property_exists($imgs, 'data')) {
				$l['images'] = array_map(
					fn($img) => is_object($img) && method_exists($img, 'toArray') ? $img->toArray() : (array)$img,
					$imgs->data ?? []
				);
			} elseif (is_array($imgs) && (isset($imgs['data']) || isset($imgs['results']))) {
				$inner = $imgs['data'] ?? $imgs['results'] ?? [];
				$l['images'] = array_map(
					fn($img) => is_object($img) && method_exists($img, 'toArray') ? $img->toArray() : (array)$img,
					$inner
				);
			} elseif (is_array($imgs)) {
				// already an array; ensure elements are arrays
				if (array_keys($imgs) === range(0, count($imgs) - 1)) {
					$l['images'] = array_map(
						fn($img) => is_object($img) && method_exists($img, 'toArray') ? $img->toArray() : (array)$img,
						$imgs
					);
				} else {
					$inner = $imgs['data'] ?? $imgs['results'] ?? [];
					$l['images'] = array_map(
						fn($img) => is_object($img) && method_exists($img, 'toArray') ? $img->toArray() : (array)$img,
						$inner
					);
				}
			} else {
				$l['images'] = [];
			}
		}
		unset($l);
	}

	$payload = [
		'authorized' => true,
		'shop_id'    => $shopId,
		'count'      => count($listings),
		'listings'   => $listings,
	];

	$cache->set($key, $payload, $ttl);
	return $payload;
	}

	/**
	 * Read images for a listing from the page-level combined cache (no live call).
	 * Returns null if not found.
	 */
	public function findListingImagesFromCombined(int $listingId, ?int $explicitShopId = null): ?array
	{
		$shopId = $this->resolveShopId($explicitShopId);
		if ($shopId <= 0) return null;

		$key  = $this->combinedKey($shopId);
		$warm = $this->cache()->get($key);
		if (!is_array($warm)) return null;

		foreach (($warm['listings'] ?? []) as $it) {
			$it = is_array($it)
				? $it
				: (is_object($it) && method_exists($it, 'toArray') ? $it->toArray() : (array)$it);

			if ((int)($it['listing_id'] ?? 0) === $listingId) {
				return $it['images'] ?? [];
			}
		}
		return null;
	}

	/**
	 * Live fetch images for a single listing (no caching here).
	 */
	public function getListingImagesLive(int $listingId): array
	{
		$coll = ListingImage::all($listingId);

		if (is_object($coll) && method_exists($coll, 'toArray')) {
			return $coll->toArray();
		} elseif (is_object($coll) && property_exists($coll, 'data')) {
			return array_map(
				fn($img) => is_object($img) && method_exists($img, 'toArray') ? $img->toArray() : (array)$img,
				$coll->data ?? []
			);
		} elseif (is_array($coll)) {
			return $coll;
		}

		return [];
	}
}
