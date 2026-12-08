<?php

declare(strict_types=1);

use JSTools\Schema;
use JSTools\Team\Profiles;
use JSTools\Team\Provisioning;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/WordPressDoubles.php';

/** Only synthetic users, scheduler and in-memory storage are exercised. */
final class ProvisioningTest extends TestCase {
	public function testNativeLifecycleHooksProvisionAnAccountBeforeItsOwnVisit(): void {
		TestState::$access = [12 => false];
		TestState::$hooks = [];
		$db = new wpdb();
		$provisioning = new Provisioning(new Profiles($db, new Schema($db)));
		$provisioning->register();
		foreach (['user_register', 'profile_update', 'set_user_role', 'add_user_role', 'remove_user_role', 'granted_super_admin'] as $hook) {
			self::assertSame([$provisioning, 'userChanged'], TestState::$hooks[$hook][0]);
		}
		TestState::$access[12] = true;
		foreach (['added_user_meta', 'updated_user_meta', 'deleted_user_meta'] as $hook) {
			[$callback, $arguments] = TestState::$hooks[$hook];
			self::assertSame(3, $arguments);
			$callback(1, 12, 'test_capabilities');
		}
		self::assertSame('pending', $db->rows[12]['status']);
	}

	public function testExistingAccountsAreProvisionedInBoundedBatchesWithoutSelfService(): void {
		TestState::$access = array_fill_keys(range(1, 205), true) + [206 => false];
		TestState::$userQueries = [];
		TestState::$options = ['js_tools_schema_version' => Schema::VERSION];
		$db = new wpdb();
		$provisioning = new Provisioning(new Profiles($db, new Schema($db)));
		$provisioning->reconcile();
		self::assertCount(100, $db->rows);
		$provisioning->reconcile();
		$provisioning->reconcile();
		self::assertCount(205, $db->rows);
		self::assertArrayNotHasKey(206, $db->rows);
		self::assertSame('pending', $db->rows[205]['status']);
		foreach (TestState::$userQueries as $query) {
			self::assertSame(100, $query['number']);
		}
	}

	public function testAccessGrantProvisionsPendingButNeverResetsApprovalOrBreaksAccountCreation(): void {
		TestState::$access = [12 => true, 13 => false];
		$db = new wpdb();
		$provisioning = new Provisioning(new Profiles($db, new Schema($db)));
		$provisioning->userChanged(13);
		self::assertSame([], $db->rows);
		TestState::$access[13] = true;
		$provisioning->userChanged(13);
		self::assertSame('pending', $db->rows[13]['status']);
		$db->rows[13]['status'] = 'approved';
		$provisioning->userChanged(13);
		self::assertSame('approved', $db->rows[13]['status']);
		$db->failWrite = true;
		$provisioning->userChanged(12);
		self::assertArrayNotHasKey(12, $db->rows);
	}
}
