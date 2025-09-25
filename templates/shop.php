<?php
use Scottboms\Money\Money;
// echo 'USING: ' . Money::class;

?>
<?php snippet('header') ?>

<main class="shop">
  <h1><?= html($page->title()) ?></h1>

  <?php $products = $page->children(); ?>

  <?php if ($products->isEmpty()): ?>
		<p>No listings found.</p>
	<?php else: ?>
		<ul style="display: grid; grid-template-columns: repeat(auto-fill, minmax(220px,1fr)); gap: 1.25rem; list-style: none; padding: 0; margin: 1.25rem 0;">
			<?php foreach ($products as $product): ?>
				<li style="border: 1px solid #e5e5e5; border-radius: 10px; overflow: hidden; background: #fff;">
					<a href="<?= esc($product->url()) ?>" style="display: block; text-decoration: none; color: inherit;">

						<figure style="aspect-ratio: 1/1; margin: 0; overflow: hidden; background: #fafafa;">
							<?php if ($img = $product->firstImage()): ?>
							  <img src="<?= esc($img['url_570xN'] ?? '') ?>"
							       alt="<?= esc($img['alt_text'] ?? $page->title()) ?>" style="width: 100%; height: 100%; object-fit: cover;">
							<?php endif ?>
						</figure>

						<div style="padding:.75rem 1rem;">
							<div style="font-weight: 600; line-height: 1.25;"><?= $product->title()->smartypants() ?></div>

							<?php if($product->state() == 'sold_out'): ?>
								<span style="color: #ff0000;"><?= ucwords(Str::replace($product->state(), '_', ' ')) ?></span>
							<?php else: ?>
								<?php if ($product->price()->isNotEmpty()): ?>
									<div style="opacity: .7; margin-top: .25rem;">
											$<?= $product->price() ?> <?= $product->currency_code() ?>
									</div>
								<?php endif; ?>
							<?php endif ?>

							<?php if($product->featured() == 'yes'): ?>
								<span style="color: #0000ff;">★</span>
							<?php endif?>

						</div>
					</a>
				</li>
			<?php endforeach; ?>
		</ul>
	<?php endif; ?>
</main>

<?php snippet('footer') ?>
