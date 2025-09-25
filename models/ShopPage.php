<?php

use Kirby\Cms\Page;
use Kirby\Cms\Pages;
use Kirby\Toolkit\Str;
use Scottboms\Etsy\EtsyClient;

/**
 * ShopPage
 *
 * builds virtual child pages from the etsy api response
 * via EtsyClient::getListingsByShop
 * templates use $page->children() and arrow notation
 */
class ShopPage extends Page
{
	protected function fetchListings(): array
	{
		// include images by default
		$res    = EtsyClient::getListingsByShop(null, ['includes' => 'images']);
		$status = $res['status'] ?? 0;
		$body   = $res['body']   ?? '';

		if ($status < 200 || $status >= 300 || $body === '') {
			return [];
		}

		$data = json_decode($body, true);
		if (!is_array($data)) {
			return [];
		}

		// etsy shapes: {results:[...]}, {data:[...]}, or a plain array
		if (isset($data['results']) && is_array($data['results'])) {
			return $data['results'];
		}
		if (isset($data['data']) && is_array($data['data'])) {
			return $data['data'];
		}
		return array_is_list($data) ? $data : [];
	}


	/**
	 * convert the listings into virtual pages
	 * - use `image_url` (not `image`) to avoid the kirby file accessor collision
	 * - normalize price to a string for simple display
	 */
	public function children(): Pages
	{
		$listings = $this->fetchListings();
		if (empty($listings)) {
			return new Pages([]);
		}

		$defs = [];
		foreach ($listings as $item) {
			$l = is_array($item) ? $item : $item;

			$id = $l['listing_id'] ?? '';
			if ($id === '') continue;

			$title = $l['title'] ?? '';

			// slug from title, fallback to id
			$slug = Str::slug($title) ?: $id;

			// helper to coerce any scalar-ish value to a string safely
			$toString = static function($v): string {
				if ($v === null) return '';
				if (is_bool($v)) return $v ? 'true' : 'false';
				if (is_scalar($v)) return (string)$v; // int/float/string
				return ''; // ignore non-scalars here
			};

			// simple string values
			$content = [
				'title'                       => $toString($l['title'] ?? ''),
				'listing_id'                  => $toString($l['listing_id'] ?? ''),
				'state'                       => $toString($l['state']) ?? '',
				'description'                 => $toString($l['description'] ?? ''),
				'state'                       => $toString($l['state'] ?? ''),
				'quantity'                    => $toString($l['quantity'] ?? ''),
				'featured_rank'               => $toString($l['featured_rank'] ?? ''),
				'shop_url'                    => $toString($l['url'] ?? ''),
				'num_favorers'                => $toString($l['num_favorers'] ?? ''),
				'is_taxable'                  => $toString($l['is_taxable'] ?? ''),
				'listing_type'                => $toString($l['listing_type'] ?? ''),
				'item_weight'                 => $toString($l['item_weight'] ?? ''),
				'item_weight_unit'            => $toString($l['item_weight_unit'] ?? ''),
				'item_length'                 => $toString($l['item_length'] ?? ''),
				'item_width'                  => $toString($l['item_width'] ?? ''),
				'item_height'                 => $toString($l['item_height'] ?? ''),
				'item_dimensions_unit'        => $toString($l['item_dimensions_unit'] ?? ''),
				// (optional) keep the full raw json if you still want deep access in templates:
				// 'raw' => json_encode($l, JSON_UNESCAPED_SLASHES),
			];

			// original creation timestamp
			$ts = (int)($l['original_creation_timestamp'] ?? 0);
			if ($ts > 0) {
			    $content['original_creation_timestamp'] = (string)$ts; // raw value
			    $content['creation_date'] = date('Y-m-d H:i:s', $ts); // parsed string
			}

			// featured_rank
			// 1 (positive values) => "yes", -1 => "no"
			$fr = (int)($l['featured_rank'] ?? 0);

			if ($fr >= 1) {
				$content['featured'] = 'yes';
			} elseif ($fr === -1) {
				$content['featured'] = 'no';
			} else {
				$content['featured'] = '';
			}

			// tags
			$tags = $l['tags'] ?? [];
			if (is_array($tags)) {
				$content['tags'] = implode(', ', array_map('strval', $tags));
			}

			// materials
			$materials = $l['materials'] ?? [];
			if (is_array($materials)) {
				$content['materials'] = implode(', ', array_map('strval', $materials));
			}

			// skus
			$skus = $l['skus'] ?? [];
			if (is_array($skus)) {
				$content['skus'] = implode(', ', array_map('strval', $skus));
			}

			// price (flattened to simple string fields)
			$price = $l['price'] ?? null;
			if (is_array($price)) {
				$amount  = (int)($price['amount'] ?? 0);
				$divisor = (int)($price['divisor'] ?? 100) ?: 100;

				$content['price_cents']   = (string)$amount;
				$content['currency_code'] = (string)($price['currency_code'] ?? '');
				$content['divisor']       = (string)$divisor;
				$content['price']         = number_format($amount / $divisor, 2, '.', '');
			}

			// images
			$images = $l['images'] ?? [];
			if (is_array($images) && !empty($images)) {
				// store the whole array as json string
				$content['etsy_images'] = json_encode($images, JSON_UNESCAPED_SLASHES);
			}


			$defs[] = [
				'slug'     => $slug,
				'template' => 'product',
				'num'      => 0,
				'content'  => $content,
			];
		}

		return Pages::factory($defs, $this);
	}


	/**
	 * read a value from the raw etsy json by dot-path
	 * examples: etsy('price.amount'), etsy('images.0.url_fullxfull')
	 */
	public function etsy(string $path, $default = null)
	{
		$raw = $this->raw();
		if ($raw === '') return $default;

		$data = json_decode($raw, true);
		if (!is_array($data)) return $default;

		$parts = preg_split('/\./', $path);
		$cur   = $data;

		foreach ($parts as $p) {
			// numeric index?
			if (ctype_digit($p)) {
				$i = (int)$p;
				if (!isset($cur[$i])) return $default;
				$cur = $cur[$i];
			} else {
				if (!is_array($cur) || !array_key_exists($p, $cur)) return $default;
				$cur = $cur[$p];
			}
		}

		return $cur;
	}
}
