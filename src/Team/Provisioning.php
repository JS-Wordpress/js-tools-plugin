<?php

declare(strict_types=1);

namespace JSTools\Team;

/** Bounded, retryable backfill; effective capabilities remain WordPress's authority. */
final class Provisioning {
	private const HOOK = 'js_tools_reconcile_profiles';
	private const CURSOR = 'js_tools_profile_cursor';

	public function __construct(private readonly Profiles $profiles) {}

	public function register(): void {
		add_action(self::HOOK, [$this, 'reconcile']);
		add_action('init', [$this, 'schedule']);
		foreach (['user_register', 'profile_update', 'set_user_role', 'add_user_role', 'remove_user_role', 'granted_super_admin'] as $hook) {
			add_action($hook, [$this, 'userChanged']);
		}
		foreach (['added_user_meta', 'updated_user_meta', 'deleted_user_meta'] as $hook) {
			add_action($hook, [$this, 'userMetaChanged'], 10, 3);
		}
		add_action('updated_option', [$this, 'optionChanged']);
	}

	public function schedule(): void {
		if (!wp_next_scheduled(self::HOOK)) {
			wp_schedule_single_event(time() + 60, self::HOOK);
		}
	}

	public function userChanged(int $userId): void {
		try {
			$user = get_userdata($userId);
			if ($user instanceof \WP_User) {
				RolePolicy::migrateLegacy($user);
			}
			$this->profiles->get($userId, true);
		} catch (\RuntimeException | \DomainException) {
			// Account creation/access changes must succeed even when team storage is down.
			$this->schedule();
		}
	}

	public function userMetaChanged(mixed $metaId, int $userId, string $key): void {
		// Other plugins can derive effective capabilities from arbitrary user metadata.
		$this->userChanged($userId);
	}

	public function optionChanged(string $option): void {
		global $wpdb;
		if ($option === $wpdb->prefix . 'user_roles') {
			update_option(self::CURSOR, 0, false);
			$this->schedule();
		}
	}

	public function reconcile(): void {
		$offset = max(0, (int) get_option(self::CURSOR, 0));
		$query = new \WP_User_Query(['blog_id' => 0, 'fields' => 'ID', 'number' => 100, 'offset' => $offset, 'orderby' => 'ID', 'order' => 'ASC', 'count_total' => false]);
		$ids = $query->get_results();
		try {
			foreach ($ids as $id) {
				$user = get_userdata((int) $id);
				if ($user instanceof \WP_User) {
					RolePolicy::migrateLegacy($user);
				}
				$this->profiles->get((int) $id, true);
			}
			update_option(self::CURSOR, count($ids) === 100 ? $offset + 100 : 0, false);
		} catch (\RuntimeException | \DomainException) {
			// Retry this same bounded batch rather than losing accounts after a storage failure.
		}
		$this->schedule();
	}
}
