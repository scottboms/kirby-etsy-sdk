<?php snippet('header') ?>

<?php
use Scottboms\EtsySDK\EtsyAuth;
use Scottboms\EtsySDK\ShopService;
use Kirby\Cms\Pages;

// 1) read warm payload directly from cache (no SDK calls here)
$svc    = new ShopService();
$cache  = EtsyAuth::cache();
$shopId = (int)($cache->get('shop_id') ?? 0);

echo $shopId;

$payload  = [];
$listings = [];

if ($shopId > 0) {
  $key     = $svc->combinedKey($shopId); // 'listings+images:{shopId}'
  $payload = $cache->get($key) ?? [];
  $listings = $payload['listings'] ?? [];
}

$defs = [];
foreach ($listings as $item) {
	// normalize to plain array
	$l = is_array($item)
		? $item
		: ((is_object($item) && method_exists($item, 'toArray')) ? $item->toArray() : (array)$item);

	$id    = (string)($l['listing_id'] ?? '');
	if ($id === '') continue;

	$title = (string)($l['title'] ?? '');

	// simple price (adjust if you store structured price)
	$price = '';
	if (array_key_exists('price', $l)) {
		$price = is_scalar($l['price']) ? (string)$l['price'] : (string)($l['price']['amount'] ?? $l['price']['price'] ?? '');
	}

	// first image URL
	$image = '';
	if (!empty($l['images'][0])) {
		$i0    = is_array($l['images'][0]) ? $l['images'][0] : (array)$l['images'][0];
		$image = $i0['url_570xN'] ?? $i0['url_fullxfull'] ?? $i0['url'] ?? '';
	}

	$defs[] = [
		'slug'     => $id,          // /shop/{listing_id}
		'template' => 'listing',    // make sure site/templates/listing.php exists (or change this)
		'num'      => 0,
		'content'  => [
			'title'      => $title,
			'listing_id' => $id,
			'price'      => $price,
			'image'      => $image,
			'etsy_url'   => (string)($l['url'] ?? ''),
			'raw'        => json_encode($l, JSON_UNESCAPED_SLASHES),
		],
	];
}
$products = Pages::factory($defs, $page);

if ($products->isEmpty()): ?>
  <p>No listings to show.</p>
<?php else: ?>
	<ul style="display: grid; grid-template-columns: repeat(auto-fill,minmax(220px,1fr)); gap: 1rem; list-style: none; padding: 0;">
		<?php foreach ($products as $product): ?>
		  <?php $imageField = $product->content()->get('image'); ?>
		  <li style="border: 1px solid #eee; border-radius: 8px; overflow: hidden;">
		    <a href="<?= $product->url() ?>" style="display:block;color:inherit;text-decoration:none;">
		      <figure style="margin:0;aspect-ratio:1/1;background:#fafafa;overflow:hidden;">
		        <?php if ($imageField->isNotEmpty()): ?>
		          <img src="<?= $imageField->value() ?>" alt="<?= $product->title() ?>" style="width:100%;height:100%;object-fit:cover;">
		        <?php endif; ?>
		      </figure>
		      <div style="padding:.75rem 1rem;">
		        <div style="font-weight:600"><?= smartypants($product->title()->kti()) ?></div>
		        <?php if ($product->price()->isNotEmpty()): ?>
		          <div style="opacity:.7;margin-top:.25rem;"><?= $product->price()->value() ?></div>
		        <?php endif; ?>
		      </div>
		    </a>
		  </li>
		<?php endforeach; ?>
  </ul>
<?php endif; ?>

<?php
	dump($products);
?>


<?php snippet('footer') ?>
