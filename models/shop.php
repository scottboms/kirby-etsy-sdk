<?php

use Kirby\Uuid\Uuid;

class ShopPage extends Page
{
	public function children(): Pages
	{
		if ($this->children instanceof Pages) {
			return $this->children;
		}

		$cache  = EtsyAuth::cache();
		$shopId = (int)($cache->get('shop_id') ?? 0);
		if ($shopId <= 0) {
			return $this->children = new Pages([]); // nothing cached yet
		}

		// build the exact same cache key the route uses (no params by default)
		$paramsForKey = [];
		$key = 'listings+images:' . $shopId . ':' . substr(sha1(json_encode($paramsForKey)), 0, 16);

		$payload  = $cache->get($key);
		$listings = is_array($payload) ? ($payload['listings'] ?? []) : [];

		if (empty($listings)) {
			return $this->children = new Pages([]);
		}

		// map cached items -> virtual pages
		$pages = [];
		foreach ($listings as $item) {
			// normalize to an array
			$l = is_array($item)
				? $item
				: ((is_object($item) && method_exists($item, 'toArray')) ? $item->toArray() : (array)$item);

			$id    = (string)($l['listing_id'] ?? '');
			$title = (string)($l['title'] ?? '');
			if ($id === '') continue;

			// pick a primary image url
			$img = '';
			if (!empty($l['images'][0])) {
				$i0  = is_array($l['images'][0]) ? $l['images'][0] : (array)$l['images'][0];
				$img = $i0['url_570xN'] ?? $i0['url_fullxfull'] ?? $i0['url'] ?? '';
			}

			// normalize price to a simple string (adjust if your payload has a structured price)
			$price = '';
			if (isset($l['price'])) {
				$price = is_scalar($l['price']) ? $l['price'] : ($l['price']['amount'] ?? $l['price']['price'] ?? '');
			}

			// etsy detail url (if present in payload)
			$etsyUrl = $l['url'] ?? '';

				// build the virtual page definition
				$pages[] = [
					'slug'     => $id,            // /shop/{listing_id}
					'template' => 'product',      // use a listing.php template for detail views
					'model'    => 'product',      // optional: add a ListingPage model later
					'num'      => 0,
					'content'  => [
						'title'       => $title,
						'listing_id'  => $id,
						'price'       => $price,
						'image'       => $img,
						'etsy_url'    => $etsyUrl,
						// keep raw for detail template if you want more fields later
						'raw'         => json_encode($l, JSON_UNESCAPED_SLASHES),
					],
				];
			}
			return $this->children = Pages::factory($pages, $this);
		}
	}
}
