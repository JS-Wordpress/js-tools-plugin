<?php

declare(strict_types=1);

namespace JSTools\Team;

/** Current Gutenberg presets, with user customizations overriding theme and core. */
final class CardColors {
	/** @return list<array{slug:string,name:string,color:string}> */
	public static function choices(): array {
		$settings = wp_get_global_settings(['color']);
		$palette = $settings['palette'] ?? [];
		$colors = [];
		foreach (['default', 'theme', 'custom'] as $origin) {
			if ($origin === 'default' && ($settings['defaultPalette'] ?? true) === false) {
				continue;
			}
			foreach ($palette[$origin] ?? [] as $preset) {
				if (!is_array($preset) || !isset($preset['slug'], $preset['name'], $preset['color']) || !is_string($preset['slug']) || !is_string($preset['name']) || !is_string($preset['color'])) {
					continue;
				}
				if (preg_match('/^[a-zA-Z0-9-]{1,64}$/D', $preset['slug']) !== 1) {
					continue;
				}
				$colors[$preset['slug']] = ['slug' => $preset['slug'], 'name' => $preset['name'], 'color' => $preset['color']];
			}
		}
		return array_values($colors);
	}

	public static function validate(mixed $cardColor): void {
		Profile::validateCardColor($cardColor);
		if ($cardColor !== '' && !in_array($cardColor, array_column(self::choices(), 'slug'), true)) {
			throw new \InvalidArgumentException(__('Choose a card color from the current website palette.', 'js-tools'));
		}
	}
}
