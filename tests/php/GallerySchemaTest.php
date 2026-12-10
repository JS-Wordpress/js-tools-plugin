<?php

declare(strict_types=1);

use JSTools\Gallery\GalleryDatabase;
use JSTools\Gallery\Schema;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/WordPressDoubles.php';
require_once __DIR__ . '/GalleryTestSupport.php';

/** Synthetic DDL/verification tests; not native MySQL evidence. */
final class GallerySchemaTest extends TestCase {
	private array $previousOptions;

	protected function setUp(): void {
		$this->previousOptions = TestState::$options;
		TestState::$options = [];
	}

	protected function tearDown(): void {
		TestState::$options = $this->previousOptions;
	}

	public function testCreatesThreeVerifiedInnoDbTablesAndRecordsVersion(): void {
		$db = new GalleryDatabase();
		$schema = new Schema($db);
		self::assertTrue($schema->ensure());
		self::assertSame(2, TestState::$options['js_tools_gallery_schema_version']);
		self::assertSame(['test_only_js_tools_galleries', 'test_only_js_tools_gallery_photos', 'test_only_js_tools_gallery_limits'], [$schema->table('galleries'), $schema->table('photos'), $schema->table('limits')]);
		self::assertSame(['galleries', 'photos', 'limits'], array_keys($db->ddl));
		self::assertStringContainsString('id bigint unsigned NOT NULL AUTO_INCREMENT, title varchar(120) NOT NULL, gallery_date date NOT NULL, status varchar(9) NOT NULL, password_hash varchar(255) NOT NULL, password_revision bigint unsigned NOT NULL, revision bigint unsigned NOT NULL, created_at datetime NOT NULL, updated_at datetime NOT NULL, cover_photo_id bigint unsigned NOT NULL DEFAULT 0, PRIMARY KEY (id), KEY status_date (status,gallery_date)', $db->ddl['galleries']);
		self::assertStringContainsString('gallery_id bigint unsigned NOT NULL, uuid char(36) NOT NULL, source_hash char(64) NOT NULL, taken_at datetime NOT NULL, width int unsigned NOT NULL, height int unsigned NOT NULL, thumb_width int unsigned NOT NULL, thumb_height int unsigned NOT NULL, bytes int unsigned NOT NULL, created_at datetime NOT NULL, PRIMARY KEY (id), UNIQUE KEY uuid (uuid), UNIQUE KEY gallery_source (gallery_id,source_hash), KEY gallery_order (gallery_id,taken_at,id)', $db->ddl['photos']);
		self::assertStringContainsString('(bucket char(64) NOT NULL, hits int unsigned NOT NULL, window_start bigint unsigned NOT NULL, PRIMARY KEY (bucket))', $db->ddl['limits']);
		foreach ($db->ddl as $ddl) { self::assertStringContainsString('ENGINE=InnoDB test-only collation', $ddl); }
		self::assertSame([], $db->locks);
		self::assertFalse($db->suppressed);
		$db->sql = [];
		self::assertTrue($schema->ensure());
		self::assertSame([], $db->sql, 'Ready state is cached per request.');
		$this->expectException(InvalidArgumentException::class);
		$schema->table('users');
	}

	public function testCurrentVersionStillVerifiesWithoutDdl(): void {
		$db = new GalleryDatabase();
		self::assertTrue((new Schema($db))->ensure());
		$db->sql = [];
		self::assertTrue((new Schema($db))->ensure());
		self::assertSame([], array_values(array_filter($db->sql, static fn(string $sql): bool => str_starts_with($sql, 'CREATE'))));
		self::assertNotSame([], array_values(array_filter($db->sql, static fn(string $sql): bool => str_starts_with($sql, 'SHOW COLUMNS'))));
	}

	public function testVersionOneTablesGainTheCoverColumnOnceAndKeepTheirRows(): void {
		$db = new GalleryDatabase();
		self::assertTrue((new Schema($db))->ensure());
		$db->ddl['galleries'] = str_replace(', cover_photo_id bigint unsigned NOT NULL DEFAULT 0', '', $db->ddl['galleries']);
		$db->data['galleries'][4] = ['id' => 4, 'title' => 'Existing', 'revision' => 3];
		TestState::$options['js_tools_gallery_schema_version'] = 1;
		$db->sql = [];
		self::assertTrue((new Schema($db))->ensure());
		self::assertSame(['ALTER TABLE `test_only_js_tools_galleries` ADD COLUMN cover_photo_id bigint unsigned NOT NULL DEFAULT 0'], array_values(array_filter($db->sql, static fn(string $sql): bool => str_starts_with($sql, 'ALTER'))));
		self::assertSame(['id' => 4, 'title' => 'Existing', 'revision' => 3, 'cover_photo_id' => 0], $db->data['galleries'][4]);
		self::assertSame(2, TestState::$options['js_tools_gallery_schema_version']);
		// An upgrade interrupted after ALTER but before the version write repeats without a second ALTER.
		TestState::$options['js_tools_gallery_schema_version'] = 1;
		$db->sql = [];
		self::assertTrue((new Schema($db))->ensure());
		self::assertSame([], array_values(array_filter($db->sql, static fn(string $sql): bool => str_starts_with($sql, 'ALTER'))));
		$db->ddl['galleries'] = str_replace(', cover_photo_id bigint unsigned NOT NULL DEFAULT 0', '', $db->ddl['galleries']);
		TestState::$options['js_tools_gallery_schema_version'] = 1;
		$db->failOn = 'ALTER TABLE';
		self::assertFalse((new Schema($db))->ensure());
		self::assertSame(1, TestState::$options['js_tools_gallery_schema_version'], 'A failed migration fails closed.');
	}

	public function testFailsClosedForFutureVersionLockEngineColumnsAndIndexes(): void {
		TestState::$options['js_tools_gallery_schema_version'] = 3;
		self::assertFalse((new Schema(new GalleryDatabase()))->ensure());
		TestState::$options = [];
		$db = new GalleryDatabase();
		$db->lockAvailable = false;
		self::assertFalse((new Schema($db))->ensure());
		$cases = [
			'engine' => static function (GalleryDatabase $db): void { $db->validSchema = false; },
			'indexes' => static function (GalleryDatabase $db): void { $db->validIndexes = false; },
			'column type' => static function (GalleryDatabase $db): void { $db->tamperDdl = static fn(string $ddl): string => str_replace('source_hash char(64)', 'source_hash char(40)', $ddl); },
			'missing column' => static function (GalleryDatabase $db): void { $db->tamperDdl = static fn(string $ddl): string => str_replace(', window_start bigint unsigned NOT NULL', '', $ddl); },
			'non-unique source' => static function (GalleryDatabase $db): void { $db->tamperDdl = static fn(string $ddl): string => str_replace('UNIQUE KEY gallery_source', 'KEY gallery_source', $ddl); },
			'index order' => static function (GalleryDatabase $db): void { $db->tamperDdl = static fn(string $ddl): string => str_replace('(gallery_id,taken_at,id)', '(gallery_id,id,taken_at)', $ddl); },
			'create failure' => static function (GalleryDatabase $db): void { $db->failOn = 'CREATE TABLE'; },
		];
		foreach ($cases as $label => $breaks) {
			TestState::$options = [];
			$db = new GalleryDatabase();
			$breaks($db);
			self::assertFalse((new Schema($db))->ensure(), $label);
			self::assertArrayNotHasKey('js_tools_gallery_schema_version', TestState::$options, $label);
			self::assertSame([], $db->locks, $label);
		}
	}
}
