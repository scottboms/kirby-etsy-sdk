<?php

return [
	/**
	 * use on any field: $page->someField()->toDollars()
	 * optional divisor
	 */
	'toDollars' => function (\Kirby\Content\Field $field, int $divisor = 100): string {
		$raw = $field->value();
		if ($raw === '' || $raw === null) return '';
		$amount = is_numeric($raw) ? (float)$raw : 0.0;
		if ($divisor <= 0) $divisor = 100;
		$value = $amount / $divisor;
		return number_format($value, 2, '.', '');
	},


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
