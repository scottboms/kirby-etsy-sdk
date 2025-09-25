<?php

return [
	/**
	 * decoded images array from the content field 'etsy_images'
	 * always returns an array (empty on missing/invalid)
	 */
	'listingImages' => function (string $field = 'etsy_images'): array {
		$json = (string)$this->content()->get($field);
		if ($json === '') return [];
		$arr = json_decode($json, true);
		return is_array($arr) ? $arr : [];
	},

	/**
	 * returns just the first image
	 */
	'firstImageUrl' => function (string $field = 'etsy_images'): ?string {
		$imgs = $this->listingImages($field);
		return $imgs[0]['url_fullxfull'] ?? $imgs[0]['url_570xN'] ?? null;
	},


	/**
	 * returns the first image from the `etsy_images` field
	 * usage: if ($img = $page->firstImage()) { echo $img['url_fullxfull']; }
	 */
	'firstImage' => function (): ?array {
		$json = (string)$this->etsy_images();
		if ($json === '') {
			return null;
		}

		$arr = json_decode($json, true);
		if (!is_array($arr) || empty($arr)) {
			return null;
		}

		return $arr[0] ?? null;
	},


	/**
	 * convert etsy-style timestamps into kirby date object strings
	 * can use kirby's native toDate("Y") on them in templates/snippets
	 * usage: $product->timestampToDate('creation_timestamp', 'F j, Y')
	 */
	'timestampToDate' => function (string $fieldKey, string $format = 'Y-m-d H:i:s'): string {
		$val = $this->content()->get($fieldKey)->value();
		if ($val === null || $val === '') return '';
		$ts = (int)$val;
		if ($ts <= 0) return '';
		if ($ts > 2000000000) { // ms guard
			$ts = intdiv($ts, 1000);
		}
		return date($format, $ts);
	}

];
