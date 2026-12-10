<?php

declare(strict_types=1);

namespace JSTools\Team;

/** The five canonical roles, not editable profile labels or legacy capabilities, define team authority. */
final class RolePolicy {
	public const ROLES = ['js_tools_hauptleiter', 'js_tools_gruppenleiter', 'js_tools_leiter', 'js_tools_minileiter', 'js_tools_schnupperleiter'];
	private const SITE_CAPS = ['create_users', 'edit_users', 'promote_users', 'manage_options'];
	private const APP_CAPS = ['js_tools_access_workspace', 'js_tools_edit_team', 'js_tools_approve_team', 'js_tools_manage_workspace', 'js_tools_manage_team', 'js_tools_manage_settings', 'js_tools_upload_team_pictures', 'js_tools_manage_planning', 'js_tools_manage_galleries'];

	/** @return array<string,string> */
	public static function labels(): array {
		return [
			'js_tools_hauptleiter' => __('Head leader', 'js-tools'),
			'js_tools_gruppenleiter' => __('Group leader', 'js-tools'),
			'js_tools_leiter' => __('Leader', 'js-tools'),
			'js_tools_minileiter' => __('Junior leader', 'js-tools'),
			'js_tools_schnupperleiter' => __('Trial leader', 'js-tools'),
		];
	}

	public static function isAdministrator(\WP_User $user): bool {
		return in_array('administrator', $user->roles, true);
	}

	public static function teamRole(\WP_User $user): ?string {
		if (self::isAdministrator($user)) {
			return null;
		}
		foreach (self::ROLES as $role) {
			if (in_array($role, $user->roles, true)) {
				return $role;
			}
		}
		return null;
	}

	public static function teamRoleKey(\WP_User $user): ?string {
		$role = self::teamRole($user);
		return $role === null ? null : substr($role, strlen('js_tools_'));
	}

	public static function allows(\WP_User $user, string $capability): bool {
		$admin = self::isAdministrator($user);
		$role = self::teamRole($user);
		return match ($capability) {
			'js_tools_access_workspace' => $admin || $role !== null,
			'js_tools_edit_team', 'js_tools_manage_planning', 'js_tools_manage_galleries' => $admin || in_array($role, ['js_tools_hauptleiter', 'js_tools_gruppenleiter'], true),
			'js_tools_approve_team', 'js_tools_manage_team', 'js_tools_manage_workspace', 'js_tools_upload_team_pictures' => $admin || $role === 'js_tools_hauptleiter',
			'js_tools_manage_settings' => $admin,
			default => false,
		};
	}

	public function register(): void {
		add_action('init', [$this, 'upgrade'], 0);
		add_filter('user_has_cap', [$this, 'capabilities'], 100, 4);
		add_filter('option_users_can_register', '__return_false');
		add_filter('default_option_users_can_register', '__return_false');
	}

	/** @param array<string,bool> $allcaps @param list<string> $caps @param array<mixed> $args @return array<string,bool> */
	public function capabilities(array $allcaps, array $caps, array $args, \WP_User $user): array {
		foreach (self::APP_CAPS as $capability) {
			$allcaps[$capability] = self::allows($user, $capability);
		}
		if (!self::isAdministrator($user)) {
			foreach (self::SITE_CAPS as $capability) {
				$allcaps[$capability] = false;
			}
		}
		return $allcaps;
	}

	public function upgrade(): void {
		foreach (self::labels() as $slug => $label) {
			$role = get_role($slug) ?? add_role($slug, $label, ['read' => true]);
			if ($role === null) {
				continue;
			}
			$user = new \WP_User();
			$user->roles = [$slug];
			foreach (self::APP_CAPS as $capability) {
				$grant = self::allows($user, $capability);
				if (($role->capabilities[$capability] ?? false) !== $grant) {
					$role->add_cap($capability, $grant);
				}
			}
			foreach (self::SITE_CAPS as $capability) {
				if (isset($role->capabilities[$capability])) {
					$role->remove_cap($capability);
				}
			}
		}
		if (get_role('js_tools_leader') !== null) {
			remove_role('js_tools_leader');
		}
		self::migrateLegacy(wp_get_current_user());
	}

	public static function migrateLegacy(\WP_User $user): void {
		if (empty($user->caps['js_tools_leader']) || self::isAdministrator($user)) {
			return;
		}
		if (self::teamRole($user) === null) {
			$user->add_role('js_tools_leiter');
		}
		$user->remove_cap('js_tools_leader');
	}
}
