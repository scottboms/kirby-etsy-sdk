<?php
/** @var \Kirby\Cms\Page $page */
use Scottboms\Money\Money;
?>

<?php snippet('header') ?>

<main id="product" class="container">
	<nav class="breadcrumbs">
		<a href="<?= url('shop') ?>">Shop</a>
		<span aria-hidden="true">/</span>
		<span><?= $page->title() ?></span>
	</nav>

	<article class="product">
		<header class="product__header">
			<h1 class="product__title"><?= $page->title() ?></h1>

			<?php if ($page->shop_url()): ?>
				<a class="button" href="<?= $page->shop_url() ?>" rel="noopener nofollow">Buy - $<?= $page->price() ?> <?= $page->currency_code() ?></a>
			<?php endif ?>
		</header>

		<figure class="hero">
			<?php if ($img = $page->firstImage()): ?>
			  <img src="<?= esc($img['url_fullxfull'] ?? '') ?>"
			       alt="<?= esc($img['alt_text'] ?? $page->title()) ?>">
			<?php endif ?>
		</figure>

		<div style="display: flex; flex-flow: row wrap; justify-content: flex-start; align-items: flex-start; gap: 1rem;">
			<?php foreach ($page->listingImages() as $img): ?>
				<figure style="width: 20%; height: 150px; overflow: hidden">
				<img src="<?= $img['url_570xN'] ?? '' ?>" alt="<?= $img['alt_text'] ?? $page->title() ?>" width="170" height="auto" style="max-width: 100%;">
			</figure>
			<?php endforeach ?>
		</div>

		<div>
			<?= smartypants($page->content()->description()->kt()) ?>
		</div>

		<div class="meta">
			<dl>
				<dt>SKU</dt>
				<dd><?= $page->skus() ?></dd>
				<dt>Dimensions</dt>
				<dd><?= $page->item_width() ?>W x <?= $page->item_length() ?>L x <?= $page->item_height() ?>H <?= $page->item_dimensions_unit() ?></dd>
				<dt>Weight</dt>
				<dd><?= $page->item_weight() ?> <?= $page->item_weight_unit() ?></dd>
				<dt>Materials</dt>
				<dd>
					<ul>
					<?php foreach($page->materials()->lower()->split(',') as $material): ?>
						<li><?= $material ?></li>
					<?php endforeach?></dd>
					</ul>
				<dt>Featured?</dt>
				<dd><?= $page->featured() ?></dd>
				<dt>Favorites</dt>
				<dd><?= $page->num_favorers() ?> ★ Favorites</dd>
				<dt>Tags</dt>
				<dd>
					<ul>
						<?php foreach($page->tags()->lower()->split(',') as $tag): ?>
							<li><?= $tag ?></li>
						<?php endforeach ?>
					</ul>
				</dd>
				<dt>Quantity Available</dt>
				<dd><?= $page->quantity() ?></dd>
				<dt>Status?</dt>
				<dd style="color: #ff0000;"><?= ucwords(Str::replace($page->state(), '_', ' ')) ?></dd>
				<dt>Created In</dt>
				<dd><time datetime="<?= $page->creation_date() ?>"><?= $page->creation_date()->toDate("Y") ?></time></dd>
			</dl>
		</div>


	</article>
</main>

<details style="background: #fee; padding: 1rem; margin-top: 2rem;">
	<summary>Debug Info</summary>
	<?php dump($page) ?>
</details>

<?php snippet('footer') ?>
