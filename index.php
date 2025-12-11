<?php

//namespace scottboms\etsy-sdk;

/**
 * Etsy Shop Display for Kirby
 *
 * @author Scott Boms <plugins@scottboms.com>
 * @link https://github.com/scottboms/kirby-etsy-sdk
 * @license MIT
**/

use Kirby\Cms\App;

// shamelessly borrowed from distantnative/retour-for-kirby
if (
	version_compare(App::version() ?? '0.0.0', '5.0.0', '<') === true ||
	version_compare(App::version() ?? '6.0.0', '7.0.0', '>=') === true
) {
	throw new Exception('Etsy SDK requires Kirby v6 or v7');
}

F::loadClasses([
	'Scottboms\\Etsy\\EtsyClient' => 'classes/EtsyClient.php',
	'Scottboms\\Money\\Money' => 'classes/Money.php',
], __DIR__);

load([
	'ShopPage' => 'models/ShopPage.php',
], __DIR__);

Kirby::plugin('scottboms/etsy-sdk',
	info: [
		'homepage' => 'https://github.com/scottboms/kirby-isbn-field',
		'license'  => 'MIT'
	],
	version: '1.0.0',
	extends: [
		'options' => [
			'clientId'    => null,
			'apiSecret'   => null,
			'redirectUri' => null,
			'scopes'      => ['listings_r', 'profile_r', 'shops_r'],
			'cacheKey'    => 'tokens',
			'listingsTtl' => 10, // minutes
			'listingsItemWithImagesTtl' => 60, // minutes
		],

		'pageModels' => [
			'shop' => ShopPage::class,
		],

		'pageMethods' => require __DIR__ . '/lib/pageMethods.php',

		'routes' => require __DIR__ . '/lib/routes.php',

		'templates' => [
			'shop' => __DIR__ . '/templates/shop.php',
			'product' => __DIR__ . '/templates/product.php'
		],
	]
);
