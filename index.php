<?php

@include_once __DIR__ . '/vendor/autoload.php';

F::loadClasses([
	'Scottboms\\EtsySDK\\EtsyAuth' => 'classes/EtsyAuth.php',
	'Scottboms\\EtsySDK\\ShopService' => 'classes/ShopService.php',
], __DIR__);

Kirby::plugin('scottboms/etsy-sdk', [
	'options' => [
		'clientId'    => null,
		'redirectUri' => null,
		'scopes'      => ['listings_r', 'profile_r', 'shops_r'],
		'cacheKey'    => 'tokens',
		'listingsTtl' => 10, // minutes
		'listingsItemWithImagesTtl' => 60, // minutes
	],

	'routes' => require __DIR__ . '/lib/routes.php',

	'fieldMethods' => require __DIR__ . '/lib/fieldMethods.php',

	'templates' => [
		'shop' => __DIR__ . '/templates/shop.php',
		'product' => __DIR__ . '/templates/product.php'
	],

	'snippets' => [
		'etsy_card' => __DIR__ . '/snippets/etsy-product.php'
	],

]);
