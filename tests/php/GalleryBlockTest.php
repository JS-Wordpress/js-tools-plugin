<?php

declare(strict_types=1);

use JSTools\Gallery\Access;
use JSTools\Gallery\Block;
use JSTools\Gallery\Galleries;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\TestCase;

#[RunTestsInSeparateProcesses]
#[PreserveGlobalState(false)]
final class GalleryBlockTest extends TestCase {
	private Galleries $galleries;
	private Access $access;
	private Block $block;

	protected function setUp(): void {
		require_once __DIR__ . '/GalleryBlockTestSupport.php';
		$this->galleries = new Galleries();
		$this->access = new Access();
		$this->block = new Block($this->galleries, $this->access);
		$this->galleries->list = [
			['id' => 7, 'title' => 'Summer <camp>', 'date' => '2026-07-14', 'photoCount' => 130, 'coverUrl' => null],
			['id' => 3, 'title' => 'Spring', 'date' => '2026-03-01', 'photoCount' => 1, 'coverUrl' => null],
		];
		$this->galleries->galleries = [
			7 => ['id' => 7, 'title' => 'Summer <camp>', 'date' => '2026-07-14', 'status' => 'published', 'password_revision' => 2],
			9 => ['id' => 9, 'title' => 'Secret draft', 'date' => '2026-08-01', 'status' => 'draft', 'password_revision' => 0],
		];
		$this->galleries->total = 130;
		$_GET = ['lang' => 'de', 'q' => 'a b&c'];
	}

	public function testListShowsPublishedGalleriesWithoutImagesAndKeepsQueryArgs(): void {
		$html = $this->block->render([]);
		self::assertTrue(defined('DONOTCACHEPAGE'));
		self::assertStringStartsWith('<section class="wp-block-js-tools-galleries js-tools-galleries"', $html);
		self::assertStringContainsString('Summer &lt;camp&gt;', $html);
		self::assertStringNotContainsString('<camp>', $html);
		self::assertStringContainsString('<time datetime="2026-07-14">14. July 2026</time>', $html);
		self::assertStringContainsString('130 photos', $html);
		self::assertStringContainsString('1 photo<', $html);
		self::assertStringContainsString('href="https://test-only.invalid/fotos/?lang=de&amp;q=a+b%26c&amp;js-gallery=7"', $html);
		self::assertStringNotContainsString('<img', $html);
		self::assertStringNotContainsString('js-tools-photo', $html);
		self::assertSame([['publicList']], $this->galleries->calls);
	}

	public function testListCardsAreSingleLinksWithPublicCoverOrNeutralPlaceholder(): void {
		$this->galleries->list[0]['coverUrl'] = 'https://test-only.invalid/?js-tools-photo=00000000-0000-4000-8000-000000000007&size=thumb';
		$html = $this->block->render([]);
		self::assertSame(2, substr_count($html, '<a class="js-tools-galleries__card"'));
		self::assertSame(2, substr_count($html, '<a '), 'The whole card is the only link.');
		self::assertSame(1, substr_count($html, '<img '));
		self::assertStringContainsString('<a class="js-tools-galleries__card" href="https://test-only.invalid/fotos/?lang=de&amp;q=a+b%26c&amp;js-gallery=7"><span class="js-tools-galleries__cover"><img src="https://test-only.invalid/?js-tools-photo=00000000-0000-4000-8000-000000000007&amp;size=thumb" alt="" loading="lazy" decoding="async"></span>', $html);
		self::assertSame(1, substr_count($html, 'js-tools-galleries__placeholder'));
		self::assertStringContainsString('aria-hidden="true" focusable="false"', $html);
	}

	public function testEmptyListAndServiceFailureAreNeutral(): void {
		$this->galleries->list = [];
		self::assertStringContainsString('No galleries are available yet.', $this->block->render([]));
		$this->galleries->failure = new RuntimeException('database path /secret');
		$html = $this->block->render([]);
		self::assertStringContainsString('Galleries are currently unavailable.', $html);
		self::assertStringNotContainsString('/secret', $html);
	}

	public function testViewableGalleryRendersPagedThumbnailGridWithLightboxData(): void {
		$this->access->viewable = true;
		$_GET += ['js-gallery' => '7', 'js-gallery-page' => '2', 'js-gallery-error' => 'password'];
		$html = $this->block->render([]);
		self::assertContains(['publicPhotos', 7, 2, 60], $this->galleries->calls);
		self::assertSame([$this->galleries->galleries[7]], $this->access->checked);
		self::assertStringContainsString('<h2', $html);
		self::assertStringContainsString('Summer &lt;camp&gt;', $html);
		self::assertStringContainsString('130 photos', $html);
		self::assertSame(60, substr_count($html, '<img '));
		self::assertStringContainsString('alt="Photo 61 of 130"', $html);
		self::assertStringContainsString('alt="Photo 120 of 130"', $html);
		self::assertStringNotContainsString('alt="Photo 121 of 130"', $html);
		self::assertStringContainsString('src="https://test-only.invalid/?js-tools-photo=00000000-0000-4000-8000-000000000061&amp;size=thumb" width="480" height="320" loading="lazy" decoding="async"', $html);
		self::assertStringContainsString('href="https://test-only.invalid/?js-tools-photo=00000000-0000-4000-8000-000000000061&amp;size=web"', $html);
		self::assertStringContainsString('data-download="https://test-only.invalid/?js-tools-photo=00000000-0000-4000-8000-000000000061&amp;size=web&amp;download=1"', $html);
		self::assertStringContainsString('data-js-tools-gallery', $html);
		self::assertStringContainsString('data-total="130"', $html);
		self::assertStringContainsString('href="https://test-only.invalid/fotos/?lang=de&amp;q=a+b%26c"', $html, 'back link drops gallery args');
		self::assertStringContainsString('href="https://test-only.invalid/fotos/?lang=de&amp;q=a+b%26c&amp;js-gallery=7"', $html, 'previous page is page 1 without page arg');
		self::assertStringContainsString('href="https://test-only.invalid/fotos/?lang=de&amp;q=a+b%26c&amp;js-gallery=7&amp;js-gallery-page=3"', $html);
		self::assertStringContainsString('Page 2 of 3', $html);
		self::assertStringContainsString('aria-label="Previous page"', $html);
		self::assertStringContainsString('aria-label="Next page"', $html);
		self::assertStringNotContainsString('aria-disabled', $html);
		self::assertLessThan(strpos($html, 'js-tools-galleries__grid'), strpos($html, 'js-tools-galleries__pagination'), 'Paging sits in the header row above the photos.');
		self::assertStringNotContainsString('password', strtolower(strip_tags($html)));
	}

	public function testPageBeyondLastFallsBackAndInvalidPageIsFirst(): void {
		$this->access->viewable = true;
		$_GET = ['js-gallery' => '7', 'js-gallery-page' => '99'];
		$html = $this->block->render([]);
		self::assertContains(['publicPhotos', 7, 3, 60], $this->galleries->calls);
		self::assertSame(10, substr_count($html, '<img '));
		self::assertStringNotContainsString('js-gallery-page=4', $html);
		self::assertMatchesRegularExpression('/<a class="js-tools-galleries__page" role="link" aria-disabled="true" aria-label="Next page">/', $html, 'The last page shows a disabled next button without a link.');
		foreach (['0', '-1', '2abc', '1.5', ['2']] as $page) {
			$this->galleries->calls = [];
			$_GET = ['js-gallery' => '7', 'js-gallery-page' => $page];
			$this->block->render([]);
			self::assertContains(['publicPhotos', 7, 1, 60], $this->galleries->calls);
		}
	}

	public function testLockedGalleryShowsOnlyFocusedPasswordForm(): void {
		$_GET += ['js-gallery' => '7', 'js-gallery-page' => '2', 'js-gallery-error' => 'password'];
		$html = $this->block->render([]);
		self::assertStringNotContainsString('<img', $html);
		self::assertStringNotContainsString('js-tools-photo', $html);
		self::assertNotContains('publicPhotos', array_column($this->galleries->calls, 0));
		self::assertStringContainsString('<form class="js-tools-galleries__unlock" method="post" action="https://test-only.invalid/wp-admin/admin-post.php"', $html);
		self::assertStringContainsString('<input type="hidden" name="action" value="js_tools_gallery_unlock">', $html);
		self::assertStringContainsString('<input type="hidden" name="gallery" value="7">', $html);
		self::assertStringContainsString('<input type="hidden" name="return" value="https://test-only.invalid/fotos/?lang=de&amp;q=a+b%26c&amp;js-gallery=7&amp;js-gallery-page=2">', $html);
		self::assertMatchesRegularExpression('/<input type="password" id="([^"]+)" name="password" autocomplete="current-password" required autofocus aria-invalid="true" aria-describedby="[^"]+">/', $html);
		preg_match('/<label for="([^"]+)">/', $html, $label);
		self::assertStringContainsString('id="' . $label[1] . '"', $html);
		self::assertStringContainsString('role="alert"', $html);
		self::assertStringContainsString('The password is incorrect.', $html);
		self::assertStringContainsString('Summer &lt;camp&gt;', $html);
	}

	public function testUnlockErrorMessagesAndUnknownErrorIgnored(): void {
		foreach (['throttled' => 'Too many attempts.', 'unavailable' => 'could not be unlocked'] as $error => $message) {
			$_GET = ['js-gallery' => '7', 'js-gallery-error' => $error];
			self::assertStringContainsString($message, $this->block->render([]));
		}
		$_GET = ['js-gallery' => '7', 'js-gallery-error' => '<script>'];
		$html = $this->block->render([]);
		self::assertStringNotContainsString('role="alert"', $html);
		self::assertStringNotContainsString('aria-invalid', $html);
		self::assertStringNotContainsString('script', $html);
	}

	public function testMissingDraftAndInvalidIdsAreIndistinguishable(): void {
		$this->access->viewable = true;
		$outputs = [];
		foreach (['404', '9', '0', '-7', '07', 'abc', '1e3', '99999999999999999999', ['7']] as $id) {
			$_GET = ['js-gallery' => $id];
			$outputs[] = $this->block->render([]);
		}
		foreach ($outputs as $html) {
			self::assertSame($outputs[0], $html);
			self::assertStringContainsString('This gallery is not available.', $html);
			self::assertStringNotContainsString('Secret draft', $html);
			self::assertStringNotContainsString('<form', $html);
			self::assertStringNotContainsString('<img', $html);
		}
		self::assertSame([['publicGallery', 404], ['publicGallery', 9]], $this->galleries->calls);
	}

	public function testEditorPreviewNeverRendersPhotosEvenForViewers(): void {
		$this->access->viewable = true;
		$_GET = ['js-gallery' => '7'];
		GalleryTestState::$admin = true;
		$html = $this->block->render([]);
		self::assertStringNotContainsString('<img', $html);
		self::assertStringContainsString('130 photos', $html);
		self::assertSame([['publicList']], $this->galleries->calls);
		GalleryTestState::$admin = false;
		define('REST_REQUEST', true);
		$this->galleries->calls = [];
		self::assertStringNotContainsString('<img', $this->block->render([]));
		self::assertSame([['publicList']], $this->galleries->calls);
	}

	public function testRegisterUsesBlockMetadataAndViewScript(): void {
		$this->block->register();
		self::assertSame(JS_TOOLS_URL . 'assets/galleries/view.js', GalleryTestState::$scripts['js-tools-galleries-view']);
		self::assertSame(JS_TOOLS_URL . 'assets/galleries/editor.js', GalleryTestState::$scripts['js-tools-galleries-editor']);
		self::assertSame(JS_TOOLS_URL . 'assets/galleries/style.css', GalleryTestState::$styles['js-tools-galleries']);
		self::assertSame([$this->block, 'render'], GalleryTestState::$blocks[JS_TOOLS_PATH . 'assets/galleries/block.json']['render_callback']);
		$metadata = json_decode((string) file_get_contents(JS_TOOLS_PATH . 'assets/galleries/block.json'), true);
		self::assertSame('js-tools/galleries', $metadata['name']);
		self::assertSame('js-tools-galleries-view', $metadata['viewScript']);
		self::assertSame('js-tools-galleries-editor', $metadata['editorScript']);
		self::assertSame('js-tools-galleries', $metadata['style']);
	}

	/** Classic themes send headers before blocks render; unlock state must be uncacheable before that. */
	public function testGalleryRequestsAreMarkedUncacheableBeforeOutput(): void {
		$this->block->register();
		[$callback] = GalleryTestState::$actions['template_redirect'];
		$callback();
		self::assertSame(0, GalleryTestState::$nocache, 'The shared list stays cacheable.');
		$_GET['js-gallery'] = '7';
		$callback();
		self::assertSame(1, GalleryTestState::$nocache);
		self::assertTrue(defined('DONOTCACHEPAGE'));
	}

	public function testPageBeyondTheServiceLimitFallsBackToTheLastPage(): void {
		$_GET = ['js-gallery' => '7', 'js-gallery-page' => '100001'];
		$this->access->viewable = true;
		$html = $this->block->render();
		self::assertStringNotContainsString('currently unavailable', $html);
		self::assertStringContainsString('js-tools-galleries__grid', $html);
	}
}
