<?php

return [
	/**
	 * convert a numeric etsy timestamp into a DateTimeImmutable object
	 * usage: $page->created_timestamp()->toDate('Y-m-d')
	 */
	'fromEtsyDate' => function (\Kirby\Content\Field $field): ?\DateTimeImmutable {
		$raw = $field->value();
		if ($raw === '' || $raw === null || !is_numeric($raw)) {
			return null;
		}
		// etsy timestamps are seconds since epoch
		return (new \DateTimeImmutable())->setTimestamp((int)$raw);
	},
];
