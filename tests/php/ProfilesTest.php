<?php

declare(strict_types=1);

use JSTools\Schema;
use JSTools\Team\Profiles;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/WordPressDoubles.php';

/** Repository boundary tests use only synthetic in-memory fixtures, not a database. */
final class ProfilesTest extends TestCase {
	private wpdb $db;
	private Profiles $profiles;

	protected function setUp(): void {
		TestState::$access = [12 => true, 13 => false];
		TestState::$users = [];
		$this->db = new wpdb();
		$this->db->rows = [
			12 => ['user_id' => 12, 'display_name' => 'Test-only Member', 'role_title' => 'Leader', 'bio' => 'Test-only biography', 'status' => 'approved', 'revision' => 3, 'team_role' => 'leiter'],
			13 => ['user_id' => 13, 'display_name' => 'Test-only Revoked', 'role_title' => '', 'bio' => '', 'status' => 'approved', 'revision' => 1, 'team_role' => 'leiter'],
		];
		$this->profiles = new Profiles($this->db, new Schema($this->db));
	}

	public function testPrivatePageBoundsAccountAndProfileReadsAndCountsOnlyCanonicalMembers(): void {
		TestState::$users = [1 => new WP_User(1, ['administrator', 'js_tools_hauptleiter']), 2 => new WP_User(2, ['js_tools_hauptleiter']), 3 => new WP_User(3, ['js_tools_leiter']), 4 => new WP_User(4, ['subscriber'])];
		TestState::$userQueries = [];
		$this->db->rows = [];
		try {
			$result = $this->profiles->page(1, 1);
			self::assertSame(2, $result['total']);
			self::assertCount(1, $result['members']);
			self::assertSame(2, $result['members'][0]['userId']);
			self::assertSame('hauptleiter', $result['members'][0]['teamRole']);
			self::assertSame(1, TestState::$userQueries[0]['number']);
			self::assertSame(['administrator'], TestState::$userQueries[0]['role__not_in']);
			self::assertSame(1, $this->db->profileReads);
			self::assertCount(1, $this->db->rows);
		} finally {
			TestState::$users = [];
		}
	}

	public function testPublicEnumerationUsesBoundedBatchesWithoutDroppingMembers(): void {
		$this->db->rows = [];
		TestState::$access = [];
		TestState::$userQueries = [];
		foreach (range(1, 205) as $id) {
			TestState::$access[$id] = true;
			$this->db->rows[$id] = ['user_id' => $id, 'display_name' => 'Member ' . $id, 'role_title' => '', 'bio' => '', 'status' => 'approved', 'revision' => 1, 'team_role' => 'leiter'];
		}
		self::assertCount(205, $this->profiles->publicMembers());
		self::assertSame([100, 100, 100], array_column(TestState::$userQueries, 'number'));
		self::assertSame(205, $this->db->profileReads);
	}

	public function testFailedInstallationAndMissingStatusIndexNeverAdvanceVersion(): void {
		TestState::$options['js_tools_schema_version'] = 0;
		TestState::$installationDb = $this->db;
		try {
			$this->db->statusIndex = false;
			self::assertFalse((new Schema($this->db))->ensure());
			self::assertSame(0, TestState::$options['js_tools_schema_version']);
			$this->db->statusIndex = true;
			TestState::$installationError = 'test-only DDL failure';
			self::assertFalse((new Schema($this->db))->ensure());
			self::assertSame(0, TestState::$options['js_tools_schema_version']);
			TestState::$installationError = '';
			self::assertTrue((new Schema($this->db))->ensure());
			self::assertSame(4, TestState::$options['js_tools_schema_version']);
		} finally {
			TestState::$options['js_tools_schema_version'] = 4;
			TestState::$installationError = '';
			TestState::$installationDb = null;
		}
	}

	public function testMissingStatusIndexFailsClosed(): void {
		$this->db->statusIndex = false;
		self::assertFalse((new Schema($this->db))->ensure());
		self::assertSame(1, $this->db->releases);
	}

	public function testOnlyAuthorisedAccountsCanGetNewPendingProfiles(): void {
		$this->db->rows = [];
		self::assertNull($this->profiles->get(13, true));
		self::assertSame(0, $this->db->writes);
		$profile = $this->profiles->get(12, true);
		self::assertNotNull($profile);
		self::assertSame('pending', $profile->status);
		self::assertSame(1, $profile->revision);
	}

	public function testPublicListingRechecksCurrentAccessAndOmitsPrivateMetadata(): void {
		self::assertSame([['displayName' => 'Test-only Member', 'bio' => 'Test-only biography', 'pictureStyle' => 'circle', 'cardColor' => '', 'teamRole' => 'leiter', 'pictureUrl' => null]], $this->profiles->publicMembers());
		TestState::$access[12] = false;
		self::assertSame([], $this->profiles->publicMembers());
		self::assertNull($this->profiles->get(12, true));
	}

	public function testConcurrentWriteFailsCompareAndSwapWithoutOverwriting(): void {
		$original = $this->profiles->get(12);
		self::assertNotNull($original);
		$this->db->race = true;
		try {
			$this->profiles->save($original->edit('Changed test-only name', '', 3), 3);
			self::fail('Expected a conflict.');
		} catch (DomainException $error) {
			self::assertStringContainsString('Reload', $error->getMessage());
		}
		self::assertSame('Test-only Member', $this->db->rows[12]['display_name']);
	}

	public function testEditingApprovedProfilePersistsPendingAndNextRevision(): void {
		$profile = $this->profiles->get(12);
		self::assertNotNull($profile);
		$this->profiles->save($profile->edit('Updated test-only member', '', 3), 3);
		self::assertSame('pending', $this->db->rows[12]['status']);
		self::assertSame(4, $this->db->rows[12]['revision']);
		self::assertSame([], $this->profiles->publicMembers());
	}

	public function testUnavailableSchemaFailsClosedAndReleasesLock(): void {
		$this->db->validSchema = false;
		$this->expectException(RuntimeException::class);
		try {
			$this->profiles->publicMembers();
		} finally {
			self::assertSame(1, $this->db->releases);
			self::assertSame(0, $this->db->writes);
		}
	}

	public function testConcurrentSchemaInstallerFailsClosedWithoutTakingOverLock(): void {
		$this->db->lockAvailable = false;
		self::assertFalse((new Schema($this->db))->ensure());
		self::assertSame(0, $this->db->releases);
	}

	public function testDatabaseReadFailureIsNotAnEmptySuccessfulTeam(): void {
		$this->db->failRead = true;
		$this->expectException(RuntimeException::class);
		$this->profiles->all();
	}

	public function testDatabaseWriteFailureIsNotAConflictOrSuccess(): void {
		$profile = $this->profiles->get(12);
		self::assertNotNull($profile);
		$this->db->failWrite = true;
		$this->expectException(RuntimeException::class);
		$this->profiles->save($profile->approve(3), 3);
	}
}
