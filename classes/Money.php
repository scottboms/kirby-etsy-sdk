<?php

namespace Scottboms\Money;

use Kirby\Content\Field;

class Money
{
	/**
	 * convert an etsy-style price (array/JSON/Field/number) to a float in dollars
	 * - etsy payload: ['amount'=>1000, 'divisor'=>100, 'currency_code'=>'USD']
	 * - json string of the above is also supported
	 * - pure numerics: "12.34" => 12.34, "1234" => 12.34 if assumeCents=true
	 */
	public static function toFloat($value, array $opts = []): ?float
	{
		$assumeCents = $opts['assumeCents'] ?? true;
		// kirby field -> use underlying value
		if ($value instanceof Field) {
			$value = $value->value();
		}

		// json string?
		if (is_string($value)) {
			$trim = trim($value);
			if ($trim !== '' && ($trim[0] === '{' || $trim[0] === '[')) {
				$decoded = json_decode($trim, true);
				if (json_last_error() === JSON_ERROR_NONE) {
					return self::toFloat($decoded, $opts);
				}
				return null;
			}
		}

		// etsy money array?
		if (is_array($value)) {
			if (isset($value['amount'])) {
				$amount  = $value['amount'];
				$divisor = isset($value['divisor']) && $value['divisor'] > 0
					? $value['divisor']
					: 100.0;
				return $amount / $divisor; // e.g. 1000 / 100 = 10.00
			}
			// sometimes nested under 'price'
			if (isset($value['price'])) {
				return self::toFloat($value['price'], $opts);
			}
			// last resort: search for first convertible subvalue
			foreach ($value as $v) {
				$out = self::toFloat($v, $opts);
				if ($out !== null) return $out;
			}
			return null;
		}

		// plain numeric string or number
		if (is_numeric($value)) {
			$s = (string)$value;
			if (str_contains($s, '.')) {
				return (float)$s; // already dollars
			}
			return $assumeCents ? $s / 100.0 : $s;
		}

		// free-form string: pick first number (e.g. "12.34 USD")
		if (preg_match('~[-+]?[0-9]*\.?[0-9]+~', $value, $m)) {
			// if it had a decimal, treat as dollars; else treat as cents if assumeCents
			$num = $m[0];
			return (strpos($m[0], '.') !== false) ? $num : ($assumeCents ? $num / 100.0 : $num);
		}

		return null;
	}


	/**
	 * format an etsy price to a dollars string
	 * options: withSymbol (false), symbol ('$'), decimals (2), decimalSep ('.'), thousandSep ('')
	 */
	public static function toDollars($value, array $opts = []): string
	{
		$withSymbol  = $opts['withSymbol']  ?? false;  // default: no symbol (you said you'll print code separately)
		$symbol      = $opts['symbol']      ?? '$';
		$decimals    = $opts['decimals']    ?? 2;
		$decimalSep  = $opts['decimalSep']  ?? '.';
		$thousandSep = $opts['thousandSep'] ?? '';

		$num = self::toFloat($value, $opts);
		if ($num === null) {
			// fallback: stringify original so you can still see something
			if ($value instanceof Field) $value = $value->value();
			return is_array($value) || is_object($value)
				? json_encode($value, JSON_UNESCAPED_SLASHES)
				: $value;
		}

		$formatted = number_format($num, $decimals, $decimalSep, $thousandSep);
		return $withSymbol ? $symbol . $formatted : $formatted;
	}


	/**
	 * extract currency_code if present (null if missing)
	 */
	public static function currencyCode($value): ?string
	{
		if ($value instanceof Field) {
			$value = $value->value();
		}
		if (is_string($value)) {
			$trim = trim($value);
			if ($trim !== '' && ($trim[0] === '{' || $trim[0] === '[')) {
				$decoded = json_decode($trim, true);
				if (json_last_error() === JSON_ERROR_NONE) {
					return self::currencyCode($decoded);
				}
				return null;
			}
		}
		if (is_array($value)) {
			if (isset($value['currency_code'])) {
				return $value['currency_code'];
			}
			if (isset($value['price']) && is_array($value['price'])) {
				return self::currencyCode($value['price']);
			}
		}
		return null;
	}


	/**
	 * convenience: extract [float $valueInDollars, ?string $currencyCode]
	 */
	public static function amountAndCurrency($value, array $opts = []): array
	{
		$raw = $value instanceof Field ? $value->value() : $value;
		return [ self::toFloat($raw, $opts), self::currencyCode($raw) ];
	}


	/**
	 * human formatter that auto-uses currency_code when present
	 */
	public static function format($value): string
	{
		// unwrap kirby field
		if ($value instanceof Field) {
			$value = $value->value();
		}

		$amount = null;
		$divisor = 100;
		$code = null;

		// full etsy money array
		if (is_array($value)) {
			if (isset($value['amount'])) {
				$amount  = $value['amount'];
				$divisor = isset($value['divisor']) && $value['divisor'] > 0
					? (float)$value['divisor']
						: 100.0;
				$code    = $value['currency_code'] ?? null;
			} elseif (isset($value['price'])) {
				// nested
				return self::format($value['price']);
			}
		}

		// json string of the array
		if (is_string($value)) {
			$trim = trim($value);
			if ($trim !== '' && ($trim[0] === '{' || $trim[0] === '[')) {
				$decoded = json_decode($trim, true);
				if (json_last_error() === JSON_ERROR_NONE) {
					return self::format($decoded);
				}
			}
		}

		// raw numerics as fallback
		if ($amount === null && is_numeric($value)) {
			$amount = $value;
			$divisor = str_contains($value, '.') ? 1 : 100;
		}

		if ($amount === null) {
			return '';
		}

		$num = $amount / $divisor;


		$symbols = [
			'USD'=>'$', 'CAD'=>'$', 'AUD'=>'$', 'NZD'=>'$',
			'EUR'=>'€', 'GBP'=>'£', 'JPY'=>'¥', 'CNY'=>'¥',
			'SEK'=>'kr','NOK'=>'kr','DKK'=>'kr', 'CHF'=>'CHF',
		];

		$symbol = $symbols[$code] ?? '';
		return $symbol . number_format($num, 2, '.', '');
	}

}
