<?php

F::loadClasses([
	'Scottboms\\Etsy\\EtsyClient' => 'classes/EtsyClient.php',
	'Scottboms\\Money\\Money' => 'classes/Money.php',
], __DIR__);

load([
	'ShopPage' => 'models/ShopPage.php',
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

	'pageModels' => [
		'shop' => ShopPage::class,
	],

	'pageMethods' => require __DIR__ . '/lib/pageMethods.php',

	'routes' => require __DIR__ . '/lib/routes.php',

	'templates' => [
		'shop' => __DIR__ . '/templates/shop.php',
		'product' => __DIR__ . '/templates/product.php'
	],

]);
