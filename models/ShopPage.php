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
			$priceRaw        = $l['price'] ?? null;
			$priceCents      = '';
			$priceDivisor    = '';
			$priceCurrency   = '';
			$price           = '';

			if (is_array($priceRaw)) {
				$priceCents   = $priceRaw['amount'] ?? '';
				$priceDivisor  = $priceRaw['divisor'] ?? '';
				$priceCurrency = $priceRaw['currency_code'] ?? ($priceRaw['currency'] ?? '');
				$price = json_encode($priceRaw, JSON_UNESCAPED_SLASHES);
			} elseif (is_scalar($priceRaw)) {
				// if etsy ever returns a scalar, just store it in amount and keep others blank
				$priceCents = $priceRaw;
				$price = $priceRaw;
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
				'slug'     => $id, // /shop/{listing_id}
				'template' => 'product', // create site/templates/product.php when ready
				'num'      => 0,
				'content'  => [
					'title'       => $title,
					'listing_id'  => $id,
					'price' => $price, // convenient json payload
					'price_cents' => $priceCents, // e.g. "1000"
					'price_divisor' => $priceDivisor, // e.g. "100"
					'price_currency_code' => $priceCurrency, // e.g. "USD"
					'image_url'   => $imageUrl, // <- avoid $page->image() collision
					'etsy_url'    => $etsyUrl,
					'raw'         => json_encode($l, JSON_UNESCAPED_SLASHES),
				],
			];
		}

		return Pages::factory($defs, $this);
	}
}
