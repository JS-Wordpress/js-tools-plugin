<?php

declare(strict_types=1);

use JSTools\Contact\Failure;
use JSTools\Gallery\Access;
use JSTools\Gallery\Galleries;
use JSTools\Gallery\GalleryDatabase;
use JSTools\Gallery\Images;
use JSTools\Gallery\Schema;
use JSTools\Gallery\Storage;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/WordPressDoubles.php';

/** Synthetic SQL/collaborator boundary tests; NOT native MySQL, filesystem or concurrency evidence.
 * Isolated processes let production-named collaborator doubles replace sibling classes.
 */
#[RunTestsInSeparateProcesses]
#[PreserveGlobalState(false)]
final class GalleryServiceTest extends TestCase {
	private GalleryDatabase $db;
	private Storage $storage;
	private Images $images;
	private Access $access;
	private Galleries $galleries;
	private const DTO_KEYS = ['id', 'title', 'date', 'status', 'hasPassword', 'photoCount', 'revision', 'createdAt', 'updatedAt', 'coverPhotoId', 'coverUrl'];
	private const PHOTO_KEYS = ['id', 'uuid', 'width', 'height', 'thumbWidth', 'thumbHeight', 'takenAt', 'sourceHash', 'thumbUrl', 'webUrl', 'downloadUrl'];

	protected function setUp(): void {
		require_once __DIR__ . '/GalleryServiceFakes.php';
		require_once __DIR__ . '/ContactTestSupport.php';
		require_once __DIR__ . '/GalleryTestSupport.php';
		TestState::$options = [];
		$this->db = new GalleryDatabase();
		$this->storage = new Storage();
		$this->images = new Images();
		$this->access = new Access();
		$this->galleries = new Galleries($this->db, new Schema($this->db), $this->storage, $this->images, $this->access);
	}

	protected function tearDown(): void {
		foreach ($this->images->outputs as $path) { self::assertFileDoesNotExist($path, 'Processed temp files are always removed.'); }
	}

	private function failure(int $status, callable $operation): Failure {
		try { $operation(); }
		catch (Failure $error) { self::assertSame($status, $error->status, $error->getMessage()); return $error; }
		self::fail('Expected failure ' . $status);
	}

	private function invalid(callable $operation): void {
		try { $operation(); self::fail('Expected invalid input.'); }
		catch (InvalidArgumentException $error) { self::assertNotInstanceOf(Failure::class, $error); }
	}

	private function gallery(array $replace = []): array {
		return $this->galleries->create(array_replace(['title' => 'Summer camp', 'date' => '2026-07-14', 'status' => 'draft'], $replace));
	}

	private function upload(string $content = 'synthetic image bytes'): array {
		$path = (string) tempnam(sys_get_temp_dir(), 'gallery-upload');
		file_put_contents($path, $content);
		GalleryServiceState::$uploaded[] = $path;
		return ['name' => 'IMG_0001.jpg', 'type' => 'image/jpeg', 'tmp_name' => $path, 'error' => UPLOAD_ERR_OK, 'size' => strlen($content)];
	}

	private function mutations(): array {
		return array_values(array_filter($this->db->sql, static fn(string $sql): bool => preg_match('/^(INSERT|UPDATE|DELETE)/', $sql) === 1));
	}

	public function testCreateGetUpdateAndListUseExactDtoAndRevisionCas(): void {
		$created = $this->gallery(['title' => '  Summer camp  ']);
		self::assertSame(self::DTO_KEYS, array_keys($created));
		self::assertSame(['id' => 1, 'title' => 'Summer camp', 'date' => '2026-07-14', 'status' => 'draft', 'hasPassword' => false, 'photoCount' => 0, 'revision' => 1], array_slice($created, 0, 7));
		self::assertMatchesRegularExpression('/\A\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}Z\z/', $created['createdAt']);
		self::assertSame('', $this->db->data['galleries'][1]['password_hash']);
		self::assertSame($created, $this->galleries->get(1));
		$updated = $this->galleries->update(1, ['title' => 'Renamed', 'date' => '2026-07-15', 'status' => 'draft', 'revision' => 1]);
		self::assertSame(2, $updated['revision']);
		self::assertSame('Renamed', $updated['title']);
		self::assertSame($created['createdAt'], $updated['createdAt']);
		$this->failure(409, fn() => $this->galleries->update(1, ['title' => 'Stale', 'date' => '2026-07-15', 'status' => 'draft', 'revision' => 1]));
		$this->failure(404, fn() => $this->galleries->get(99));
		$this->failure(404, fn() => $this->galleries->update(99, ['title' => 'Missing', 'date' => '2026-07-15', 'status' => 'draft', 'revision' => 1]));
		$older = $this->gallery(['title' => 'Older', 'date' => '2025-01-01']);
		self::assertSame([$updated, $older], $this->galleries->list());
		self::assertSame(2, count(array_filter($this->db->sql, static fn(string $sql): bool => str_starts_with($sql, 'INSERT INTO test_only_js_tools_galleries') && str_contains($sql, 'IS_USED_LOCK'))));
	}

	public function testValidationRejectsUnsafeInputBeforeAnyMutation(): void {
		$this->gallery();
		$this->db->sql = [];
		$base = ['title' => 'Title', 'date' => '2026-01-01', 'status' => 'draft'];
		$bad = [
			['title' => ''], ['title' => '   '], ['title' => str_repeat('a', 121)], ['title' => '<b>Bold</b>'], ['title' => "Line\nbreak"], ['title' => "\x07"], ['title' => "\xff"], ['title' => 5],
			['date' => '1999-12-31'], ['date' => '2101-01-01'], ['date' => '2026-02-30'], ['date' => '2026-1-01'], ['date' => 20260101],
			['status' => 'public'], ['status' => 'trash'], ['extra' => true],
		];
		foreach ($bad as $replace) { $this->invalid(fn() => $this->galleries->create(array_replace($base, $replace))); }
		$this->invalid(fn() => $this->galleries->create(['title' => 'Missing date', 'status' => 'draft']));
		$this->invalid(fn() => $this->galleries->create($base + ['revision' => 1]));
		self::assertSame(str_repeat('ä', 120), $this->galleries->create(array_replace($base, ['title' => str_repeat('ä', 120)]))['title']);
		$this->db->sql = [];
		foreach (['1', 0, -1, 9007199254740992, null, 1.0] as $revision) {
			$this->invalid(fn() => $this->galleries->update(1, $base + ['revision' => $revision]));
		}
		$this->invalid(fn() => $this->galleries->update(1, $base));
		$this->invalid(fn() => $this->galleries->update(0, $base + ['revision' => 1]));
		foreach (['short77', str_repeat('p', 201), 12345678, ''] as $password) {
			$this->invalid(fn() => $this->galleries->setPassword(1, ['password' => $password, 'revision' => 1]));
		}
		$this->invalid(fn() => $this->galleries->setPassword(1, ['password' => 'long enough', 'revision' => 1, 'extra' => 1]));
		$this->invalid(fn() => $this->galleries->setPassword(1, ['password' => 'long enough']));
		$this->invalid(fn() => $this->galleries->delete(1, 0));
		self::assertSame([], $this->mutations());
	}

	public function testPublishRequiresPasswordAndPasswordChangesRevokeByRevision(): void {
		$this->invalid(fn() => $this->gallery(['status' => 'published']));
		$this->gallery();
		$start = (int) $this->db->data['galleries'][1]['password_revision'];
		$publish = ['title' => 'Summer camp', 'date' => '2026-07-14', 'status' => 'published'];
		$this->invalid(fn() => $this->galleries->update(1, $publish + ['revision' => 1]));
		self::assertSame(1, $this->db->data['galleries'][1]['revision']);
		$secured = $this->galleries->setPassword(1, ['password' => 'correct horse', 'revision' => 1]);
		self::assertSame(self::DTO_KEYS, array_keys($secured));
		self::assertTrue($secured['hasPassword']);
		self::assertSame(2, $secured['revision']);
		self::assertSame($start + 1, $this->db->data['galleries'][1]['password_revision']);
		self::assertTrue(\JSTools\Gallery\Password::verify('correct horse', $this->db->data['galleries'][1]['password_hash']));
		self::assertStringNotContainsString('correct horse', implode("\n", $this->db->sql));
		$this->failure(409, fn() => $this->galleries->setPassword(1, ['password' => 'another secret', 'revision' => 1]));
		self::assertSame('published', $this->galleries->update(1, $publish + ['revision' => 2])['status']);
		$this->galleries->setPassword(1, ['password' => str_repeat('€', 200), 'revision' => 3]);
		self::assertSame(['id' => 1, 'title' => 'Summer camp', 'date' => '2026-07-14', 'status' => 'published', 'password_revision' => $start + 2], $this->galleries->publicGallery(1));
		self::assertNull($this->galleries->publicGallery(99));
		self::assertNull($this->galleries->publicGallery(0));
	}

	public function testManagerAuthorityIsFreshBeforeAndInsideWrites(): void {
		$this->access->manager = false;
		foreach ([fn() => $this->galleries->list(), fn() => $this->galleries->get(1), fn() => $this->gallery(), fn() => $this->galleries->storage(false), fn() => $this->galleries->photos(1, 1, 10), fn() => $this->galleries->upload(1, $this->upload()), fn() => $this->galleries->deletePhotos(1, ['ids' => [1]]), fn() => $this->galleries->delete(1, 1)] as $operation) {
			$this->failure(403, $operation);
		}
		self::assertSame([], $this->db->sql);
		self::assertSame([], $this->images->processed);
		$this->access->manager = true;
		$this->gallery();
		$before = $this->db->data;
		$this->db->afterWrite = function (): void { $this->access->manager = false; };
		$this->failure(403, fn() => $this->galleries->update(1, ['title' => 'Revoked', 'date' => '2026-07-14', 'status' => 'draft', 'revision' => 1]));
		self::assertSame($before, $this->db->data);
		self::assertSame([], $this->db->locks);
		self::assertFalse($this->db->suppressed);
		$this->access->manager = true;
		$this->db->afterCommit = function (): void { $this->access->manager = false; };
		$this->failure(503, fn() => $this->galleries->update(1, ['title' => 'Committed', 'date' => '2026-07-14', 'status' => 'draft', 'revision' => 1]));
		self::assertSame('Committed', $this->db->data['galleries'][1]['title'], 'A post-COMMIT denial is reported as uncertain, not as a retryable 403.');
	}

	public function testStorageLockAndCommitFailuresRollBackOrReportUncertainty(): void {
		$this->gallery();
		$body = ['title' => 'Changed', 'date' => '2026-07-14', 'status' => 'draft', 'revision' => 1];
		$before = $this->db->data;
		foreach (['failure', 'lock', 'connection', 'unavailable'] as $mode) {
			if ($mode === 'failure') { $this->db->failOn = 'UPDATE'; }
			if ($mode === 'lock') { $this->db->afterWrite = function (): void { $this->db->locks = []; }; }
			if ($mode === 'connection') { $this->db->afterWrite = function (): void { $this->db->reconnectOn = 'SELECT CONNECTION_ID'; }; }
			if ($mode === 'unavailable') { $this->db->lockAvailable = false; }
			$this->failure(503, fn() => $this->galleries->update(1, $body));
			self::assertSame($before, $this->db->data, $mode);
			self::assertSame([], $this->db->locks, $mode);
			$this->db->failOn = null;
			$this->db->lockAvailable = true;
		}
		$this->db->loseCommit = true;
		$this->failure(503, fn() => $this->galleries->update(1, $body));
		$this->db->loseCommit = false;
		$this->db->afterCommit = function (): void { $this->db->data['galleries'][1]['title'] = 'Concurrent'; };
		$this->failure(503, fn() => $this->galleries->update(1, $body));
	}

	public function testUploadProcessesOutsideTransactionStoresBothSizesAndReturnsPhotoDto(): void {
		$this->gallery();
		$file = $this->upload('first image');
		$this->images->during = function (): void { self::assertSame([], $this->db->locks, 'Image processing runs outside the DB lock.'); };
		$result = $this->galleries->upload(1, $file);
		self::assertSame(['photo', 'duplicate'], array_keys($result));
		self::assertFalse($result['duplicate']);
		$photo = $result['photo'];
		self::assertSame(self::PHOTO_KEYS, array_keys($photo));
		self::assertMatchesRegularExpression('/\A[0-9a-f]{8}-[0-9a-f]{4}-4[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}\z/', $photo['uuid']);
		self::assertSame(['id' => 1, 'uuid' => $photo['uuid'], 'width' => 2048, 'height' => 1365, 'thumbWidth' => 480, 'thumbHeight' => 320, 'takenAt' => '2026-06-01T10:00:00', 'sourceHash' => hash('sha256', 'first image')], array_slice($photo, 0, 8));
		self::assertSame('https://test-only.invalid/?js-tools-photo=' . $photo['uuid'] . '&size=thumb', $photo['thumbUrl']);
		self::assertSame('https://test-only.invalid/?js-tools-photo=' . $photo['uuid'] . '&size=web', $photo['webUrl']);
		self::assertSame('https://test-only.invalid/?js-tools-photo=' . $photo['uuid'] . '&size=web&download=1', $photo['downloadUrl']);
		self::assertSame([$file['tmp_name']], $this->images->processed);
		self::assertEqualsCanonicalizing([[1, $photo['uuid'], 'web'], [1, $photo['uuid'], 'thumb']], $this->storage->stored);
		self::assertSame(123456, $this->db->data['photos'][1]['bytes']);
		self::assertSame(1, $this->galleries->get(1)['photoCount']);
		self::assertSame(['photos' => [$photo], 'total' => 1, 'page' => 1, 'perPage' => 50], $this->galleries->photos(1, 1, 50));
		$encoded = json_encode([$photo, $this->galleries->list(), $this->galleries->photos(1, 1, 50)]);
		self::assertStringNotContainsString('/private/', $encoded);
		self::assertStringNotContainsString('password', $encoded);
	}

	/** MySQL may reuse a deleted gallery's id after a restart; old guest cookies must not open the new gallery. */
	public function testPasswordRevisionStartsRandomSoReusedIdsNeverMatchOldGrants(): void {
		$this->gallery();
		$this->gallery(['title' => 'Other']);
		$first = (int) $this->db->data['galleries'][1]['password_revision'];
		$second = (int) $this->db->data['galleries'][2]['password_revision'];
		self::assertGreaterThan(1000, $first);
		self::assertNotSame($first, $second);
	}

	public function testDuplicateUploadReturnsExistingRowWithoutProcessingOrStoring(): void {
		$this->gallery();
		$first = $this->galleries->upload(1, $this->upload('same bytes'))['photo'];
		$this->storage->stored = [];
		self::assertSame(['photo' => $first, 'duplicate' => true], $this->galleries->upload(1, $this->upload('same bytes')));
		self::assertCount(1, $this->images->processed);
		self::assertSame([], $this->storage->stored);
		$this->gallery(['title' => 'Other']);
		self::assertFalse($this->galleries->upload(2, $this->upload('same bytes'))['duplicate'], 'Duplicates are per gallery.');
	}

	public function testClientSourceHashDeduplicatesResizedBytesOfTheSameOriginal(): void {
		$this->gallery();
		$original = hash('sha256', 'original camera file');
		$first = $this->galleries->upload(1, $this->upload('resized in browser A'), $original)['photo'];
		self::assertSame($original, $first['sourceHash']);
		self::assertSame($original, $this->db->data['photos'][1]['source_hash']);
		$this->storage->stored = [];
		self::assertSame(['photo' => $first, 'duplicate' => true], $this->galleries->upload(1, $this->upload('resized in browser B'), $original), 'Resized bytes differ; the original hash identifies the photo.');
		self::assertCount(1, $this->images->processed);
		self::assertSame([], $this->storage->stored);
		$plain = $this->galleries->upload(1, $this->upload('resized in browser A'));
		self::assertFalse($plain['duplicate'], 'Without a client hash the uploaded bytes are hashed.');
		self::assertSame(hash('sha256', 'resized in browser A'), $plain['photo']['sourceHash']);
	}

	public function testUploadTakenAtPrefersFileExifThenClientThenUploadTime(): void {
		$this->gallery();
		$this->images->takenAt = '2026-06-01 10:00:00';
		self::assertSame('2026-06-01T10:00:00', $this->galleries->upload(1, $this->upload('exif'), null, '2024-01-02T03:04:05')['photo']['takenAt']);
		$this->images->takenAt = null;
		self::assertSame('2024-01-02T03:04:05', $this->galleries->upload(1, $this->upload('client'), null, '2024-01-02T03:04:05')['photo']['takenAt']);
		self::assertSame('2100-12-31T23:59:59', $this->galleries->upload(1, $this->upload('edge'), null, '2100-12-31T23:59:59')['photo']['takenAt']);
		self::assertSame('2000-01-01T00:00:00', $this->galleries->upload(1, $this->upload('first'), null, '2000-01-01T00:00:00')['photo']['takenAt']);
		GalleryServiceState::$now = '2026-12-10 12:34:56';
		self::assertSame('2026-12-10T12:34:56', $this->galleries->upload(1, $this->upload('neither'))['photo']['takenAt']);
	}

	public function testInvalidOptionalUploadFieldsAreRejectedBeforeProcessing(): void {
		$this->gallery();
		$this->db->sql = [];
		$hash = hash('sha256', 'x');
		foreach (['', strtoupper($hash), substr($hash, 1), $hash . '0', ' ' . $hash, $hash . "\n", str_repeat('g', 64)] as $sourceHash) {
			$this->invalid(fn() => $this->galleries->upload(1, $this->upload(), $sourceHash));
		}
		foreach (['', '2024-01-02 03:04:05', '2024-01-02T03:04', '2024-02-30T10:00:00', '2023-02-29T10:00:00', '1999-12-31T23:59:59', '2101-01-01T00:00:00', '2024-01-02T24:00:00', '2024-01-02T03:60:00', '2024-01-02T03:04:60', '2024-1-02T03:04:05', '2024-01-02T03:04:05Z', "2024-01-02T03:04:05\n"] as $takenAt) {
			$this->invalid(fn() => $this->galleries->upload(1, $this->upload(), null, $takenAt));
		}
		self::assertSame([], $this->images->processed);
		self::assertSame([], $this->mutations());
		$this->images->takenAt = null;
		self::assertSame('2024-02-29T00:00:00', $this->galleries->upload(1, $this->upload(), $hash, '2024-02-29T00:00:00')['photo']['takenAt']);
	}

	public function testUploadRejectsUntrustedFilesUnavailableStorageAndMissingGalleryBeforeProcessing(): void {
		$this->gallery();
		$file = $this->upload();
		foreach ([['error' => UPLOAD_ERR_INI_SIZE], ['tmp_name' => '/etc/passwd'], ['tmp_name' => ['array']], ['error' => '0']] as $replace) {
			$this->invalid(fn() => $this->galleries->upload(1, array_replace($file, $replace)));
		}
		$this->invalid(fn() => $this->galleries->upload(1, []));
		$this->failure(404, fn() => $this->galleries->upload(99, $file));
		$this->storage->accepts = false;
		$this->failure(503, fn() => $this->galleries->upload(1, $file));
		self::assertSame([], $this->images->processed);
		$this->storage->accepts = true;
		$this->images->failure = new InvalidArgumentException('Unsupported image.');
		$this->invalid(fn() => $this->galleries->upload(1, $file));
		$this->images->failure = new RuntimeException('synthetic decoder failure');
		$error = $this->failure(422, fn() => $this->galleries->upload(1, $file));
		self::assertStringNotContainsString('synthetic', $error->getMessage());
		self::assertSame([], $this->db->data['photos']);
		self::assertSame([], $this->storage->stored);
	}

	public function testUploadRemovesStoredFilesWhenStoreInsertOrGalleryCheckFails(): void {
		$this->gallery();
		$this->storage->failStore = 'thumb';
		$this->failure(503, fn() => $this->galleries->upload(1, $this->upload('a')));
		self::assertCount(1, $this->storage->deletedPhotos);
		$this->storage->failStore = null;
		$this->db->failOn = 'INSERT INTO test_only_js_tools_gallery_photos';
		$this->failure(503, fn() => $this->galleries->upload(1, $this->upload('b')));
		self::assertCount(2, $this->storage->deletedPhotos);
		$this->db->failOn = null;
		$this->images->during = function (): void { unset($this->db->data['galleries'][1]); };
		$this->failure(404, fn() => $this->galleries->upload(1, $this->upload('c')));
		self::assertCount(3, $this->storage->deletedPhotos);
		self::assertSame([], $this->db->data['photos']);
		foreach ($this->storage->deletedPhotos as $index => [$galleryId, $uuid]) {
			self::assertSame(1, $galleryId);
			self::assertContains($uuid, array_column($this->storage->stored, 1), (string) $index);
		}
	}

	public function testConcurrentDuplicateResolvesToCommittedRowAndPostCommitFailureKeepsFiles(): void {
		$this->gallery();
		$this->images->during = function (): void {
			$this->db->data['photos'][50] = ['id' => 50, 'gallery_id' => 1, 'uuid' => '00000000-0000-4000-8000-000000000050', 'source_hash' => hash('sha256', 'raced'), 'taken_at' => '2026-01-01 00:00:00', 'width' => 10, 'height' => 10, 'thumb_width' => 5, 'thumb_height' => 5, 'bytes' => 1, 'created_at' => '2026-01-01 00:00:00'];
		};
		$result = $this->galleries->upload(1, $this->upload('raced'));
		self::assertTrue($result['duplicate']);
		self::assertSame(50, $result['photo']['id']);
		self::assertCount(1, $this->db->data['photos']);
		self::assertSame([[1, $this->storage->stored[0][1]]], $this->storage->deletedPhotos, 'Our redundant files are removed.');
		$this->storage->deletedPhotos = [];
		$this->db->loseCommit = true;
		$this->failure(503, fn() => $this->galleries->upload(1, $this->upload('uncertain')));
		self::assertSame([], $this->storage->deletedPhotos, 'Files are kept once COMMIT was attempted.');
	}

	public function testDeletePhotosValidatesOwnershipThenRemovesRowsAndFiles(): void {
		$this->gallery();
		$this->gallery(['title' => 'Other']);
		$a = $this->galleries->upload(1, $this->upload('a'))['photo'];
		$b = $this->galleries->upload(1, $this->upload('b'))['photo'];
		$foreign = $this->galleries->upload(2, $this->upload('c'))['photo'];
		$this->db->sql = [];
		foreach ([[], [$a['id'], $a['id']], ['1'], [0], array_fill(0, 201, 1), range(1, 201)] as $ids) {
			$this->invalid(fn() => $this->galleries->deletePhotos(1, ['ids' => $ids]));
		}
		$this->invalid(fn() => $this->galleries->deletePhotos(1, ['ids' => [1], 'revision' => 1]));
		$this->invalid(fn() => $this->galleries->deletePhotos(1, ['ids' => ['x' => 1]]));
		$this->failure(404, fn() => $this->galleries->deletePhotos(1, ['ids' => [$a['id'], $foreign['id']]]));
		$this->failure(404, fn() => $this->galleries->deletePhotos(99, ['ids' => [$a['id']]]));
		self::assertSame([], $this->mutations());
		self::assertCount(3, $this->db->data['photos']);
		self::assertSame(['deleted' => 2], $this->galleries->deletePhotos(1, ['ids' => [$b['id'], $a['id']]]));
		self::assertSame([$foreign['id']], array_keys($this->db->data['photos']));
		self::assertEqualsCanonicalizing([[1, $a['uuid']], [1, $b['uuid']]], $this->storage->deletedPhotos);
		$c = $this->galleries->upload(1, $this->upload('d'))['photo'];
		$this->storage->failDelete = true;
		$this->failure(503, fn() => $this->galleries->deletePhotos(1, ['ids' => [$c['id']]]));
		self::assertArrayNotHasKey($c['id'], $this->db->data['photos'], 'Rows are deleted before files.');
	}

	public function testDeleteGalleryRemovesRowsInTransactionThenFiles(): void {
		$this->gallery();
		$this->gallery(['title' => 'Keep']);
		$this->galleries->upload(1, $this->upload('a'));
		$kept = $this->galleries->upload(2, $this->upload('b'))['photo'];
		$this->failure(409, fn() => $this->galleries->delete(1, 2));
		$this->failure(404, fn() => $this->galleries->delete(99, 1));
		self::assertSame([], $this->storage->deletedGalleries);
		$this->db->afterWrite = function (): void { $this->db->failOn = 'DELETE FROM test_only_js_tools_galleries'; };
		$this->failure(503, fn() => $this->galleries->delete(1, 1));
		self::assertCount(2, $this->db->data['photos'], 'Photo rows are rolled back with the gallery row.');
		self::assertSame([], $this->storage->deletedGalleries);
		$this->db->failOn = null;
		self::assertSame(['deleted' => true], $this->galleries->delete(1, 1));
		self::assertSame([2], array_keys($this->db->data['galleries']));
		self::assertSame([$kept['id']], array_keys($this->db->data['photos']));
		self::assertSame([1], $this->storage->deletedGalleries);
		$this->storage->failDelete = true;
		$this->failure(503, fn() => $this->galleries->delete(2, 1));
		self::assertSame([], $this->db->data['galleries']);
	}

	public function testPhotosPagingOrderAndPublicProjection(): void {
		$this->gallery(['title' => 'Draft']);
		$this->gallery(['title' => 'Old', 'date' => '2024-05-01']);
		$this->gallery(['title' => 'New', 'date' => '2026-08-01']);
		foreach ([2, 3] as $id) {
			$revision = $this->galleries->setPassword($id, ['password' => 'synthetic secret', 'revision' => 1])['revision'];
			$gallery = $this->galleries->get($id);
			$this->galleries->update($id, ['title' => $gallery['title'], 'date' => $gallery['date'], 'status' => 'published', 'revision' => $revision]);
		}
		foreach (['2026-06-03 09:00:00', '2026-06-01 09:00:00', '2026-06-02 09:00:00'] as $index => $takenAt) {
			$this->images->takenAt = $takenAt;
			$this->galleries->upload(3, $this->upload('photo ' . $index));
		}
		$page = $this->galleries->photos(3, 1, 2);
		self::assertSame(['2026-06-01T09:00:00', '2026-06-02T09:00:00'], array_column($page['photos'], 'takenAt'));
		self::assertSame([3, 2, 1, 2], [$page['total'], $page['perPage'], $page['page'], count($page['photos'])]);
		self::assertSame(['2026-06-03T09:00:00'], array_column($this->galleries->photos(3, 2, 2)['photos'], 'takenAt'));
		foreach ([[0, 10], [1, 0], [1, 201], [100001, 10]] as [$number, $size]) {
			$this->invalid(fn() => $this->galleries->photos(3, $number, $size));
			$this->invalid(fn() => $this->galleries->publicPhotos(3, $number, $size));
		}
		$this->failure(404, fn() => $this->galleries->photos(99, 1, 10));
		self::assertSame([['id' => 3, 'title' => 'New', 'date' => '2026-08-01', 'photoCount' => 3, 'coverUrl' => null], ['id' => 2, 'title' => 'Old', 'date' => '2024-05-01', 'photoCount' => 0, 'coverUrl' => null]], $this->galleries->publicList());
		$public = $this->galleries->publicPhotos(3, 1, 2);
		self::assertSame(['photos', 'total'], array_keys($public));
		self::assertSame(array_slice($page['photos'], 0, 2), $public['photos']);
		self::assertSame(3, $public['total']);
		$this->access->manager = false;
		self::assertCount(2, $this->galleries->publicList(), 'Public projections need no manager authority; callers apply Access::canView.');
		self::assertSame(1, $this->galleries->publicGallery(1)['id']);
	}

	public function testCoverMustBelongToTheGalleryUsesCasAndIsPublicOnlyWhenPublished(): void {
		$this->gallery();
		$this->gallery(['title' => 'Other']);
		$photo = $this->galleries->upload(1, $this->upload('cover'))['photo'];
		$foreign = $this->galleries->upload(2, $this->upload('foreign'))['photo'];
		self::assertNull($this->galleries->get(1)['coverPhotoId']);
		$this->db->sql = [];
		foreach ([['photoId' => $photo['id']], ['photoId' => '1', 'revision' => 1], ['photoId' => 0, 'revision' => 1], ['photoId' => $photo['id'], 'revision' => 1, 'extra' => 1]] as $body) {
			$this->invalid(fn() => $this->galleries->setCover(1, $body));
		}
		$this->failure(404, fn() => $this->galleries->setCover(1, ['photoId' => $foreign['id'], 'revision' => 1]));
		$this->failure(409, fn() => $this->galleries->setCover(1, ['photoId' => $photo['id'], 'revision' => 7]));
		self::assertSame([], $this->mutations());
		$this->access->manager = false;
		$this->failure(403, fn() => $this->galleries->setCover(1, ['photoId' => $photo['id'], 'revision' => 1]));
		$this->access->manager = true;
		$covered = $this->galleries->setCover(1, ['photoId' => $photo['id'], 'revision' => 1]);
		self::assertSame(self::DTO_KEYS, array_keys($covered));
		self::assertSame([$photo['id'], $photo['thumbUrl'], 2], [$covered['coverPhotoId'], $covered['coverUrl'], $covered['revision']]);
		self::assertSame($covered, $this->galleries->get(1));
		self::assertSame([], $this->galleries->publicList(), 'Drafts stay out of the public list.');
		$revision = $this->galleries->setPassword(1, ['password' => 'synthetic secret', 'revision' => 2])['revision'];
		$this->galleries->update(1, ['title' => 'Summer camp', 'date' => '2026-07-14', 'status' => 'published', 'revision' => $revision]);
		self::assertSame([['id' => 1, 'title' => 'Summer camp', 'date' => '2026-07-14', 'photoCount' => 1, 'coverUrl' => $photo['thumbUrl']]], $this->galleries->publicList());
		$removed = $this->galleries->setCover(1, ['photoId' => null, 'revision' => $revision + 1]);
		self::assertSame([null, null], [$removed['coverPhotoId'], $removed['coverUrl']]);
		self::assertSame(0, $this->db->data['galleries'][1]['cover_photo_id']);
		self::assertNull($this->galleries->publicList()[0]['coverUrl']);
	}

	public function testDeletingTheCoverPhotoClearsTheCoverInTheSameTransaction(): void {
		$this->gallery();
		$cover = $this->galleries->upload(1, $this->upload('cover'))['photo'];
		$other = $this->galleries->upload(1, $this->upload('other'))['photo'];
		$revision = $this->galleries->setCover(1, ['photoId' => $cover['id'], 'revision' => 1])['revision'];
		$this->galleries->deletePhotos(1, ['ids' => [$other['id']]]);
		self::assertSame($cover['id'], $this->galleries->get(1)['coverPhotoId'], 'Deleting another photo keeps the cover.');
		$this->db->failOn = 'SET cover_photo_id = 0';
		$this->failure(503, fn() => $this->galleries->deletePhotos(1, ['ids' => [$cover['id']]]));
		self::assertArrayHasKey($cover['id'], $this->db->data['photos'], 'A failed cover reset rolls the photo deletion back.');
		$this->db->failOn = null;
		self::assertSame(['deleted' => 1], $this->galleries->deletePhotos(1, ['ids' => [$cover['id']]]));
		$gallery = $this->galleries->get(1);
		self::assertSame([null, null, $revision], [$gallery['coverPhotoId'], $gallery['coverUrl'], $gallery['revision']], 'The dependent reset keeps the editor revision.');
	}

	public function testStorageReportsStatusAndUploadLimitWithoutPath(): void {
		$this->storage->status = ['status' => 'protected', 'location' => 'uploads'];
		self::assertSame(['status' => 'protected', 'location' => 'uploads', 'maxUploadBytes' => 26214400], $this->galleries->storage(true));
		GalleryServiceState::$maxUpload = 8388608;
		self::assertSame(8388608, $this->galleries->storage(false)['maxUploadBytes']);
		self::assertSame([true, false], $this->storage->statusCalls);
	}
}
