<?php

declare(strict_types=1);

namespace JSTools\Contact;

use JSTools\Team\RolePolicy;

final class Settings {
	private const OPTION = 'js_tools_contact_settings';

	public function __construct(private readonly \wpdb $db) {}

	/** @return array<string,mixed> */
	public function get(): array {
		return $this->decorate($this->read());
	}

	/** Evict only this user's authority caches, never rely on an earlier permission sample. */
	public static function member(int $id): ?\WP_User {
		wp_cache_delete($id, 'users');
		wp_cache_delete($id, 'user_meta');
		$user = get_userdata($id);
		return $user instanceof \WP_User && RolePolicy::teamRole($user) !== null ? $user : null;
	}

	/** @return list<int> */
	public function activeRecipientIds(): array {
		$settings = $this->read();
		return $settings['enabled']
			? array_values(array_filter($settings['recipientIds'], static fn(int $id): bool => self::member($id) !== null))
			: [];
	}

	/** @return array{revision:int,enabled:bool,recipientIds:list<int>} */
	private function read(): array {
		// get_option() can retain a pre-lock snapshot in a persistent object cache.
		$value = $this->db->get_var($this->db->prepare("SELECT option_value FROM {$this->db->options} WHERE option_name = %s", self::OPTION));
		if ($this->db->last_error !== '') {
			throw Failure::storage();
		}
		if ($value === null) {
			return ['revision' => 1, 'enabled' => false, 'recipientIds' => []];
		}
		$data = maybe_unserialize($value);
		if (!is_array($data) || !isset($data['revision'], $data['enabled'], $data['recipientIds']) || !is_int($data['revision']) || $data['revision'] < 1 || !is_bool($data['enabled']) || !is_array($data['recipientIds']) || !array_is_list($data['recipientIds']) || count($data['recipientIds']) > 20) {
			throw Failure::storage();
		}
		foreach ($data['recipientIds'] as $id) {
			if (!is_int($id) || $id < 1) {
				throw Failure::storage();
			}
		}
		return ['revision' => $data['revision'], 'enabled' => $data['enabled'], 'recipientIds' => $data['recipientIds']];
	}

	/** @param array<string,mixed> $body @return array<string,mixed> */
	public function save(array $body): array {
		if (!isset($body['revision'], $body['enabled'], $body['recipientIds']) || !is_int($body['revision']) || $body['revision'] < 1 || $body['revision'] === PHP_INT_MAX || !is_bool($body['enabled']) || !is_array($body['recipientIds']) || !array_is_list($body['recipientIds']) || count($body['recipientIds']) > 20) {
			throw new \InvalidArgumentException(__('Contact settings require a revision, enabled flag and up to 20 recipients.', 'js-tools'));
		}
		$ids = $body['recipientIds'];
		foreach ($ids as $id) {
			if (!is_int($id) || $id < 1) {
				throw new \InvalidArgumentException(__('Choose current team members as contact recipients.', 'js-tools'));
			}
		}
		if (count(array_unique($ids)) !== count($ids) || ($body['enabled'] && $ids === [])) {
			throw new \InvalidArgumentException(__('Choose between 1 and 20 unique recipients before enabling contact.', 'js-tools'));
		}
		$lock = 'js_contact_settings_' . substr(hash('sha256', $this->db->options), 0, 40);
		if ((string) $this->db->get_var($this->db->prepare('SELECT GET_LOCK(%s, 5)', $lock)) !== '1') {
			throw Failure::storage();
		}
		try {
			$current = $this->read();
			if ($current['revision'] !== $body['revision']) {
				throw Failure::conflict();
			}
			foreach ($ids as $id) {
				if (self::member($id) === null) {
					throw new \InvalidArgumentException(__('Choose current team members as contact recipients.', 'js-tools'));
				}
			}
			$data = ['revision' => $current['revision'] + 1, 'enabled' => $body['enabled'], 'recipientIds' => $ids];
			// Reconnecting loses the named lock; a replayed query must not overwrite newer settings.
			$written = $this->db->query($this->db->prepare("INSERT INTO {$this->db->options} (option_name, option_value, autoload) SELECT %s, %s, 'no' WHERE IS_USED_LOCK(%s) = CONNECTION_ID() ON DUPLICATE KEY UPDATE option_value = VALUES(option_value), autoload = 'no'", self::OPTION, maybe_serialize($data), $lock));
			if ($written === false || $written < 1) {
				throw Failure::storage();
			}
			wp_cache_delete(self::OPTION, 'options');
			// A previously absent native option may have been negatively cached.
			$notOptions = wp_cache_get('notoptions', 'options');
			if (is_array($notOptions) && isset($notOptions[self::OPTION])) {
				unset($notOptions[self::OPTION]);
				wp_cache_set('notoptions', $notOptions, 'options');
			}
			$saved = $this->read();
			if ($saved !== $data) {
				throw Failure::storage();
			}
			return $this->decorate($saved);
		} finally {
			$this->db->get_var($this->db->prepare('SELECT RELEASE_LOCK(%s)', $lock));
		}
	}

	/** @param array{revision:int,enabled:bool,recipientIds:list<int>} $data @return array<string,mixed> */
	private function decorate(array $data): array {
		$recipients = [];
		foreach ($data['recipientIds'] as $id) {
			$member = self::member($id);
			$user = $member ?? get_userdata($id);
			$recipients[] = ['userId' => $id, 'displayName' => $user instanceof \WP_User ? $user->display_name : __('Deleted user', 'js-tools'), 'teamRole' => $member !== null ? RolePolicy::teamRoleKey($member) : null, 'active' => $member !== null];
		}
		return $data + ['recipients' => $recipients];
	}

	/** @return array<string,mixed> */
	public function recipients(int $page, int $perPage, string $search): array {
		if ($page < 1 || $page > 100000 || $perPage < 1 || $perPage > 100 || strlen($search) > 400 || preg_match('//u', $search) !== 1 || preg_match_all('/./us', $search) > 100) {
			throw new \InvalidArgumentException(__('Invalid contact recipient search or pagination.', 'js-tools'));
		}
		$args = ['role__in' => RolePolicy::ROLES, 'role__not_in' => ['administrator'], 'number' => $perPage, 'offset' => ($page - 1) * $perPage, 'fields' => 'ID', 'orderby' => 'display_name', 'order' => 'ASC', 'count_total' => true];
		if ($search !== '') {
			$args['search'] = '*' . $search . '*';
			$args['search_columns'] = ['display_name'];
		}
		$query = new \WP_User_Query($args);
		if ($this->db->last_error !== '') {
			throw Failure::storage();
		}
		$members = [];
		foreach ($query->get_results() as $id) {
			$user = self::member((int) $id);
			if ($user !== null) {
				$members[] = ['userId' => $user->ID, 'displayName' => $user->display_name, 'teamRole' => RolePolicy::teamRoleKey($user)];
			}
		}
		return ['members' => $members, 'total' => $query->get_total(), 'page' => $page, 'perPage' => $perPage];
	}
}
