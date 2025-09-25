<?php

return [
	/**
	 * remove understores from text
	 * usage: $page->state()->removeUnderscores()
	 *        $page->state()->removeUnderscores(['case' => 'title'])
	 */
	'removeUnderscores' => function (array $opts = []): string {
		$val = $this->value();
		if ($val === '') return '';
		$out = str_replace('_', ' ', $val);

		// optional casing
		$case = $opts['case'] ?? null;
		return match ($case) {
			'ucfirst' => ucfirst(strtolower($out)),
			'title'   => ucwords(strtolower($out)),
			'lower'   => strtolower($out),
			'upper'   => strtoupper($out),
			default   => $out,
		};
	},

];
