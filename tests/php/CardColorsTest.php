<?php

declare(strict_types=1);

use JSTools\Team\CardColors;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/WordPressDoubles.php';

/** Synthetic Gutenberg settings; does not load a theme or WordPress. */
final class CardColorsTest extends TestCase {
	protected function tearDown(): void {
		TestState::$globalColors = [];
	}

	public function testPaletteOriginsMergeWithCustomPriorityAndExposeOnlyPresetFields(): void {
		TestState::$globalColors = ['palette' => [
			'default' => [['slug' => 'base', 'name' => 'Base', 'color' => '#fff'], ['slug' => 'accent', 'name' => 'Core', 'color' => '#111']],
			'theme' => [['slug' => 'accent', 'name' => 'Theme', 'color' => '#222']],
			'custom' => [['slug' => 'accent', 'name' => 'Custom', 'color' => '#333', 'extra' => 'ignored']],
		]];
		self::assertSame([
			['slug' => 'base', 'name' => 'Base', 'color' => '#fff'],
			['slug' => 'accent', 'name' => 'Custom', 'color' => '#333'],
		], CardColors::choices());
		CardColors::validate('accent');
	}

	public function testDisabledDefaultPaletteKeepsThemeAndRejectsCoreOnlyChoice(): void {
		TestState::$globalColors = ['defaultPalette' => false, 'palette' => [
			'default' => [['slug' => 'core', 'name' => 'Core', 'color' => '#111']],
			'theme' => [['slug' => 'accent', 'name' => 'Accent', 'color' => '#222']],
		]];
		self::assertSame(['accent'], array_column(CardColors::choices(), 'slug'));
		$this->expectException(InvalidArgumentException::class);
		CardColors::validate('core');
	}

	public function testEmptyPaletteAllowsThemeDefaultAndFiltersMalformedPresets(): void {
		TestState::$globalColors = ['palette' => ['theme' => [null, [], ['slug' => 'bad slug', 'name' => 'Bad', 'color' => '#fff'], ['slug' => 'good', 'name' => 1, 'color' => '#fff']]]];
		self::assertSame([], CardColors::choices());
		CardColors::validate('');
		$this->expectException(InvalidArgumentException::class);
		CardColors::validate('missing');
	}
}
