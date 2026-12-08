<?php

declare(strict_types=1);

use JSTools\AppIcons;
use JSTools\Assets;
use JSTools\Workspace;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/WordPressDoubles.php';

/** URL and bootstrap boundary tests with synthetic site functions, not WordPress HTTP tests. */
final class WorkspaceTest extends TestCase {
	protected function setUp(): void {
		TestState::$home = 'https://test-only.invalid/subdirectory';
		TestState::$workspacePath = 'intern';
		TestState::$pageConflict = false;
	}

	public function testWorkspaceBasenameIncludesWordPressSubdirectory(): void {
		$workspace = new Workspace(new Assets());
		self::assertSame('/subdirectory/intern/', $workspace->basePath());
		self::assertSame('https://test-only.invalid/subdirectory/intern/', $workspace->url());
		TestState::$workspacePath = 'team/workspace';
		self::assertSame('/subdirectory/team/workspace/', $workspace->basePath());
	}

	public function testInvalidFilterPathCannotEscapeWorkspace(): void {
		TestState::$workspacePath = '../wp-admin';
		self::assertSame('intern', (new Workspace(new Assets()))->slug());
	}

	public function testExistingWordPressPageIsDetected(): void {
		$workspace = new Workspace(new Assets());
		self::assertFalse($workspace->hasPageConflict());
		TestState::$pageConflict = true;
		self::assertTrue($workspace->hasPageConflict());
	}

	public function testBootstrapPreservesPlainPermalinkRestUrlAndSubdirectory(): void {
		ob_start();
		try {
			(new ReflectionMethod(Workspace::class, 'mount'))->invoke(new Workspace(new Assets()), 'admin');
			$html = ob_get_contents();
		} finally {
			ob_end_clean();
		}
		self::assertStringContainsString('id="js-tools-root" class="js-tools-app"', $html);
		preg_match('~<script[^>]+>(.*)</script>~s', $html, $matches);
		self::assertSame([
			'apiRoot' => 'https://test-only.invalid/subdirectory/?rest_route=/js-tools/v1/',
			'nonce' => 'test-only-nonce', 'basePath' => '/subdirectory/intern/', 'surface' => 'admin', 'locale' => 'de_DE',
		], json_decode($matches[1], true, 512, JSON_THROW_ON_ERROR));
	}

	public function testInstallManifestIconsAreRealPngsAtAdvertisedSizes(): void {
		foreach (AppIcons::manifest() as $icon) {
			$bytes = base64_decode(substr($icon['src'], strlen('data:image/png;base64,')), true);
			self::assertNotFalse($bytes);
			self::assertSame("\x89PNG\r\n\x1a\n", substr($bytes, 0, 8));
			$dimensions = unpack('Nwidth/Nheight', substr($bytes, 16, 8));
			self::assertSame($icon['sizes'], $dimensions['width'] . 'x' . $dimensions['height']);
		}
	}
}
