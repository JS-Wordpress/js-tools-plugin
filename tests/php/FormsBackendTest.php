<?php

declare(strict_types=1);

use JSTools\Contact\Failure;
use JSTools\Contact\Inbox;
use JSTools\Contact\Schema as ContactSchema;
use JSTools\Contact\Settings;
use JSTools\Forms\Api;
use JSTools\Forms\Forms;
use JSTools\Forms\FormsDatabase;
use JSTools\Forms\Notification;
use JSTools\Forms\Schema;
use JSTools\Notifications\Delivery;
use JSTools\Notifications\Schema as NotificationSchema;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/WordPressDoubles.php';
require_once __DIR__ . '/ContactTestSupport.php';
require_once __DIR__ . '/FormsTestSupport.php';

/** Exercises production Forms + Notification + Delivery::stage with bounded SQL-boundary doubles. */
final class FormsBackendTest extends TestCase {
	private FormsDatabase $db;
	private Forms $forms;
	private Delivery $delivery;
	private ContactSchema $contactSchema;

	protected function setUp(): void {
		TestState::$options = ['js_tools_schema_version' => 4, 'js_tools_forms_schema_version' => 1];
		TestState::$users = [12 => new WP_User(12, ['js_tools_leiter']), 13 => new WP_User(13, ['js_tools_hauptleiter']), 14 => new WP_User(14, ['administrator'])];
		TestState::$userMetaCache = null;
		TestState::$afterUserRead = null;
		$this->db = new FormsDatabase();
		$this->contactSchema = new ContactSchema($this->db);
		$notifications = new NotificationSchema($this->db);
		// Shared schema migrations have their own owner/tests; isolate only that prerequisite here.
		(new ReflectionProperty(ContactSchema::class, 'ready'))->setValue($this->contactSchema, true);
		(new ReflectionProperty(NotificationSchema::class, 'ready'))->setValue($notifications, true);
		$this->delivery = new Delivery($this->db, $notifications);
		$this->forms = new Forms($this->db, new Schema($this->db), $this->contactSchema, new Inbox($this->db, $this->contactSchema), $this->delivery);
	}

	protected function tearDown(): void {
		TestState::$users = [];
		TestState::$userMetaCache = null;
		TestState::$afterUserRead = null;
		TestState::$restRoutes = [];
		unset($_SERVER['REMOTE_ADDR']);
	}

	private function definition(array $channels = ['email', 'pwa']): array {
		return ['title' => 'Synthetic form', 'enabled' => true, 'fields' => [['id' => 'message', 'type' => 'textarea', 'label' => 'Your message', 'required' => true]], 'outputs' => [['id' => 'notify', 'type' => 'notification', 'channels' => $channels, 'recipientIds' => [12, 13]]]];
	}

	private function body(int $version, int $key = 1): array {
		return ['versionId' => $version, 'submissionId' => sprintf('12345678-1234-4123-8123-%012d', $key), 'website' => '', 'answers' => ['message' => 'Synthetic answer']];
	}

	private function fails(int $status, callable $operation): void {
		try { $operation(); self::fail('Expected failure ' . $status); }
		catch (Failure $error) { self::assertSame($status, $error->status); }
	}

	public function testMultipleFormsImmutableVersionsCasAndBoundedPage(): void {
		$first = $this->forms->create($this->definition());
		$second = $this->forms->create(array_replace($this->definition(['email']), ['title' => 'Another form']));
		self::assertNotSame($first['id'], $second['id']);
		$old = $this->db->data['form_versions'][$first['versionId']];
		$saved = $this->forms->save($first['id'], array_replace($this->definition(), ['revision' => 1, 'title' => 'Changed form', 'enabled' => false]));
		self::assertSame(2, $saved['revision']);
		self::assertFalse($saved['enabled']);
		self::assertNotSame($first['versionId'], $saved['versionId']);
		self::assertSame($old, $this->db->data['form_versions'][$first['versionId']]);
		self::assertFalse(json_decode($this->db->data['form_versions'][$saved['versionId']]['definition_json'], true)['enabled']);
		$this->fails(409, fn() => $this->forms->save($first['id'], $this->definition() + ['revision' => 1]));
		self::assertCount(3, $this->db->data['form_versions']);
		self::assertSame(['forms' => [$second], 'total' => 2, 'page' => 1, 'perPage' => 1], $this->forms->page(1, 1));
		self::assertSame($saved, $this->forms->get($first['id']));
	}

	public function testAtomicSubmissionInboxOutboxAndReceiptRetriesAfterDisable(): void {
		$form = $this->forms->create($this->definition());
		$body = $this->body($form['versionId']);
		self::assertSame(['received' => true], $this->forms->submit($form['id'], $body, '192.0.2.1'));
		self::assertCount(1, $this->db->data['form_submissions']);
		self::assertCount(1, $this->db->data['contact_messages']);
		self::assertCount(2, $this->db->data['contact_recipients']);
		self::assertCount(2, $this->db->data['notification_deliveries']);
		self::assertSame('', $this->db->data['contact_messages'][1]['sender_email']);
		self::assertSame('Synthetic form', $this->db->data['contact_messages'][1]['sender_name']);
		self::assertSame('Your message: Synthetic answer', $this->db->data['contact_messages'][1]['message']);
		self::assertNotSame($body['submissionId'], $this->db->data['contact_messages'][1]['submission_key']);
		$this->forms->save($form['id'], array_replace($this->definition(), ['revision' => 1, 'enabled' => false]));
		$limits = $this->db->data['contact_limits'];
		self::assertSame(['received' => true], $this->forms->submit($form['id'], $body, ''));
		self::assertSame($limits, $this->db->data['contact_limits']);
		self::assertCount(1, $this->db->data['form_submissions']);
		self::assertFalse($this->db->suppressed);
		$this->fails(409, fn() => $this->forms->submit($form['id'], array_replace($body, ['answers' => ['message' => 'Changed']]), '192.0.2.1'));
	}

	public function testEmailOnlyHasNoInboxAccessAndSeparateOutputsGetSeparateMessages(): void {
		$form = $this->forms->create($this->definition(['email']));
		$this->forms->submit($form['id'], $this->body($form['versionId']), '192.0.2.1');
		self::assertSame([], $this->db->data['contact_recipients'] ?? []);
		self::assertSame([], $this->db->data['contact_messages'] ?? []);
		$definition = $this->definition(['pwa']);
		$definition['outputs'][] = array_replace($definition['outputs'][0], ['id' => 'second']);
		$form = $this->forms->create($definition);
		$this->forms->submit($form['id'], $this->body($form['versionId'], 2), '192.0.2.1');
		self::assertCount(2, $this->db->data['contact_messages']);
		self::assertCount(4, $this->db->data['contact_recipients']);
		self::assertNotSame($this->db->data['contact_messages'][1]['submission_key'], $this->db->data['contact_messages'][2]['submission_key']);
	}

	public function testSubscribedPwaDevicesStageDurableJobsAlongsideEmailAndInbox(): void {
		$this->db->data['notification_subscriptions'][77] = ['id' => 77, 'user_id' => 12];
		$form = $this->forms->create($this->definition());
		$this->forms->submit($form['id'], $this->body($form['versionId']), '192.0.2.1');
		$jobs = $this->db->data['notification_deliveries'];
		self::assertCount(3, $jobs);
		$push = array_values(array_filter($jobs, static fn(array $job): bool => $job['channel'] === 'pwa'));
		self::assertCount(1, $push);
		self::assertSame(12, $push[0]['user_id']);
		self::assertSame(77, $push[0]['subscription_id']);
		self::assertSame('queued', $push[0]['status']);
		self::assertCount(2, $this->db->data['contact_recipients']);
	}

	public function testOutputExtensionDispatchIsRealAndItsFailureRollsBackTheReceipt(): void {
		$handler = new class implements JSTools\Forms\Output {
			public bool $called = false;
			public function type(): string { return 'probe'; }
			public function validate(array $config): array { return ['id' => $config['id'], 'type' => $this->type()]; }
			public function stage(array $config, array $definition, array $answers, int $submissionId, int $connectionId): void { $this->called = true; throw Failure::storage(); }
		};
		$this->forms->addOutput($handler);
		$definition = $this->definition();
		$definition['outputs'][] = ['id' => 'probe', 'type' => 'probe'];
		$form = $this->forms->create($definition);
		$this->fails(503, fn() => $this->forms->submit($form['id'], $this->body($form['versionId']), '192.0.2.1'));
		self::assertTrue($handler->called);
		foreach (['form_submissions', 'contact_messages', 'contact_recipients', 'notification_deliveries'] as $name) { self::assertSame([], $this->db->data[$name] ?? []); }
	}

	public function testFailedCreationCommitCannotReturnAFormDto(): void {
		$this->db->loseCommit = true;
		$this->fails(503, fn() => $this->forms->create($this->definition()));
		self::assertSame([], $this->db->data['forms'] ?? []);
		self::assertSame([], $this->db->data['form_versions'] ?? []);
	}

	public function testOldVersionAndUuidReuseAcrossFormsRejectBeforeNewWrites(): void {
		$form = $this->forms->create($this->definition());
		$this->forms->save($form['id'], $this->definition() + ['revision' => 1]);
		$before = $this->db->data;
		$this->fails(409, fn() => $this->forms->submit($form['id'], $this->body($form['versionId']), '192.0.2.1'));
		self::assertSame($before, $this->db->data);
		$current = $this->forms->get($form['id']);
		$this->forms->submit($form['id'], $this->body($current['versionId']), '192.0.2.1');
		$another = $this->forms->create($this->definition());
		$before = $this->db->data;
		$this->fails(409, fn() => $this->forms->submit($another['id'], $this->body($another['versionId']), '192.0.2.1'));
		self::assertSame($before, $this->db->data);
	}

	public function testSubmissionFailuresAndNativeReconnectsCannotAcknowledgePartialWork(): void {
		$form = $this->forms->create($this->definition());
		$before = $this->db->data;
		foreach (["SELECT 1,13,'unread',1", 'INSERT INTO test_only_js_tools_notification_deliveries'] as $failure) {
			$this->db->failOn = $failure;
			$this->fails(503, fn() => $this->forms->submit($form['id'], $this->body($form['versionId']), '192.0.2.1'));
			foreach (['form_submissions', 'contact_messages', 'contact_recipients', 'notification_deliveries'] as $name) { self::assertSame([], $this->db->data[$name] ?? []); }
		}
		$this->db->failOn = null;
		$this->db->reconnectOn = 'INSERT INTO test_only_js_tools_notification_deliveries';
		$this->fails(503, fn() => $this->forms->submit($form['id'], $this->body($form['versionId']), '192.0.2.1'));
		foreach (['form_submissions', 'contact_messages', 'contact_recipients', 'notification_deliveries'] as $name) { self::assertSame([], $this->db->data[$name] ?? []); }
		self::assertSame($before['forms'], $this->db->data['forms']);
		self::assertFalse($this->db->suppressed);
	}

	public function testFailedSaveAndReconnectRollbackNewVersionAndHeaderTogether(): void {
		$form = $this->forms->create($this->definition());
		$before = $this->db->data;
		$this->db->reconnectOn = 'UPDATE test_only_js_tools_forms';
		$this->fails(503, fn() => $this->forms->save($form['id'], $this->definition() + ['revision' => 1]));
		self::assertSame($before, $this->db->data);
		$this->db->failOn = 'UPDATE test_only_js_tools_forms';
		$this->fails(503, fn() => $this->forms->save($form['id'], $this->definition() + ['revision' => 1]));
		self::assertSame($before, $this->db->data);
	}

	public function testCommitReadbackDoesNotAcceptMissingReceipt(): void {
		$form = $this->forms->create($this->definition());
		$this->db->reconnectOn = 'COMMIT';
		$this->fails(503, fn() => $this->forms->submit($form['id'], $this->body($form['versionId']), '192.0.2.1'));
		self::assertSame([], $this->db->data['form_submissions'] ?? []);
		$this->db->loseCommit = true;
		$this->fails(503, fn() => $this->forms->submit($form['id'], $this->body($form['versionId']), '192.0.2.1'));
		self::assertSame([], $this->db->data['form_submissions'] ?? []);
		$this->fails(503, fn() => $this->forms->save($form['id'], $this->definition() + ['revision' => 1]));
		self::assertSame($form, $this->forms->get($form['id']));
	}

	public function testQuotasAreSharedAcrossFormsAndRevokedMembersFailClosed(): void {
		$first = $this->forms->create($this->definition());
		$second = $this->forms->create($this->definition());
		for ($key = 1; $key <= 5; ++$key) {
			$form = $key % 2 === 0 ? $first : $second;
			$this->forms->submit($form['id'], $this->body($form['versionId'], $key), '192.0.2.1');
		}
		$this->fails(429, fn() => $this->forms->submit($first['id'], $this->body($first['versionId'], 6), '192.0.2.1'));
		TestState::$users[12]->roles = ['subscriber'];
		$this->fails(503, fn() => $this->forms->submit($first['id'], $this->body($first['versionId'], 7), '192.0.2.2'));
		self::assertCount(5, $this->db->data['form_submissions']);
		self::assertStringNotContainsString('192.0.2.', implode("\n", $this->db->sql));
	}

	public function testNotificationConfigurationRequiresCurrentCanonicalUniqueRecipients(): void {
		$handler = new Notification($this->db, $this->contactSchema, $this->delivery);
		$valid = $this->definition()['outputs'][0];
		self::assertSame($valid, $handler->validate($valid));
		foreach ([['recipientIds' => [14]], ['recipientIds' => [12, 12]], ['recipientIds' => ['12']], ['recipientIds' => []], ['channels' => []], ['channels' => ['email', 'email']], ['channels' => ['sms']], ['email' => 'external@example.invalid']] as $change) {
			try { $handler->validate(array_replace($valid, $change)); self::fail('Accepted invalid routing.'); }
			catch (InvalidArgumentException) { self::assertTrue(true); }
		}
	}

	public function testSchemaIsIndependentAdditiveAndFailClosed(): void {
		foreach (['engine' => 'MyISAM', 'validSchema' => false, 'validIndexes' => false] as $field => $value) {
			$db = new FormsDatabase();
			$db->$field = $value;
			TestState::$options['js_tools_forms_schema_version'] = 0;
			self::assertFalse((new Schema($db))->ensure());
			self::assertSame(0, TestState::$options['js_tools_forms_schema_version']);
		}
		TestState::$options['js_tools_forms_schema_version'] = 0;
		self::assertTrue((new Schema($this->db))->ensure());
		self::assertSame(1, TestState::$options['js_tools_forms_schema_version']);
		self::assertSame(4, TestState::$options['js_tools_schema_version']);
		$sql = implode("\n", $this->db->sql);
		self::assertStringNotContainsString('DROP', $sql);
		self::assertStringNotContainsString('contact_', $sql);
		self::assertStringContainsString('UNIQUE KEY submission_key (submission_key)', $sql);
	}

	public function testApiRegistersExactPermissionBoundRoutesAndValidatesBounds(): void {
		$base = new wpdb();
		$api = new Api($this->forms, new Settings($this->db), new JSTools\RestApi(new JSTools\Team\Profiles($base, new JSTools\Schema($base)), new JSTools\Workspace(new JSTools\Assets())));
		$api->register();
		self::assertSame('__return_true', TestState::$restRoutes['js-tools/v1/public/forms/(?P<id>[1-9][0-9]*)']['permission_callback']);
		self::assertSame(401, TestState::$restRoutes['js-tools/v1/forms'][0]['permission_callback'](new JSTools\Contact\ContactRequest())->data['status']);
		$request = new JSTools\Contact\ContactRequest();
		$request->params['id'] = '1';
		$request->raw = str_repeat(' ', 32769);
		self::assertSame(413, $api->submit($request)->data['status']);
		$request->raw = '[]';
		self::assertSame(400, $api->submit($request)->data['status']);
		$request->params['id'] = '9007199254740992';
		self::assertSame(400, $api->get($request)->data['status']);
		$request->params['perPage'] = 101;
		self::assertSame(400, $api->page($request)->data['status']);
	}
}
