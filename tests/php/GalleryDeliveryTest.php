<?php

declare(strict_types=1);

use JSTools\Gallery\Access;
use JSTools\Gallery\Delivery;
use JSTools\Gallery\GalleryInfraDatabase;
use JSTools\Gallery\Schema;
use JSTools\Gallery\Storage;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/WordPressDoubles.php';
require_once __DIR__ . '/GalleryInfraTestSupport.php';

/** Response decisions and redirects; emission (header/readfile/exit) is a thin untested shell. */
final class GalleryDeliveryTest extends TestCase {
	private const PHOTO = '0f8fad5b-d9cb-469f-a165-70867728950e';
	private const DRAFT_PHOTO = '7c9e6679-7425-40de-944b-e07fc1f90ae7';
	private const OTHER_PHOTO = '16fd2706-8baf-433b-82eb-8c7fada847da';
	private string $base;
	private mixed $documentRoot;
	private GalleryInfraDatabase $db;
	private Storage $storage;
	private Access $access;
	private Delivery $delivery;

	protected function setUp(): void {
		GalleryInfraState::reset();
		TestState::$options = [];
		TestState::$home = 'https://test-only.invalid/subdirectory';
		TestState::$users = [12 => new WP_User(12, ['js_tools_leiter']), 13 => new WP_User(13, ['js_tools_gruppenleiter'])];
		TestState::$userMetaCache = null;
		TestState::$afterUserRead = null;
		$this->documentRoot = $_SERVER['DOCUMENT_ROOT'] ?? null;
		$this->base = GalleryInfraState::scratch('delivery');
		mkdir($this->base . '/public_html', 0777, true);
		$_SERVER['DOCUMENT_ROOT'] = $this->base . '/public_html';
		$this->db = new GalleryInfraDatabase();
		$this->db->galleries = [
			5 => ['id' => 5, 'title' => 'Sommerlager Österreich 2026!', 'status' => 'published', 'password_hash' => \JSTools\Gallery\Password::hash('correct horse', ['cost' => 4]), 'password_revision' => 3],
			6 => ['id' => 6, 'title' => 'Entwurf', 'status' => 'draft', 'password_hash' => '', 'password_revision' => 0],
			8 => ['id' => 8, 'title' => 'Andere', 'status' => 'published', 'password_hash' => \JSTools\Gallery\Password::hash('other secret', ['cost' => 4]), 'password_revision' => 1],
		];
		$this->db->photos = [
			41 => ['gallery_id' => 5, 'uuid' => self::PHOTO],
			42 => ['gallery_id' => 6, 'uuid' => self::DRAFT_PHOTO],
			43 => ['gallery_id' => 8, 'uuid' => self::OTHER_PHOTO],
		];
		$this->storage = new Storage(null, $this->base . '/public_html/');
		foreach ([[5, self::PHOTO], [6, self::DRAFT_PHOTO], [8, self::OTHER_PHOTO]] as [$gallery, $uuid]) {
			foreach (['thumb', 'web'] as $size) {
				$source = $this->base . '/source.jpg';
				file_put_contents($source, "{$uuid}-{$size}-bytes");
				$this->storage->store($gallery, $uuid, $size, $source);
			}
		}
		$schema = new Schema($this->db);
		$this->access = new Access($this->db, $schema);
		$this->delivery = new Delivery($this->db, $schema, $this->storage, $this->access);
	}

	protected function tearDown(): void {
		$_SERVER['DOCUMENT_ROOT'] = $this->documentRoot;
		GalleryInfraState::remove($this->base);
	}

	private function signIn(int $userId): void {
		TestState::$cookieUser = $userId;
		$_COOKIE[LOGGED_IN_COOKIE] = 'synthetic-logged-in';
	}

	/** @return array{status:int,headers:array<string,string>,path:?string,body:string} */
	private function get(string $uuid, string $size = 'thumb', array $extra = [], string $method = 'GET', string $ifNoneMatch = ''): array {
		return $this->delivery->photo(['js-tools-photo' => $uuid, 'size' => $size] + $extra, $method, $ifNoneMatch);
	}

	public function testRegistersLateInitUnlockHandlersAndDailyCleanup(): void {
		$this->delivery->register();
		$this->assertSame([[$this->delivery, 'serve'], 99], GalleryInfraState::$actions['init'][0]);
		$this->assertSame([$this->delivery, 'unlock'], GalleryInfraState::$actions['admin_post_js_tools_gallery_unlock'][0][0]);
		$this->assertSame([$this->delivery, 'unlock'], GalleryInfraState::$actions['admin_post_nopriv_js_tools_gallery_unlock'][0][0]);
		$this->assertSame([$this->delivery, 'cleanup'], GalleryInfraState::$actions['js_tools_gallery_cleanup'][0][0]);
		$this->assertSame('daily', GalleryInfraState::$events['js_tools_gallery_cleanup'][1]);
		$scheduled = GalleryInfraState::$events;
		$this->delivery->register();
		$this->assertSame($scheduled, GalleryInfraState::$events, 'Scheduling is idempotent.');
	}

	public function testUrlIsAQueryOnTheHomeUrl(): void {
		$this->assertSame('https://test-only.invalid/subdirectory/?js-tools-photo=' . self::PHOTO . '&size=thumb', Delivery::url(self::PHOTO, 'thumb'));
		$this->assertSame('https://test-only.invalid/subdirectory/?js-tools-photo=' . self::PHOTO . '&size=web&download=1', Delivery::url(self::PHOTO, 'web', true));
	}

	public function testMemberReceivesThePrivateFileWithExactHeaders(): void {
		$this->signIn(12);
		$response = $this->get(self::PHOTO);
		$this->assertSame(200, $response['status']);
		$this->assertSame($this->storage->path(5, self::PHOTO, 'thumb'), $response['path']);
		$this->assertSame([
			'Content-Type' => 'image/jpeg',
			'Content-Length' => (string) strlen(self::PHOTO . '-thumb-bytes'),
			'Cache-Control' => 'private, no-cache',
			'ETag' => '"' . self::PHOTO . '-thumb"',
			'Vary' => 'Cookie',
			'X-Content-Type-Options' => 'nosniff',
			'X-Robots-Tag' => 'noindex, nofollow',
			'Referrer-Policy' => 'same-origin',
			'Content-Disposition' => 'inline',
		], $response['headers']);
	}

	public function testDeniedAndMissingAreIndistinguishable(): void {
		$denied = $this->get(self::PHOTO);
		$this->assertSame(404, $denied['status']);
		$this->assertNull($denied['path']);
		$this->assertSame($denied, $this->get('3f2504e0-4f89-41d3-9a0c-0305e82c3301'));
		$this->assertSame($denied, $this->get('../../wp-config'));
		$this->assertSame($denied, $this->get(self::PHOTO, 'original'));
		$this->assertSame($denied, $this->get(self::PHOTO, 'thumb', ['download' => '1']), 'Downloads are web size only.');
		$this->assertSame($denied, $this->delivery->photo(['js-tools-photo' => [self::PHOTO], 'size' => 'web'], 'GET', ''));
		$this->assertSame('no-store', explode(', ', $denied['headers']['Cache-Control'])[1] ?? null);
		$this->assertSame('nosniff', $denied['headers']['X-Content-Type-Options']);
		$this->signIn(12);
		$this->assertSame($denied, $this->get(self::DRAFT_PHOTO), 'Drafts are never visible to non-managers.');
		unlink($this->storage->path(5, self::PHOTO, 'thumb'));
		$this->assertSame($denied, $this->get(self::PHOTO), 'A missing file is the same 404.');
		$this->db->failOn = 'INNER JOIN';
		$this->assertSame($denied, $this->get(self::PHOTO, 'web'));
	}

	public function testGuestGrantOpensOnlyItsGalleryAndOnlyItsRevision(): void {
		$this->access->grant(5, 3);
		$this->assertSame(200, $this->get(self::PHOTO)['status']);
		$this->assertSame(404, $this->get(self::OTHER_PHOTO)['status'], 'A grant for A cannot read B.');
		$this->db->galleries[5]['password_revision'] = 4;
		$this->assertSame(404, $this->get(self::PHOTO)['status'], 'A password change revokes the grant.');
		$this->db->galleries[5]['password_revision'] = 3;
		$this->db->galleries[5]['status'] = 'draft';
		$this->assertSame(404, $this->get(self::PHOTO)['status']);
	}

	/** The chosen cover of a published gallery is the only anonymous photo, and only as a thumbnail. */
	public function testAnonymousMayLoadOnlyThePublishedCoverThumbnail(): void {
		$this->db->galleries[5]['cover_photo_id'] = 41;
		$this->db->galleries[6]['cover_photo_id'] = 42;
		$cover = $this->get(self::PHOTO);
		$this->assertSame(200, $cover['status']);
		$this->assertSame($this->storage->path(5, self::PHOTO, 'thumb'), $cover['path']);
		$this->assertSame('private, no-cache', $cover['headers']['Cache-Control']);
		$this->assertSame(404, $this->get(self::PHOTO, 'web')['status'], 'The web size still needs access.');
		$this->assertSame(404, $this->get(self::PHOTO, 'web', ['download' => '1'])['status']);
		$this->assertSame(404, $this->get(self::OTHER_PHOTO)['status'], 'A thumbnail that is not the cover stays private.');
		$this->assertSame(404, $this->get(self::DRAFT_PHOTO)['status'], 'A draft gallery cover is not public.');
		$this->db->galleries[5]['cover_photo_id'] = 0;
		$this->assertSame(404, $this->get(self::PHOTO)['status'], 'Removing the cover closes it again.');
	}

	public function testManagerSeesDrafts(): void {
		$this->signIn(13);
		$this->assertSame(200, $this->get(self::DRAFT_PHOTO, 'web')['status']);
	}

	public function testDownloadIsAnAttachmentWithASanitizedName(): void {
		$this->signIn(12);
		$response = $this->get(self::PHOTO, 'web', ['download' => '1']);
		$this->assertSame(200, $response['status']);
		$this->assertSame('attachment; filename="sommerlager-oesterreich-2026-41.jpg"', $response['headers']['Content-Disposition']);
		$this->db->galleries[5]['title'] = '"; filename=evil.exe';
		$this->assertSame('attachment; filename="filename-evil-exe-41.jpg"', $this->get(self::PHOTO, 'web', ['download' => '1'])['headers']['Content-Disposition']);
		$this->db->galleries[5]['title'] = '日本';
		$this->assertSame('attachment; filename="photo-41.jpg"', $this->get(self::PHOTO, 'web', ['download' => '1'])['headers']['Content-Disposition']);
	}

	public function testConditionalAndHeadRequests(): void {
		$this->signIn(12);
		$etag = '"' . self::PHOTO . '-thumb"';
		foreach ([$etag, 'W/' . $etag, '"other", ' . $etag, '*'] as $condition) {
			$response = $this->get(self::PHOTO, 'thumb', [], 'GET', $condition);
			$this->assertSame(304, $response['status'], $condition);
			$this->assertNull($response['path']);
			$this->assertSame('', $response['body']);
			$this->assertSame($etag, $response['headers']['ETag']);
			$this->assertArrayNotHasKey('Content-Length', $response['headers']);
		}
		$this->assertSame(200, $this->get(self::PHOTO, 'thumb', [], 'GET', '"' . self::PHOTO . '-web"')['status']);
		$head = $this->get(self::PHOTO, 'thumb', [], 'HEAD');
		$this->assertSame(200, $head['status']);
		$this->assertNull($head['path']);
		$this->assertSame($this->get(self::PHOTO)['headers'], $head['headers']);
		$_COOKIE = [];
		$this->assertSame(404, $this->get(self::PHOTO, 'thumb', [], 'GET', $etag)['status'], 'Revalidation is authorised too.');
		$this->assertSame('', $this->get(self::PHOTO, 'thumb', [], 'HEAD')['body']);
		$this->assertSame(405, $this->get(self::PHOTO, 'thumb', [], 'POST')['status']);
	}

	public function testUnlockRedirectsBackWithGalleryAndErrorFlags(): void {
		$return = 'https://test-only.invalid/subdirectory/fotos/?js-gallery=5&js-gallery-error=password&keep=1';
		$location = $this->delivery->unlockLocation(['gallery' => '5', 'password' => 'correct horse', 'return' => $return], '203.0.113.9');
		$this->assertSame('https://test-only.invalid/subdirectory/fotos/?keep=1&js-gallery=5', $location);
		$this->assertSame('js_tools_gallery_5', GalleryInfraState::$cookies[0][0]);
		$wrong = $this->delivery->unlockLocation(['gallery' => '5', 'password' => 'wrong', 'return' => $return], '203.0.113.9');
		$this->assertSame('https://test-only.invalid/subdirectory/fotos/?keep=1&js-gallery=5&js-gallery-error=password', $wrong);
		$this->assertStringEndsWith('js-gallery=6&js-gallery-error=unavailable', $this->delivery->unlockLocation(['gallery' => '6', 'password' => 'x', 'return' => $return], '203.0.113.9'));
		$this->assertStringEndsWith('js-gallery=5&js-gallery-error=unavailable', $this->delivery->unlockLocation(['gallery' => '5', 'password' => 'x', 'return' => $return], 'invalid'));
		for ($attempt = 0; $attempt < 9; ++$attempt) {
			$this->delivery->unlockLocation(['gallery' => '5', 'password' => 'wrong', 'return' => $return], '203.0.113.9');
		}
		$this->assertStringEndsWith('js-gallery=5&js-gallery-error=throttled', $this->delivery->unlockLocation(['gallery' => '5', 'password' => 'correct horse', 'return' => $return], '203.0.113.9'));
	}

	public function testUnlockUnslashesThePassword(): void {
		$this->db->galleries[5]['password_hash'] = \JSTools\Gallery\Password::hash("O'Brien \"quoted\"");
		$location = $this->delivery->unlockLocation(['gallery' => '5', 'password' => addslashes("O'Brien \"quoted\""), 'return' => '/subdirectory/fotos/'], '203.0.113.9');
		$this->assertSame('https://test-only.invalid/subdirectory/fotos/?js-gallery=5', $location);
	}

	public function testUnlockNeverRedirectsToAnotherHost(): void {
		$home = 'https://test-only.invalid/subdirectory/?js-gallery=5&js-gallery-error=password';
		foreach (['https://evil.invalid/', '//evil.invalid/x', '/\\evil.invalid', 'javascript:alert(1)', 'http://test-only.invalid/subdirectory/', 'https://test-only.invalid:8443/', "https://test-only.invalid/\nx", ''] as $return) {
			$this->assertSame($home, $this->delivery->unlockLocation(['gallery' => '5', 'password' => 'wrong', 'return' => addslashes($return)], '203.0.113.' . random_int(1, 200)), $return);
		}
		$this->assertSame('https://test-only.invalid/subdirectory/?js-gallery-error=unavailable', $this->delivery->unlockLocation(['gallery' => '5x', 'password' => 'wrong'], '203.0.113.201'));
	}

	public function testCleanupUsesOnlyASuccessfulGalleryRead(): void {
		$galleries = dirname($this->storage->path(5, self::PHOTO, 'web'), 2);
		touch($galleries . '/6', time() - 7200);
		unset($this->db->galleries[6]);
		$this->db->failOn = 'SELECT id FROM';
		$this->delivery->cleanup();
		$this->assertDirectoryExists($galleries . '/6', 'A failed read never means "no galleries".');
		$this->db->failOn = null;
		$this->db->limits = [str_repeat('a', 64) => ['hits' => 3, 'window_start' => time() - 5000], str_repeat('b', 64) => ['hits' => 3, 'window_start' => time()]];
		$this->delivery->cleanup();
		$this->assertDirectoryDoesNotExist($galleries . '/6');
		$this->assertDirectoryExists($galleries . '/5');
		$this->assertSame([str_repeat('b', 64)], array_keys($this->db->limits));
	}

	public function testUndeletableOrphanNeverAbortsTheCleanupCron(): void {
		$galleries = dirname($this->storage->path(5, self::PHOTO, 'web'), 2);
		mkdir($galleries . '/7/locked', 0777, true);
		file_put_contents($galleries . '/7/locked/file.jpg', 'x');
		chmod($galleries . '/7/locked', 0555);
		touch($galleries . '/7', time() - 7200);
		$this->db->limits = [str_repeat('a', 64) => ['hits' => 3, 'window_start' => time() - 5000]];
		try {
			$this->delivery->cleanup();
			$this->assertSame([], $this->db->limits, 'Expired buckets are purged even when a folder cannot be removed.');
		} finally {
			chmod($galleries . '/7/locked', 0777);
		}
	}
}
