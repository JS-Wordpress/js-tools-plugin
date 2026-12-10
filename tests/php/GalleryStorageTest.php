<?php

declare(strict_types=1);

use JSTools\Gallery\Storage;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/WordPressDoubles.php';
require_once __DIR__ . '/GalleryInfraTestSupport.php';

/** Real filesystem in an isolated scratch tree; the HTTP probe is a double that reads the probed file from disk. */
final class GalleryStorageTest extends TestCase {
	private const UUID = '0f8fad5b-d9cb-469f-a165-70867728950e';
	private string $base;
	private mixed $documentRoot;

	protected function setUp(): void {
		GalleryInfraState::reset();
		TestState::$options = [];
		$this->documentRoot = $_SERVER['DOCUMENT_ROOT'] ?? null;
		$this->base = GalleryInfraState::scratch('storage');
	}

	protected function tearDown(): void {
		$_SERVER['DOCUMENT_ROOT'] = $this->documentRoot;
		GalleryInfraState::remove($this->base);
	}

	/** WordPress at {base}/public/wp, document root {base}/public: the sibling of ABSPATH is web-reachable. */
	private function insideDocumentRoot(): Storage {
		mkdir($this->base . '/public/wp/wp-content/uploads', 0777, true);
		$_SERVER['DOCUMENT_ROOT'] = $this->base . '/public';
		GalleryInfraState::$uploadBase = $this->base . '/public/wp/wp-content/uploads';
		return new Storage(null, $this->base . '/public/wp/');
	}

	private function outsideDocumentRoot(): Storage {
		mkdir($this->base . '/home/public_html', 0777, true);
		$_SERVER['DOCUMENT_ROOT'] = $this->base . '/home/public_html';
		GalleryInfraState::$uploadBase = $this->base . '/home/public_html/wp-content/uploads';
		return new Storage(null, $this->base . '/home/public_html/');
	}

	/** Simulates a web server that serves (or denies) files below the uploads URL. */
	private function server(bool $servesFiles, int $status = 200): void {
		GalleryInfraState::$remote = function (string $url) use ($servesFiles, $status): array {
			$file = GalleryInfraState::$uploadBase . substr($url, strlen(GalleryInfraState::$uploadUrl));
			if (!$servesFiles) {
				return ['response' => ['code' => 403], 'body' => 'Forbidden'];
			}
			return ['response' => ['code' => $status], 'body' => is_file($file) ? file_get_contents($file) : 'missing'];
		};
	}

	/** The outside directory is keyed per installation; tests locate the single one created. */
	private function privateRoot(string $parent = '/home'): string {
		$roots = glob($this->base . $parent . '/js-tools-private-*', GLOB_ONLYDIR) ?: [];
		$this->assertCount(1, $roots);
		$this->assertMatchesRegularExpression('#/js-tools-private-[0-9a-f]{16}$#', $roots[0]);
		return $roots[0];
	}

	private function source(string $content = 'synthetic-jpeg-bytes'): string {
		$path = $this->base . '/source-' . bin2hex(random_bytes(4)) . '.jpg';
		file_put_contents($path, $content);
		return $path;
	}

	public function testOutsideSiblingIsPrivateWithoutAnyHttpProbe(): void {
		$storage = $this->outsideDocumentRoot();
		$this->assertSame(['status' => 'private', 'location' => 'outside'], $storage->status());
		$this->assertTrue($storage->accepts());
		$this->assertSame([], GalleryInfraState::$requests);
		$root = $this->privateRoot();
		$this->assertDirectoryExists($root . '/galleries');
		$this->assertFileExists($root . '/.htaccess');
		$this->assertStringStartsWith($root . '/galleries/3/', $storage->path(3, self::UUID, 'web'));
	}

	public function testSiblingInsideDocumentRootFallsBackToKeyedUploadsDirectoryWithDenyFiles(): void {
		$storage = $this->insideDocumentRoot();
		$this->server(false);
		$this->assertSame(['status' => 'protected', 'location' => 'uploads'], $storage->status());
		$this->assertDirectoryDoesNotExist($this->base . '/public/js-tools-private');
		$key = TestState::$options['js_tools_gallery_dir_key'];
		$this->assertMatchesRegularExpression('/^[0-9a-f]{16}$/', $key);
		$root = GalleryInfraState::$uploadBase . '/js-tools-private-' . $key;
		$htaccess = (string) file_get_contents($root . '/.htaccess');
		$this->assertStringContainsString('Require all denied', $htaccess);
		$this->assertStringContainsString('Deny from all', $htaccess);
		$this->assertStringContainsString('mod_authz_core', $htaccess);
		$this->assertSame('', trim(str_replace('<?php', '', (string) file_get_contents($root . '/index.php'))));
		$this->assertStringContainsString('accessType="Deny"', (string) file_get_contents($root . '/web.config'));
		[$url, $args] = GalleryInfraState::$requests[0];
		$this->assertStringStartsWith(GalleryInfraState::$uploadUrl . '/js-tools-private-' . $key . '/galleries/', $url);
		$this->assertSame(5, $args['timeout']);
		$this->assertSame(0, $args['redirection']);
		$this->assertSame([], glob($root . '/galleries/probe-*'), 'The probe file must be removed.');
		$this->assertStringNotContainsString($this->base, json_encode(TestState::$options), 'Paths are never persisted for the browser.');
	}

	public function testDirectlyServedProbeIsExposedAndRefusesStorage(): void {
		$storage = $this->insideDocumentRoot();
		$this->server(true);
		$this->assertSame(['status' => 'exposed', 'location' => 'uploads'], $storage->status());
		$this->assertFalse($storage->accepts());
		$source = $this->source();
		try {
			$storage->store(1, self::UUID, 'web', $source);
			$this->fail('An exposed directory must never receive photos.');
		} catch (RuntimeException) {
			$this->assertFileExists($source);
		}
		$this->assertFileDoesNotExist($storage->path(1, self::UUID, 'web'));
	}

	/** Only an explicit 403 proves the deny rules work; redirects, auth walls, CDN 404s and errors prove nothing. */
	public function testOnlyForbiddenProvesProtection(): void {
		$storage = $this->insideDocumentRoot();
		foreach ([200, 301, 302, 401, 404, 500, 503] as $status) {
			GalleryInfraState::$remote = static fn(): array => ['response' => ['code' => $status], 'body' => '<html>Not the probe</html>'];
			$this->assertSame('unverified', $storage->status(true)['status'], (string) $status);
			$this->assertFalse($storage->accepts(), (string) $status);
		}
		$this->server(false);
		$this->assertSame('protected', $storage->status(true)['status']);
	}

	public function testTransportFailureIsUnverifiedAndRefusesStorage(): void {
		$storage = $this->insideDocumentRoot();
		$this->assertSame(['status' => 'unverified', 'location' => 'uploads'], $storage->status());
		$this->assertFalse($storage->accepts());
	}

	public function testUnwritableUploadsAreReported(): void {
		$storage = $this->insideDocumentRoot();
		GalleryInfraState::$uploadError = true;
		$this->assertSame(['status' => 'unwritable', 'location' => 'uploads'], $storage->status());
		$this->assertFalse($storage->accepts());
		$this->expectException(RuntimeException::class);
		$storage->path(1, self::UUID, 'web');
	}

	public function testConfiguredDirectoryWinsAndIsProbedWhenInsideWebRoot(): void {
		$this->insideDocumentRoot();
		$this->server(false);
		$custom = new Storage($this->base . '/public/wp/wp-content/uploads/custom-private', $this->base . '/public/wp/');
		$this->assertSame(['status' => 'protected', 'location' => 'custom'], $custom->status());
		$this->assertCount(1, GalleryInfraState::$requests);
		$outside = new Storage($this->base . '/elsewhere/private', $this->base . '/public/wp/');
		$this->assertSame(['status' => 'private', 'location' => 'custom'], $outside->status(true));
		$this->assertCount(1, GalleryInfraState::$requests, 'A directory outside every web root needs no probe.');
		$this->assertSame(['status' => 'unwritable', 'location' => 'custom'], (new Storage('relative/path', $this->base . '/public/wp/'))->status(true));
	}

	public function testUnknownDocumentRootNeverCreatesTheSiblingDirectory(): void {
		mkdir($this->base . '/cli/wp/wp-content/uploads', 0777, true);
		$_SERVER['DOCUMENT_ROOT'] = '';
		GalleryInfraState::$uploadBase = $this->base . '/cli/wp/wp-content/uploads';
		$this->server(false);
		$this->assertSame('uploads', (new Storage(null, $this->base . '/cli/wp/'))->status()['location']);
		$this->assertSame([], glob($this->base . '/cli/js-tools-private*'));
		$_SERVER['DOCUMENT_ROOT'] = $this->base . '/cli/wp';
		$web = (new Storage(null, $this->base . '/cli/wp/'))->path(1, self::UUID, 'web');
		$_SERVER['DOCUMENT_ROOT'] = '';
		$this->assertSame(['status' => 'private', 'location' => 'outside'], (new Storage(null, $this->base . '/cli/wp/'))->status(true));
		$this->assertSame($web, (new Storage(null, $this->base . '/cli/wp/'))->path(1, self::UUID, 'web'), 'CLI reuses the directory a web request created.');
	}

	public function testStatusIsCachedForADayAndRefreshedExplicitly(): void {
		$storage = $this->insideDocumentRoot();
		$this->server(false);
		$storage->status();
		$storage->status();
		$this->assertTrue((new Storage(null, $this->base . '/public/wp/'))->accepts());
		$this->assertCount(1, GalleryInfraState::$requests);
		$cached = TestState::$options['js_tools_gallery_storage'];
		$this->assertSame(['status', 'location', 'checkedAt'], array_keys($cached));
		$storage->status(true);
		$this->assertCount(2, GalleryInfraState::$requests);
		TestState::$options['js_tools_gallery_storage']['checkedAt'] = time() - 86401;
		$this->server(true);
		$this->assertSame('exposed', (new Storage(null, $this->base . '/public/wp/'))->status()['status']);
		$this->assertCount(3, GalleryInfraState::$requests);
	}

	public function testStoreMovesAtomicallyIntoUuidLayout(): void {
		$storage = $this->outsideDocumentRoot();
		$source = $this->source('web-bytes');
		$storage->store(12, self::UUID, 'web', $source);
		$target = $this->privateRoot() . '/galleries/12/' . self::UUID . '-web.jpg';
		$this->assertSame($target, $storage->path(12, self::UUID, 'web'));
		$this->assertSame('web-bytes', file_get_contents($target));
		$this->assertFileDoesNotExist($source);
		$this->assertSame([self::UUID . '-web.jpg'], array_values(array_diff(scandir(dirname($target)), ['.', '..'])), 'No temporary file remains.');
		$replacement = $this->source('replacement');
		$storage->store(12, self::UUID, 'web', $replacement);
		$this->assertSame('replacement', file_get_contents($target));
	}

	public function testFailedStoreLeavesNoPartialFile(): void {
		$storage = $this->outsideDocumentRoot();
		try {
			$storage->store(12, self::UUID, 'web', $this->base . '/missing-source.jpg');
			$this->fail('A missing source must fail.');
		} catch (RuntimeException) {
			$this->assertSame([], array_values(array_diff(scandir($this->privateRoot() . '/galleries/12'), ['.', '..'])));
		}
	}

	/** @return array<string,array{int,string,string}> */
	public static function invalidReferences(): array {
		return [
			'zero id' => [0, self::UUID, 'web'],
			'negative id' => [-1, self::UUID, 'web'],
			'traversal uuid' => [1, '../../wp-config', 'web'],
			'uppercase uuid' => [1, strtoupper(self::UUID), 'web'],
			'uuid with suffix' => [1, self::UUID . "/x", 'web'],
			'uuid with newline' => [1, self::UUID . "\n", 'web'],
			'not version 4' => [1, '0f8fad5b-d9cb-169f-a165-70867728950e', 'web'],
			'original size' => [1, self::UUID, 'original'],
			'traversal size' => [1, self::UUID, '../web'],
		];
	}

	#[\PHPUnit\Framework\Attributes\DataProvider('invalidReferences')]
	public function testPathRejectsAnythingOutsideTheContract(int $id, string $uuid, string $size): void {
		$storage = $this->outsideDocumentRoot();
		$this->expectException(InvalidArgumentException::class);
		$storage->path($id, $uuid, $size);
	}

	public function testDeletePhotoAndGalleryStayInsideTheirOwnDirectory(): void {
		$storage = $this->outsideDocumentRoot();
		$other = '7c9e6679-7425-40de-944b-e07fc1f90ae7';
		$storage->store(4, self::UUID, 'web', $this->source());
		$storage->store(4, self::UUID, 'thumb', $this->source());
		$storage->store(4, $other, 'web', $this->source());
		$storage->store(5, self::UUID, 'web', $this->source());
		$storage->deletePhoto(4, self::UUID);
		$this->assertFileDoesNotExist($storage->path(4, self::UUID, 'web'));
		$this->assertFileDoesNotExist($storage->path(4, self::UUID, 'thumb'));
		$this->assertFileExists($storage->path(4, $other, 'web'));
		$storage->deletePhoto(4, self::UUID);
		$victim = $this->base . '/victim';
		mkdir($victim);
		file_put_contents($victim . '/keep.txt', 'keep');
		symlink($victim, dirname($storage->path(4, $other, 'web')) . '/link');
		$storage->deleteGallery(4);
		$this->assertDirectoryDoesNotExist(dirname($storage->path(4, $other, 'web')));
		$this->assertFileExists($victim . '/keep.txt', 'Symlinks are removed, never followed.');
		$this->assertFileExists($storage->path(5, self::UUID, 'web'));
		$storage->deleteGallery(4);
	}

	public function testCleanupRemovesOnlyOldOrphanNumericDirectories(): void {
		$storage = $this->outsideDocumentRoot();
		foreach ([1, 2, 3] as $id) {
			$storage->store($id, self::UUID, 'web', $this->source());
		}
		$galleries = $this->privateRoot() . '/galleries';
		touch($galleries . '/1', time() - 7200);
		touch($galleries . '/2', time() - 7200);
		mkdir($galleries . '/notes');
		touch($galleries . '/notes', time() - 7200);
		file_put_contents($galleries . '/1/.' . self::UUID . '-web-abc.tmp', 'partial');
		touch($galleries . '/1/.' . self::UUID . '-web-abc.tmp', time() - 90000);
		file_put_contents($galleries . '/1/.' . self::UUID . '-thumb-def.tmp', 'in progress');
		$storage->cleanup([1]);
		$this->assertFileExists($storage->path(1, self::UUID, 'web'));
		$this->assertDirectoryDoesNotExist($galleries . '/2');
		$this->assertDirectoryExists($galleries . '/3', 'A recently written directory may belong to a gallery created after the id snapshot.');
		$this->assertDirectoryExists($galleries . '/notes');
		$this->assertFileDoesNotExist($galleries . '/1/.' . self::UUID . '-web-abc.tmp');
		$this->assertFileExists($galleries . '/1/.' . self::UUID . '-thumb-def.tmp');
	}

	/** cPanel production and a cloned staging site sit side by side and may share the copied directory key. */
	public function testSiblingInstallationsNeverShareOrCleanEachOthersPhotos(): void {
		mkdir($this->base . '/home/public_html', 0777, true);
		mkdir($this->base . '/home/staging', 0777, true);
		$_SERVER['DOCUMENT_ROOT'] = $this->base . '/home/public_html';
		$production = new Storage(null, $this->base . '/home/public_html/');
		$_SERVER['DOCUMENT_ROOT'] = $this->base . '/home/staging';
		$staging = new Storage(null, $this->base . '/home/staging/');
		$_SERVER['DOCUMENT_ROOT'] = $this->base . '/home/public_html';
		$production->store(1, self::UUID, 'web', $this->source());
		$this->assertNotSame(dirname($production->path(1, self::UUID, 'web')), dirname($staging->path(1, self::UUID, 'web')));
		touch(dirname($production->path(1, self::UUID, 'web')), time() - 7200);
		$staging->cleanup([]);
		$staging->deleteGallery(1);
		$this->assertFileExists($production->path(1, self::UUID, 'web'));
	}

	/** An addon domain lives inside the main site's document root: its parent folder is publicly served. */
	public function testParentThatIsItselfAWebRootIsNeverPrivate(): void {
		mkdir($this->base . '/home/public_html/addon/wp-content/uploads', 0777, true);
		file_put_contents($this->base . '/home/public_html/index.php', '<?php');
		$_SERVER['DOCUMENT_ROOT'] = $this->base . '/home/public_html/addon';
		GalleryInfraState::$uploadBase = $this->base . '/home/public_html/addon/wp-content/uploads';
		$this->server(false);
		$this->assertSame(['status' => 'protected', 'location' => 'uploads'], (new Storage(null, $this->base . '/home/public_html/addon/'))->status());
		$this->assertSame([], glob($this->base . '/home/public_html/js-tools-private*'));
	}
}
