<?php

declare(strict_types=1);

use JSTools\Assets;
use JSTools\Contact\Failure;
use JSTools\Notifications\Api;
use JSTools\Notifications\Delivery;
use JSTools\Notifications\Endpoint;
use JSTools\Notifications\NotificationDatabase;
use JSTools\Notifications\NotificationRequest;
use JSTools\Notifications\NotificationState;
use JSTools\Notifications\NotificationUser;
use JSTools\Notifications\Schema;
use JSTools\Notifications\Vapid;
use JSTools\RestApi;
use JSTools\Team\Profiles;
use JSTools\Workspace;
use Minishlink\WebPush\VAPID as WebPushVapid;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/WordPressDoubles.php';
require_once __DIR__ . '/ContactTestSupport.php';
require_once __DIR__ . '/NotificationsTestSupport.php';

final class NotificationsBackendTest extends TestCase {
	private NotificationDatabase $db;
	private Delivery $delivery;
	private Api $api;

	protected function setUp(): void {
		TestState::$options = ['js_tools_notification_schema_version' => 1];
		TestState::$users = [12 => new NotificationUser(12, ['js_tools_leiter']), 13 => new NotificationUser(13, ['js_tools_hauptleiter']), 14 => new NotificationUser(14, ['administrator'])];
		TestState::$currentUser = 12;
		TestState::$userMetaCache = null;
		TestState::$afterUserRead = null;
		NotificationState::$mail = [];
		NotificationState::$mailAccepted = true;
		NotificationState::$mailThrows = false;
		NotificationState::$dns = [['ip' => '8.8.8.8']];
		$this->db = new NotificationDatabase();
		$schema = new Schema($this->db);
		$this->delivery = new Delivery($this->db, $schema);
		$base = new wpdb();
		$this->api = new Api($this->db, $schema, new RestApi(new Profiles($base, new JSTools\Schema($base)), new Workspace(new Assets())));
	}

	protected function tearDown(): void {
		TestState::$users = [];
		TestState::$userMetaCache = null;
		TestState::$afterUserRead = null;
		TestState::$restRoutes = [];
	}

	private function request(string $endpoint = 'https://fcm.googleapis.com/fcm/send/synthetic'): NotificationRequest {
		$keys = WebPushVapid::createVapidKeys();
		$request = new NotificationRequest();
		$request->body = ['endpoint' => $endpoint, 'keys' => ['p256dh' => $keys['publicKey'], 'auth' => rtrim(strtr(base64_encode(str_repeat('a', 16)), '+/', '-_'), '=')]];
		return $request;
	}

	private function stage(array $channels = ['email']): void {
		$this->delivery->ensureReady();
		$this->delivery->stage(31, 'notify', [12], $channels, 7);
	}

	private function failsStorage(callable $operation): void {
		try { $operation(); self::fail('Expected fail-closed storage exception.'); }
		catch (Failure $error) { self::assertSame(503, $error->status); }
	}

	public function testGetNeverGeneratesKeysOrCreatesSchemaAndReturnsNoSecrets(): void {
		TestState::$options = [];
		self::assertSame(['publicKey' => null, 'subscriptions' => [], 'enabled' => false], $this->api->get()->data);
		self::assertSame([], TestState::$options);
		self::assertNull($this->db->vapid);
		self::assertSame([], array_filter($this->db->sql, static fn(string $sql): bool => preg_match('/\A(?:INSERT|UPDATE|DELETE|CREATE)/', $sql) === 1));
		self::assertFalse($this->db->suppressed);
	}

	public function testCorruptReadySchemaReportsUnavailableWithoutPretendingTheDeviceIsDisabled(): void {
		$this->db->engine = 'MyISAM';
		self::assertSame(503, $this->api->get()->data['status']);
		self::assertSame([], array_filter($this->db->sql, static fn(string $sql): bool => preg_match('/\A(?:INSERT|UPDATE|DELETE|CREATE)/', $sql) === 1));
	}

	public function testVapidRequiresExplicitOptInIsNonAutoloadedAndDoesNotRotate(): void {
		$first = $this->api->key()->data;
		self::assertSame(['publicKey'], array_keys($first));
		self::assertSame(87, strlen($first['publicKey']));
		self::assertSame($first, $this->api->key()->data);
		self::assertCount(1, array_filter($this->db->sql, static fn(string $sql): bool => str_starts_with($sql, 'INSERT INTO test_only_options')));
		self::assertStringContainsString("'no' WHERE IS_USED_LOCK", implode("\n", $this->db->sql));
		self::assertArrayNotHasKey('privateKey', $this->api->get()->data);
		$this->db->vapid = null;
		$this->db->ownsLock = false;
		self::assertSame(503, $this->api->key()->data['status']);
		self::assertNull($this->db->vapid);
	}

	public function testSchemaChecksEngineUniqueIndexesAndFutureVersionBeforeAdvancing(): void {
		foreach (['engine' => 'MyISAM', 'goodIndex' => false] as $field => $value) {
			$db = new NotificationDatabase(); $db->$field = $value;
			TestState::$options = [];
			self::assertFalse((new Schema($db))->ensure());
			self::assertArrayNotHasKey('js_tools_notification_schema_version', TestState::$options);
			self::assertFalse($db->suppressed);
		}
		TestState::$options = ['js_tools_notification_schema_version' => 2];
		self::assertFalse((new Schema(new NotificationDatabase()))->ensure());
		TestState::$options = [];
		self::assertTrue((new Schema(new NotificationDatabase()))->ensure());
		self::assertSame(1, TestState::$options['js_tools_notification_schema_version']);
	}

	public function testStagingIsConnectionPinnedDurableOnlyAndRequiresPreTransactionReadiness(): void {
		$this->failsStorage(fn() => $this->delivery->stage(31, 'notify', [12], ['email'], 7));
		self::assertSame([], $this->db->sql);
		$this->db->devices = [5 => ['id' => 5, 'user_id' => 12], 6 => ['id' => 6, 'user_id' => 12], 7 => ['id' => 7, 'user_id' => 13]];
		$this->delivery->ensureReady();
		$this->db->sql = [];
		$this->delivery->stage(31, 'notify', [12], ['email', 'pwa'], 7);
		self::assertCount(3, $this->db->jobs);
		self::assertSame([0, 5, 6], array_column($this->db->jobs, 'subscription_id'));
		self::assertSame([], NotificationState::$mail);
		$sql = implode("\n", $this->db->sql);
		self::assertStringNotContainsString('COMMIT', $sql);
		self::assertStringNotContainsString('START TRANSACTION', $sql);
		self::assertStringNotContainsString('CREATE TABLE', $sql);
		self::assertCount(3, array_filter($this->db->sql, static fn(string $sql): bool => str_starts_with($sql, 'INSERT') && str_contains($sql, 'CONNECTION_ID() = 7')));
		$this->db->reconnectOnStage = true;
		$this->failsStorage(fn() => $this->delivery->stage(32, 'next', [12], ['email'], 7));
		self::assertCount(3, $this->db->jobs);
		self::assertFalse($this->db->suppressed);
	}

	public function testEmailUsesCurrentRecipientAndImmutableVersionCanonicalAnswers(): void {
		$this->stage();
		TestState::$users[12]->user_email = 'current@example.invalid';
		$this->delivery->dispatch();
		self::assertSame('accepted', $this->db->jobs[1]['status']);
		self::assertCount(1, NotificationState::$mail);
		self::assertSame('current@example.invalid', NotificationState::$mail[0]['to']);
		self::assertSame("Immutable title\n\nSaved label: Canonical answer\nConsent: Yes", NotificationState::$mail[0]['body']);
		self::assertSame(['Content-Type: text/plain; charset=UTF-8'], NotificationState::$mail[0]['headers']);
		self::assertStringContainsString('v.id = s.version_id AND v.form_id = s.form_id', implode("\n", $this->db->sql));
		$this->delivery->dispatch();
		self::assertCount(1, NotificationState::$mail, 'Provider acceptance is terminal, not proof of device receipt.');
	}

	public function testMembershipRevokedDuringEmailReadIsCheckedAgainBeforeSending(): void {
		$this->stage();
		$this->db->onEmailRead = static function (): void { TestState::$users[12]->roles = ['subscriber']; };
		$this->delivery->dispatch();
		self::assertSame('skipped', $this->db->jobs[1]['status']);
		self::assertSame([], NotificationState::$mail);
	}

	public function testFalseMailResultIsUncertainNeverAutomaticallyReplayed(): void {
		$this->stage(); NotificationState::$mailAccepted = false;
		$this->delivery->dispatch();
		self::assertSame('uncertain', $this->db->jobs[1]['status']);
		for ($tick = 0; $tick < 5; ++$tick) {
			$this->db->jobs[1]['delay'] = 0;
			$this->delivery->dispatch();
		}
		self::assertSame('uncertain', $this->db->jobs[1]['status']);
		self::assertSame(1, $this->db->jobs[1]['attempts']);
		self::assertCount(1, NotificationState::$mail);
	}

	public function testPreNetworkPushDnsFailureHasBoundedBackoffAndAttempts(): void {
		$this->api->subscribe($this->request());
		$this->stage(['pwa']); NotificationState::$dns = [];
		for ($attempt = 1; $attempt <= 5; ++$attempt) {
			$this->db->jobs[1]['delay'] = 0;
			$this->delivery->dispatch();
			self::assertSame($attempt, $this->db->jobs[1]['attempts']);
			self::assertSame($attempt < 5 ? 'queued' : 'failed', $this->db->jobs[1]['status']);
			self::assertGreaterThanOrEqual(60, $this->db->jobs[1]['delay']);
			self::assertLessThanOrEqual(3600, $this->db->jobs[1]['delay']);
		}
		$this->delivery->dispatch();
		self::assertSame(5, $this->db->jobs[1]['attempts']);
		self::assertSame([], NotificationState::$mail);
	}

	public function testThrownMailAndStaleInFlightAreUncertainNeverBlindlyReplayed(): void {
		$this->stage(); NotificationState::$mailThrows = true;
		$this->delivery->dispatch();
		self::assertSame('uncertain', $this->db->jobs[1]['status']);
		$this->db->jobs[1]['status'] = 'sending'; $this->db->jobs[1]['stale'] = true;
		$this->delivery->dispatch(); $this->delivery->dispatch();
		self::assertSame('uncertain', $this->db->jobs[1]['status']);
		self::assertCount(1, NotificationState::$mail);
	}

	public function testFailedAcknowledgementLeavesClaimToUncertainRecoveryAndCompetingClaimDoesNotSend(): void {
		$this->stage();
		$this->db->failOn = 'available_at = DATE_ADD';
		$this->delivery->dispatch();
		self::assertSame('sending', $this->db->jobs[1]['status']);
		$this->db->failOn = null; $this->db->jobs[1]['stale'] = true;
		$this->delivery->dispatch();
		self::assertSame('uncertain', $this->db->jobs[1]['status']); self::assertCount(1, NotificationState::$mail);
		$this->db->jobs[1]['status'] = 'queued'; $this->db->stealClaim = true;
		$this->delivery->dispatch(); self::assertCount(1, NotificationState::$mail);
		self::assertFalse($this->db->suppressed);
	}

	public function testWorkerTickIsBounded(): void {
		$this->stage();
		for ($id = 2; $id <= 15; ++$id) { $this->db->jobs[$id] = $this->db->jobs[1]; $this->db->jobs[$id]['id'] = $id; }
		$this->delivery->dispatch();
		self::assertCount(10, NotificationState::$mail);
		self::assertCount(5, array_filter($this->db->jobs, static fn(array $job): bool => $job['status'] === 'queued'));
	}

	public function testOwnerOnlySubscriptionsAreIdempotentBoundedAndNeverExposeEndpointOrKeys(): void {
		$request = $this->request(); $saved = $this->api->subscribe($request)->data;
		self::assertSame(['id', 'endpointHash', 'createdAt'], array_keys($saved));
		self::assertSame(hash('sha256', $request->body['endpoint']), $saved['endpointHash']);
		self::assertSame($saved, $this->api->subscribe($request)->data);
		self::assertSame([$saved], $this->api->get()->data['subscriptions']);
		TestState::$currentUser = 13;
		self::assertSame(409, $this->api->subscribe($request)->data['status']);
		$request->params['id'] = $saved['id'];
		self::assertSame(404, $this->api->delete($request)->data['status']);
		self::assertCount(1, $this->db->devices);
		TestState::$currentUser = 12;
		for ($n = 2; $n <= 10; ++$n) { self::assertArrayHasKey('id', $this->api->subscribe($this->request('https://fcm.googleapis.com/fcm/send/synthetic' . $n))->data); }
		self::assertSame(409, $this->api->subscribe($this->request('https://fcm.googleapis.com/fcm/send/eleventh'))->data['status']);
		self::assertCount(10, $this->db->devices);
		self::assertSame(['deleted' => true], $this->api->delete($request)->data);
		self::assertCount(9, $this->db->devices);
	}

	public function testFreshMembershipRejectsAdminAndRevokedUsersAndRestPermissionUsesNativeAuthentication(): void {
		TestState::$currentUser = 14;
		self::assertSame(403, $this->api->key()->data['status']);
		self::assertNull($this->db->vapid);
		TestState::$currentUser = 12; TestState::$users[12]->roles = ['subscriber'];
		self::assertSame(403, $this->api->get()->data['status']);
		$this->api->register();
		$route = TestState::$restRoutes['js-tools/v1/notifications/push'][0];
		self::assertSame(401, $route['permission_callback'](new NotificationRequest())->data['status']);
	}

	public function testPrivateDnsAndInvalidKeysAreRejectedBeforeAnyPersistedOptIn(): void {
		$request = $this->request(); NotificationState::$dns = [['ip' => '127.0.0.1']];
		self::assertSame(400, $this->api->subscribe($request)->data['status']);
		NotificationState::$dns = [['ip' => '8.8.8.8']]; $request->body['keys']['auth'] = 'bad';
		self::assertSame(400, $this->api->subscribe($request)->data['status']);
		self::assertSame([], $this->db->devices); self::assertNull($this->db->vapid);
		NotificationState::$dns = [];
		self::assertSame(503, $this->api->subscribe($this->request())->data['status']);
	}

	public function testUnsafeStoredPushAndDeletedDevicesNeverSend(): void {
		$saved = $this->api->subscribe($this->request())->data;
		$this->stage(['pwa']);
		$this->db->devices[$saved['id']]['endpoint'] = 'https://127.0.0.1/unsafe';
		$this->delivery->dispatch();
		self::assertSame('failed', $this->db->jobs[1]['status']);
		$this->db->jobs[1]['status'] = 'queued'; $this->db->jobs[1]['delay'] = 0; $this->db->devices = [];
		$this->delivery->dispatch(); self::assertSame('skipped', $this->db->jobs[1]['status']);
		self::assertSame([], NotificationState::$mail);
	}
}
