<?php

use Kirby\Cms\Page;
use Kirby\Cms\Pages;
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

			$id    = $l['listing_id'] ?? $l['listingId'] ?? '';
			if ($id === '') continue;

			$title = $l['title'] ?? '';

			// price: string or object {amount, currency_code|currency}
			$price = '';
			if (isset($l['price'])) {
				if (is_scalar($l['price'])) {
					$price = $l['price'];
				} elseif (is_array($l['price'])) {
					$amount = $l['price']['amount'] ?? $l['price']['price'] ?? null;
					$ccy    = $l['price']['currency_code'] ?? $l['price']['currency'] ?? null;
					$price  = trim(($amount !== null ? $amount : '') . ($ccy ? ' ' . $ccy : ''));
				}
			}

			// first image url from images[]
			$imageUrl = '';
			if (!empty($l['images'][0])) {
				$img0    = is_array($l['images'][0]) ? $l['images'][0] : $l['images'][0];
				$imageUrl = $img0['url_570xN'] ?? $img0['url_fullxfull'] ?? $img0['url'] ?? '';
			}

			// optional etsy url (if present in payload)
			$etsyUrl = $l['url'] ?? '';

			$defs[] = [
				'slug'     => $id,          // /shop/{listing_id}
				'template' => 'product',    // create site/templates/product.php when ready
				'num'      => 0,
				'content'  => [
					'title'       => $title,
					'listing_id'  => $id,
					'price'       => $price,
					'image_url'   => $imageUrl, // <- avoid $page->image() collision
					'etsy_url'    => $etsyUrl,
					'raw'         => json_encode($l, JSON_UNESCAPED_SLASHES),
				],
			];
		}

		return Pages::factory($defs, $this);
	}
}
