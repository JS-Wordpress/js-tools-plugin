<?php

declare(strict_types=1);

use JSTools\Team\RolePolicy;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/WordPressDoubles.php';

/** Canonical role policy tests, not a real WordPress capability integration. */
final class RolePolicyTest extends TestCase {
	public function testPlanningManagementUsesCanonicalAdministratorHeadAndGroupLeaderRoles(): void {
		foreach (['js_tools_manage_planning', 'js_tools_manage_galleries'] as $capability) {
			foreach (['administrator', 'js_tools_hauptleiter', 'js_tools_gruppenleiter', 'js_tools_leiter', 'js_tools_minileiter', 'js_tools_schnupperleiter', 'subscriber'] as $role) {
				$user = new WP_User(12, [$role]);
				$user->caps[$capability] = true;
				$expected = in_array($role, ['administrator', 'js_tools_hauptleiter', 'js_tools_gruppenleiter'], true);
				self::assertSame($expected, RolePolicy::allows($user, $capability), $capability . ' ' . $role);
				$caps = (new RolePolicy())->capabilities([$capability => true], [], [], $user);
				self::assertSame($expected, $caps[$capability], $capability . ' ' . $role);
			}
		}
	}

	public function testOnlyAdministratorsAndHeadLeadersMayUploadPictures(): void {
		foreach (['administrator', 'js_tools_hauptleiter', 'js_tools_gruppenleiter', 'js_tools_leiter', 'js_tools_minileiter', 'js_tools_schnupperleiter'] as $role) {
			self::assertSame(in_array($role, ['administrator', 'js_tools_hauptleiter'], true), RolePolicy::allows(new WP_User(12, [$role]), 'js_tools_upload_team_pictures'));
		}
	}

	public function testLegacyMigrationPreservesExistingCanonicalRoleAndAccountData(): void {
		$user = new WP_User(12, ['js_tools_leader']);
		$user->display_name = 'Unchanged Name';
		RolePolicy::migrateLegacy($user);
		self::assertSame('js_tools_leiter', RolePolicy::teamRole($user));
		self::assertArrayNotHasKey('js_tools_leader', $user->caps);
		self::assertSame('Unchanged Name', $user->display_name);
		$user = new WP_User(13, ['js_tools_leader', 'js_tools_gruppenleiter']);
		RolePolicy::migrateLegacy($user);
		self::assertSame(['js_tools_gruppenleiter'], $user->roles);
		$admin = new WP_User(14, ['administrator', 'js_tools_leader']);
		RolePolicy::migrateLegacy($admin);
		self::assertSame(['administrator', 'js_tools_leader'], $admin->roles);
		self::assertNull(RolePolicy::teamRole($admin));
	}

	public function testObsoleteCapsCannotGrantAuthorityAndTeamRolesCannotCreateAccounts(): void {
		$policy = new RolePolicy();
		$member = new WP_User(12, ['js_tools_leiter']);
		$caps = $policy->capabilities(['js_tools_manage_team' => true, 'js_tools_edit_team' => true, 'create_users' => true], [], [], $member);
		self::assertFalse($caps['js_tools_manage_team']);
		self::assertFalse($caps['js_tools_edit_team']);
		self::assertFalse($caps['create_users']);
		self::assertTrue($caps['js_tools_access_workspace']);
	}

	public function testRolePriorityAndAdministratorExclusionIgnoreObsoleteCapabilities(): void {
		$user = new WP_User(12, ['js_tools_leiter', 'js_tools_gruppenleiter']);
		self::assertSame('js_tools_gruppenleiter', RolePolicy::teamRole($user));
		self::assertTrue(RolePolicy::allows($user, 'js_tools_edit_team'));
		self::assertFalse(RolePolicy::allows($user, 'js_tools_approve_team'));
		$user->roles[] = 'administrator';
		self::assertNull(RolePolicy::teamRole($user));
		self::assertTrue(RolePolicy::allows($user, 'js_tools_approve_team'));
		self::assertFalse(RolePolicy::allows(new WP_User(13, ['subscriber']), 'js_tools_access_workspace'));
	}

	public function testRoleUpgradeRestrictsNativeAccountAuthorityAndDisablesRegistration(): void {
		TestState::$roles = [];
		TestState::$hooks = [];
		$policy = new RolePolicy();
		$policy->register();
		$policy->upgrade();
		self::assertFalse(TestState::$hooks['option_users_can_register'][0](true));
		self::assertCount(5, RolePolicy::labels());
		foreach (array_keys(RolePolicy::labels()) as $role) {
			self::assertArrayHasKey($role, TestState::$roles);
			foreach (['create_users', 'edit_users', 'promote_users', 'manage_options'] as $cap) {
				self::assertFalse(TestState::$roles[$role]->capabilities[$cap] ?? false);
			}
		}
	}
}
