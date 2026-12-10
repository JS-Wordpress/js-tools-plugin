<?php

declare(strict_types=1);

use JSTools\Assets;
use JSTools\Contact\Api;
use JSTools\Contact\ContactDatabase;
use JSTools\Contact\ContactRequest;
use JSTools\Contact\Failure;
use JSTools\Contact\Inbox;
use JSTools\Contact\Schema;
use JSTools\Contact\Settings;
use JSTools\Contact\Submission;
use JSTools\RestApi;
use JSTools\Team\Profiles;
use JSTools\Workspace;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/WordPressDoubles.php';
require_once __DIR__ . '/ContactTestSupport.php';

/** Domain/SQL-boundary regressions, not a substitute for WordPress/InnoDB integration. */
final class ContactBackendTest extends TestCase {
	private ContactDatabase $db;
	private Settings $settings;
	private Inbox $inbox;
	private Api $api;

	protected function setUp(): void {
		TestState::$options = ['js_tools_schema_version' => 4, 'js_tools_contact_schema_version' => 1];
		TestState::$users = [12 => new WP_User(12, ['js_tools_leiter']), 13 => new WP_User(13, ['js_tools_hauptleiter']), 14 => new WP_User(14, ['administrator'])];
		TestState::$currentUser = 12;
		TestState::$userMetaCache = null;
		TestState::$afterUserRead = null;
		$this->db = new ContactDatabase();
		$this->db->configuration = ['revision' => 1, 'enabled' => true, 'recipientIds' => [12, 13]];
		$this->settings = new Settings($this->db);
		$this->inbox = new Inbox($this->db, new Schema($this->db));
		$base = new wpdb();
		$this->api = new Api($this->inbox, $this->settings, new RestApi(new Profiles($base, new JSTools\Schema($base)), new Workspace(new Assets())));
	}

	protected function tearDown(): void {
		TestState::$users = [];
		TestState::$access = [12 => true, 13 => false];
		TestState::$userQueries = [];
		TestState::$userMetaCache = null;
		TestState::$afterUserRead = null;
		TestState::$restRoutes = [];
		unset($_SERVER['REMOTE_ADDR']);
	}

	private function submission(int $number = 1, string $message = 'Synthetic message'): Submission {
		return Submission::from(['name' => 'Synthetic sender', 'email' => 'sender@example.invalid', 'message' => $message, 'submissionId' => sprintf('12345678-1234-4123-8123-%012d', $number), 'website' => '']);
	}

	private function fails(int $status, callable $operation): void {
		try {
			$operation();
			self::fail('Expected contact failure ' . $status);
		} catch (Failure $error) {
			self::assertSame($status, $error->status);
		}
	}

	public function testAtomicAssignmentsAndIdempotentRetriesPrecedeDisabledAndThrottleChecks(): void {
		self::assertSame(['received' => true], $this->inbox->submit($this->submission(), $this->settings, '192.0.2.1'));
		self::assertCount(1, $this->db->messages);
		self::assertCount(2, $this->db->assignments);
		$limits = $this->db->limits;
		$this->db->configuration['enabled'] = false;
		self::assertSame(['received' => true], $this->inbox->submit($this->submission(), $this->settings, ''));
		self::assertSame($limits, $this->db->limits);
		self::assertFalse($this->db->suppressed);
		$this->fails(409, fn() => $this->inbox->submit($this->submission(1, 'Changed payload'), $this->settings, '192.0.2.1'));
	}

	public function testAssignmentFailureRollsBackMessageAndEveryPriorAssignment(): void {
		$this->db->failOn = "SELECT 1,13,'unread',1";
		$this->fails(503, fn() => $this->inbox->submit($this->submission(), $this->settings, '192.0.2.1'));
		self::assertSame([], $this->db->messages);
		self::assertSame([], $this->db->assignments);
		self::assertContains('ROLLBACK', $this->db->sql);
		self::assertFalse($this->db->suppressed);
	}

	public function testReconnectionCannotAcknowledgeOrLeavePartialAssignments(): void {
		$this->db->reconnectAtAssignment = 2;
		$this->fails(503, fn() => $this->inbox->submit($this->submission(), $this->settings, '192.0.2.1'));
		self::assertSame([], $this->db->messages);
		self::assertSame([], $this->db->assignments);
		self::assertFalse($this->db->suppressed);
	}

	public function testUniqueWinnerIsReadOnlyAfterRollbackAndMismatchedPayloadConflicts(): void {
		$submission = $this->submission();
		$this->db->failOn = 'INSERT INTO test_only_js_tools_contact_messages';
		$this->db->afterRollback = function () use ($submission): void {
			$this->db->messages[88] = ['submission_key' => $submission->key, 'payload_hash' => $submission->hash];
		};
		self::assertSame(['received' => true], $this->inbox->submit($submission, $this->settings, '192.0.2.1'));
		self::assertCount(1, $this->db->messages);
		$this->fails(409, fn() => $this->inbox->submit($this->submission(1, 'Other'), $this->settings, '192.0.2.1'));
	}

	public function testRateLimitReservationsAreAtomicBoundedAndContainNoRawAddress(): void {
		for ($number = 1; $number <= 5; ++$number) {
			$this->inbox->submit($this->submission($number), $this->settings, '192.0.2.1');
		}
		$before = $this->db->limits;
		$this->fails(429, fn() => $this->inbox->submit($this->submission(6), $this->settings, '192.0.2.1'));
		self::assertSame($before, $this->db->limits, 'Rejected IP reservation must roll back global increment too.');
		self::assertCount(5, $this->db->messages);
		self::assertStringNotContainsString('192.0.2.1', implode("\n", $this->db->sql));
		self::assertStringContainsString('FOR UPDATE', implode("\n", $this->db->sql));
		self::assertStringContainsString('LIMIT 100', implode("\n", $this->db->sql));
		foreach ($this->db->limits as &$limit) { $limit['window_start'] = time() - 601; }
		unset($limit);
		$this->inbox->submit($this->submission(6), $this->settings, '192.0.2.1');
		foreach ($this->db->limits as $limit) { self::assertSame(1, $limit['hits']); }
	}

	public function testGlobalLimitAndMissingAddressFailClosed(): void {
		$this->fails(503, fn() => $this->inbox->submit($this->submission(), $this->settings, ''));
		$this->db->limits[hash_hmac('sha256', 'global', 'synthetic-contact-test-salt')] = ['hits' => 100, 'window_start' => time()];
		$this->fails(429, fn() => $this->inbox->submit($this->submission(), $this->settings, '192.0.2.99'));
		self::assertSame([], $this->db->messages);
	}

	public function testStrictOwnershipFreshMembershipReadOnlyGetAndRecipientScopedCas(): void {
		$this->inbox->submit($this->submission(), $this->settings, '192.0.2.1');
		self::assertSame('unread', $this->inbox->detail(12, 1)['status']);
		self::assertSame(1, $this->inbox->detail(12, 1)['revision']);
		self::assertSame('read', $this->inbox->state(12, 1, 1, 'read')['status']);
		self::assertSame('unread', $this->inbox->detail(13, 1)['status']);
		self::assertSame('resolved', $this->inbox->state(13, 1, 1, 'resolved')['status']);
		$this->fails(409, fn() => $this->inbox->state(12, 1, 1, 'resolved'));
		$this->fails(404, fn() => $this->inbox->detail(14, 1));
		TestState::$users[15] = new WP_User(15, ['js_tools_hauptleiter']);
		$this->fails(404, fn() => $this->inbox->detail(15, 1));
		self::assertSame(0, $this->inbox->page(15, 'all', 1, 20)['total']);
		self::assertSame(1, $this->inbox->page(12, 'read', 1, 20)['total']);
		TestState::$userMetaCache = [12 => ['js_tools_leiter']];
		TestState::$users[12]->roles = ['subscriber'];
		$this->fails(404, fn() => $this->inbox->detail(12, 1));
		$this->fails(404, fn() => $this->inbox->state(12, 1, 2, 'resolved'));
	}

	public function testFreshSettingsRevisionInsideLockAndRevokedSelectionsRemainVisible(): void {
		self::assertSame(1, $this->settings->get()['revision']);
		$this->db->onLock = function (): void { $this->db->configuration['revision'] = 2; };
		$this->fails(409, fn() => $this->settings->save(['revision' => 1, 'enabled' => true, 'recipientIds' => [12]]));
		self::assertSame([12, 13], $this->db->configuration['recipientIds']);
		TestState::$users[12]->roles = ['subscriber'];
		unset(TestState::$users[13]);
		TestState::$access = [];
		self::assertSame([], $this->settings->activeRecipientIds());
		$data = $this->settings->get();
		self::assertSame([12, 13], $data['recipientIds']);
		self::assertFalse($data['recipients'][0]['active']);
		self::assertSame('Deleted user', $data['recipients'][1]['displayName']);
		self::assertSame(3, $this->settings->save(['revision' => 2, 'enabled' => false, 'recipientIds' => []])['revision']);
	}

	public function testSchemaNeverAdvancesBeforeEngineColumnsAndIndexesAreVerified(): void {
		foreach (['engine' => 'MyISAM', 'validSchema' => false, 'validContactIndex' => false] as $field => $value) {
			$db = new ContactDatabase();
			$db->$field = $value;
			TestState::$options['js_tools_contact_schema_version'] = 0;
			self::assertFalse((new Schema($db))->ensure());
			self::assertSame(0, TestState::$options['js_tools_contact_schema_version']);
			self::assertSame(4, TestState::$options['js_tools_schema_version']);
		}
		self::assertTrue((new Schema(new ContactDatabase()))->ensure());
		self::assertSame(1, TestState::$options['js_tools_contact_schema_version']);
	}

	public function testApiBoundsRawBodyAndUsesInjectedNativePermissions(): void {
		$request = new ContactRequest();
		$request->raw = str_repeat(' ', 32769);
		self::assertSame(413, $this->api->submit($request)->data['status']);
		$request->raw = '[]';
		self::assertSame(400, $this->api->submit($request)->data['status']);
		self::assertSame([], $this->db->messages);
		$this->api->register();
		$route = TestState::$restRoutes['js-tools/v1/inbox'];
		self::assertSame(401, $route['permission_callback'](new ContactRequest())->data['status']);
		self::assertArrayNotHasKey('js-tools/v1/public/contact', TestState::$restRoutes);
		self::assertArrayNotHasKey('js-tools/v1/contact/settings', TestState::$restRoutes);
	}

	public function testSettingsRejectInvalidRecipientsAndStorageFailureWithoutClaimingSuccess(): void {
		foreach ([[12, 12], [14], [0], ['12'], []] as $ids) {
			try {
				$this->settings->save(['revision' => 1, 'enabled' => true, 'recipientIds' => $ids]);
				self::fail('Invalid contact recipients accepted.');
			} catch (InvalidArgumentException) {
				self::assertSame(1, $this->db->configuration['revision']);
			}
		}
		$this->db->failOn = 'INSERT INTO test_only_options';
		$this->fails(503, fn() => $this->settings->save(['revision' => 1, 'enabled' => true, 'recipientIds' => [12]]));
		self::assertSame(1, $this->db->configuration['revision']);
		$this->db->failOn = null;
		self::assertSame([12], $this->settings->save(['revision' => 1, 'enabled' => true, 'recipientIds' => [12]])['recipientIds']);
	}

	public function testRateWriteFailureRollsBackBothReservationsAndDoesNotInsertMessage(): void {
		$this->db->failOn = 'SET hits = hits + 1';
		$this->fails(503, fn() => $this->inbox->submit($this->submission(), $this->settings, '192.0.2.1'));
		self::assertSame([], $this->db->limits);
		self::assertSame([], $this->db->messages);
		self::assertFalse($this->db->suppressed);
	}

	public function testDisabledOrRevokedRecipientConfigurationNeverAcceptsNewMessages(): void {
		$this->db->configuration['enabled'] = false;
		$this->fails(503, fn() => $this->inbox->submit($this->submission(), $this->settings, '192.0.2.1'));
		$this->db->configuration['enabled'] = true;
		TestState::$users[12]->roles = ['subscriber'];
		TestState::$users[13]->roles = ['administrator', 'js_tools_hauptleiter'];
		$this->fails(503, fn() => $this->inbox->submit($this->submission(), $this->settings, '192.0.2.1'));
		self::assertSame([], $this->db->messages);
		self::assertSame([], $this->db->limits);
	}

	public function testValidApiSubmissionIsMinimalAndBadStateTypesAreRejected(): void {
		$request = new ContactRequest();
		$request->body = ['name' => 'Synthetic sender', 'email' => 'sender@example.invalid', 'message' => 'Hello', 'submissionId' => '12345678-1234-4123-8123-123456789abc', 'website' => ''];
		$_SERVER['REMOTE_ADDR'] = '192.0.2.1';
		self::assertSame(['received' => true], $this->api->submit($request)->data);
		$request->params['id'] = '1';
		$request->body = ['revision' => '1', 'status' => 'read'];
		self::assertSame(400, $this->api->state($request)->data['status']);
		$request->body = ['revision' => 1, 'status' => 'read'];
		self::assertSame('read', $this->api->state($request)->data['status']);
		$request->params['perPage'] = 101;
		self::assertSame(400, $this->api->messages($request)->data['status']);
	}

	public function testRecipientSearchIsNameOnlyAndDoesNotPreEscapeNativeSearch(): void {
		$this->settings->recipients(1, 20, 'A_B%');
		$args = TestState::$userQueries[array_key_last(TestState::$userQueries)];
		self::assertSame(['display_name'], $args['search_columns']);
		self::assertSame('*A_B%*', $args['search'], 'WP_User_Query itself escapes LIKE metacharacters.');
		self::assertSame(['administrator'], $args['role__not_in']);
	}
}
