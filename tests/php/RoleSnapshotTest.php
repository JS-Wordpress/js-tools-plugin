<?php

declare(strict_types=1);

use JSTools\Assets;
use JSTools\RestApi;
use JSTools\Schema;
use JSTools\Team\Profiles;
use JSTools\Team\Provisioning;
use JSTools\Workspace;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/WordPressDoubles.php';

/** Synthetic lifecycle/CAS regressions; no WordPress runtime or SQL server. */
final class RoleSnapshotTest extends TestCase {
	private wpdb $db;
	private Profiles $profiles;
	private Provisioning $provisioning;

	protected function setUp(): void {
		TestState::$options = ['js_tools_schema_version' => Schema::VERSION];
		TestState::$users = [12 => new WP_User(12, ['js_tools_hauptleiter']), 13 => new WP_User(13, ['js_tools_leiter'])];
		TestState::$currentUser = 12;
		TestState::$scheduled = [];
		$this->db = new wpdb();
		$this->db->rows[13] = ['user_id' => 13, 'display_name' => 'Reviewed Name', 'role_title' => 'Music', 'bio' => 'Retained biography', 'status' => 'approved', 'revision' => 7, 'picture_id' => 0, 'team_role' => 'leiter'];
		$this->profiles = new Profiles($this->db, new Schema($this->db));
		$this->provisioning = new Provisioning($this->profiles);
	}

	protected function tearDown(): void {
		TestState::$users = [];
		TestState::$userMetaCache = null;
		TestState::$afterUserRead = null;
		TestState::$installationDb = null;
		TestState::$installationError = '';
	}

	public function testApprovedRoleChangeInvalidatesExactlyOnceAndPreservesFields(): void {
		TestState::$users[13]->roles = ['js_tools_minileiter'];
		$this->provisioning->userChanged(13);
		self::assertSame('pending', $this->db->rows[13]['status']);
		self::assertSame(8, $this->db->rows[13]['revision']);
		self::assertSame('minileiter', $this->db->rows[13]['team_role']);
		self::assertSame('Reviewed Name', $this->db->rows[13]['display_name']);
		self::assertSame('Retained biography', $this->db->rows[13]['bio']);
		$this->provisioning->userMetaChanged(1, 13, 'unrelated');
		$this->provisioning->reconcile();
		self::assertSame(8, $this->db->rows[13]['revision']);
		self::assertSame([], $this->profiles->publicMembers());
		$profile = $this->profiles->get(13);
		$this->profiles->save($profile->approve(8), 8);
		self::assertSame('minileiter', $this->profiles->publicMembers()[0]['teamRole']);
	}

	public function testOldReviewFails409EvenWithoutLifecycleSync(): void {
		$api = new RestApi($this->profiles, new Workspace(new Assets()));
		$request = new WP_REST_Request();
		$request->params['userId'] = 13;
		$review = $api->member($request)->data;
		TestState::$users[13]->roles = ['js_tools_gruppenleiter'];
		$request->body = ['revision' => $review['revision']];
		$request->method = 'POST';
		$result = $api->approval($request);
		self::assertInstanceOf(WP_Error::class, $result);
		self::assertSame(409, $result->data['status']);
		self::assertSame('gruppenleiter', $api->member($request)->data['teamRole']);
		self::assertSame(8, $api->team(new WP_REST_Request())->data['members'][1]['revision']);
	}

	public function testNoOpMetadataAndLowerPriorityRoleDoNotInvalidate(): void {
		TestState::$users[13]->roles = ['js_tools_minileiter', 'js_tools_leiter'];
		$this->provisioning->userMetaChanged(1, 13, 'unrelated');
		$this->provisioning->reconcile();
		self::assertSame(7, $this->db->rows[13]['revision']);
		self::assertSame('approved', $this->db->rows[13]['status']);
		self::assertCount(1, $this->profiles->publicMembers());
	}

	public function testRevocationAdministratorExclusionAndRejoinRequireReview(): void {
		foreach ([['subscriber'], ['js_tools_leiter', 'administrator']] as $roles) {
			TestState::$users[13]->roles = $roles;
			$this->provisioning->userChanged(13);
			self::assertNull($this->profiles->get(13, true));
			self::assertSame('pending', $this->db->rows[13]['status']);
			self::assertSame([], $this->profiles->publicMembers());
			$revision = $this->db->rows[13]['revision'];
			$this->provisioning->userChanged(13);
			self::assertSame($revision, $this->db->rows[13]['revision']);
			TestState::$users[13]->roles = ['js_tools_leiter'];
			$this->provisioning->userChanged(13);
			self::assertSame($revision + 1, $this->db->rows[13]['revision']);
			self::assertSame('pending', $this->db->rows[13]['status']);
		}
	}

	public function testNativeLifecycleSurvivesStorageFailureAndPublicReadFailsClosed(): void {
		TestState::$users[13]->roles = ['js_tools_minileiter'];
		$this->db->failWrite = true;
		$this->provisioning->userChanged(13);
		self::assertArrayHasKey('js_tools_reconcile_profiles', TestState::$scheduled);
		self::assertSame('approved', $this->db->rows[13]['status']);
		$this->expectException(RuntimeException::class);
		$this->profiles->publicMembers();
	}

	public function testSaveOfCapturedSnapshotCannotApproveChangedLiveRole(): void {
		$profile = $this->profiles->get(13);
		TestState::$users[13]->roles = ['js_tools_minileiter'];
		self::assertSame('leiter', $this->profiles->privateData($profile)['teamRole']);
		$this->expectException(DomainException::class);
		$this->profiles->save($profile->approve(7), 7);
	}

	public function testV2MigrationBackfillsUnknownRoleOnceWithoutLosingProfile(): void {
		TestState::$options['js_tools_schema_version'] = 2;
		TestState::$installationDb = $this->db;
		$this->db->teamRoleColumn = false;
		unset($this->db->rows[13]['team_role']);
		$this->db->rows[13]['picture_id'] = 82;
		$profile = $this->profiles->get(13);
		self::assertSame(3, Schema::VERSION);
		self::assertSame(3, TestState::$options['js_tools_schema_version']);
		self::assertSame('pending', $profile->status);
		self::assertSame(8, $profile->revision);
		self::assertSame(82, $profile->pictureId);
		self::assertSame('Reviewed Name', $profile->displayName);
		self::assertSame('Music', $profile->roleTitle);
		self::assertSame('Retained biography', $profile->bio);
		self::assertSame('leiter', $this->profiles->privateData($profile)['teamRole']);
		self::assertSame(8, $this->profiles->get(13)->revision);
	}

	public function testMissingV3RoleColumnFailsVerification(): void {
		$this->db->teamRoleColumn = false;
		self::assertFalse((new Schema($this->db))->ensure());
	}

	public function testNativeLifecycleConflictIsRetriedWithoutBreakingRoleChange(): void {
		TestState::$users[13]->roles = ['js_tools_minileiter'];
		$this->db->roleSyncConflict = true;
		$this->provisioning->userChanged(13);
		self::assertArrayHasKey('js_tools_reconcile_profiles', TestState::$scheduled);
		self::assertSame(7, $this->db->rows[13]['revision']);
		$this->db->roleSyncConflict = false;
		$this->provisioning->reconcile();
		self::assertSame(8, $this->db->rows[13]['revision']);
		$this->provisioning->reconcile();
		self::assertSame(8, $this->db->rows[13]['revision']);
	}

	public function testRoleHookBeforeInitialRowReadCannotBeOverwrittenByStaleReader(): void {
		$this->db->rows[13]['picture_id'] = 82;
		$this->db->beforeProfileRead = function (): void {
			TestState::$users[13]->roles = ['js_tools_minileiter'];
			$this->provisioning->userChanged(13);
			self::assertSame(8, $this->db->rows[13]['revision']);
		};
		$profile = $this->profiles->get(13);
		self::assertSame('minileiter', $profile->teamRole);
		self::assertSame(8, $profile->revision);
		self::assertSame('pending', $profile->status);
		self::assertSame('Reviewed Name', $profile->displayName);
		self::assertSame('Music', $profile->roleTitle);
		self::assertSame('Retained biography', $profile->bio);
		self::assertSame(82, $profile->pictureId);
		self::assertSame(8, $this->profiles->get(13)->revision);
	}

	public function testRoleHookAfterAuthoritySampleConflictsAgainstCapturedRowRevision(): void {
		// Force reconciliation even for the older role sample (an unknown v2 review).
		$this->db->rows[13]['team_role'] = null;
		TestState::$afterUserRead = function (int $id): void {
			self::assertSame(13, $id);
			TestState::$afterUserRead = null;
			TestState::$users[13]->roles = ['js_tools_minileiter'];
			$this->provisioning->userChanged(13);
		};
		try {
			$this->profiles->get(13);
			self::fail('An authority sample older than the winning row must conflict.');
		} catch (DomainException) {
			self::assertSame('minileiter', $this->db->rows[13]['team_role']);
			self::assertSame(8, $this->db->rows[13]['revision']);
			self::assertSame(8, $this->profiles->get(13)->revision);
		}
	}

	public function testApprovalRefreshesTargetRoleMetadataPrimedByMutationPermission(): void {
		TestState::$userMetaCache = [];
		TestState::$afterUserRead = function (int $id): void {
			if ($id !== 13) { return; }
			TestState::$afterUserRead = null;
			// Another request changes the role and reconciles; this request retains its old cache.
			$readerCache = TestState::$userMetaCache;
			TestState::$users[13]->roles = ['js_tools_minileiter'];
			TestState::$userMetaCache = [];
			$this->provisioning->userChanged(13);
			TestState::$userMetaCache = $readerCache;
		};
		$request = new WP_REST_Request();
		$request->params['userId'] = 13;
		$request->method = 'POST';
		$request->body = ['revision' => 7];
		$result = (new RestApi($this->profiles, new Workspace(new Assets())))->approval($request);
		self::assertInstanceOf(WP_Error::class, $result);
		self::assertSame(409, $result->data['status']);
		self::assertSame('minileiter', $this->db->rows[13]['team_role']);
		self::assertSame('pending', $this->db->rows[13]['status']);
		self::assertSame(8, $this->db->rows[13]['revision']);
		self::assertSame(8, $this->profiles->get(13)->revision);
	}

	public function testCompetingCreatorCannotPairWinningRevisionWithPreInsertRoleSample(): void {
		unset($this->db->rows[13]);
		$this->db->beforeProfileInsert = function (): void {
			TestState::$users[13]->roles = ['js_tools_minileiter'];
			$created = $this->profiles->get(13, true);
			$reviewed = $created->edit('Winning Name', 'Music', 'Winning biography', 1)->withPicture(82, 2)->approve(3);
			$this->profiles->save($reviewed, 1);
		};
		$profile = $this->profiles->get(13, true);
		self::assertSame('minileiter', $profile->teamRole);
		self::assertSame('approved', $profile->status);
		self::assertSame(4, $profile->revision);
		self::assertSame('Winning Name', $profile->displayName);
		self::assertSame('Music', $profile->roleTitle);
		self::assertSame('Winning biography', $profile->bio);
		self::assertSame(82, $profile->pictureId);
		self::assertSame(4, $this->profiles->get(13)->revision);
	}

	public function testCreationUsesActualRoleButNeverCreatesNonmembersOrAdministrators(): void {
		$this->db->rows = [];
		TestState::$users[14] = new WP_User(14, ['administrator', 'js_tools_hauptleiter']);
		TestState::$users[15] = new WP_User(15, ['subscriber']);
		self::assertNull($this->profiles->get(14, true));
		self::assertNull($this->profiles->get(15, true));
		$profile = $this->profiles->get(13, true);
		self::assertSame('leiter', $profile->teamRole);
		self::assertSame('pending', $profile->status);
		self::assertSame(1, $profile->revision);
		self::assertSame([13], array_keys($this->db->rows));
		$changed = $profile->edit('Updated', 'Music', 'Bio', 1)->withPicture(82, 2)->approve(3);
		self::assertSame('leiter', $changed->teamRole);
		self::assertSame(82, $changed->pictureId);
	}
}
