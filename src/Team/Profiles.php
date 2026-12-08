<?php

declare(strict_types=1);

namespace JSTools\Team;

use JSTools\Schema;

final class Profiles {
	public function __construct(private readonly \wpdb $db, private readonly Schema $schema) {}

	private function requireSchema(): void {
		if (!$this->schema->ensure()) {
			throw new \RuntimeException(__('Team storage is unavailable. Ask an administrator to check the JS Tools database schema.', 'js-tools'));
		}
	}

	public static function hasAccess(int $userId): bool {
		$user = get_userdata($userId);
		return $user instanceof \WP_User && RolePolicy::teamRole($user) !== null;
	}

	public function get(int $userId, bool $create = false): ?Profile {
		$this->requireSchema();
		// Capture the CAS revision before sampling authority, including metadata cached by permissions.
		$row = $this->readRow($userId);
		wp_cache_delete($userId, 'user_meta');
		$user = get_userdata($userId);
		$role = $user instanceof \WP_User ? RolePolicy::teamRoleKey($user) : null;
		$table = $this->schema->table();
		if ($row === null && $create && $role !== null && $user instanceof \WP_User) {
			$name = sanitize_text_field($user->display_name);
			$name = preg_match('/^.{1,100}/us', $name, $match) === 1 ? $match[0] : '';
			if (preg_match('/[^\s\p{Z}]/u', $name) !== 1) {
				$name = __('Team member', 'js-tools');
			}
			$result = $this->db->query($this->db->prepare("INSERT INTO {$table} (user_id, display_name, bio, status, revision, team_role) VALUES (%d, %s, '', 'pending', 1, %s) ON DUPLICATE KEY UPDATE user_id = user_id", $userId, $name, $role));
			if ($result === false) {
				throw new \RuntimeException(__('Could not create the team profile.', 'js-tools'));
			}
			if ($result === 1) {
				return new Profile($userId, $name, '', 'pending', 1, 0, $role);
			}
			// Another creator won: re-read before a fresh sample, without another insert.
			return $this->get($userId);
		}
		if ($row !== null && ($row['team_role'] ?? null) !== ($role ?? '')) {
			// NULL means an unknown v2 review; empty means a known nonmember.
			// Update just role/status/revision atomically; repeated hooks are no-ops.
			$result = $this->db->query($this->db->prepare("UPDATE {$table} SET team_role = %s, status = 'pending', revision = revision + 1 WHERE user_id = %d AND revision = %d AND NOT (team_role <=> %s)", $role ?? '', $userId, (int) $row['revision'], $role ?? ''));
			if ($result === false) {
				throw new \RuntimeException(__('Could not save the team profile.', 'js-tools'));
			}
			if ($result !== 1) {
				throw new \DomainException(__('This profile changed. Reload before saving or approving it.', 'js-tools'));
			}
			$row = $this->readRow($userId);
			if ($row !== null && ($row['team_role'] ?? null) !== ($role ?? '')) {
				throw new \DomainException(__('This profile changed. Reload before saving or approving it.', 'js-tools'));
			}
		}
		return $row === null || $role === null ? null : $this->fromRow($row);
	}

	/** @return array<string,mixed>|null */
	private function readRow(int $userId): ?array {
		$table = $this->schema->table();
		$row = $this->db->get_row($this->db->prepare("SELECT * FROM {$table} WHERE user_id = %d", $userId), ARRAY_A);
		if ($this->db->last_error !== '') {
			throw new \RuntimeException(__('Could not read the team profile.', 'js-tools'));
		}
		return $row;
	}

	public function save(Profile $profile, int $expectedRevision): Profile {
		$this->requireSchema();
		if (!self::hasAccess($profile->userId)) {
			throw new \InvalidArgumentException(__('This account no longer has workspace access.', 'js-tools'));
		}
		$current = $this->get($profile->userId);
		if ($current === null || $current->revision !== $expectedRevision || $current->teamRole !== $profile->teamRole) {
			throw new \DomainException(__('This profile changed. Reload before saving or approving it.', 'js-tools'));
		}
		$result = $this->db->update($this->schema->table(), [
			'display_name' => $profile->displayName,
			'bio' => $profile->bio,
			'status' => $profile->status,
			'revision' => $profile->revision,
			'picture_id' => $profile->pictureId,
			'picture_style' => $profile->pictureStyle,
			'card_color' => $profile->cardColor,
		], ['user_id' => $profile->userId, 'revision' => $expectedRevision, 'team_role' => $profile->teamRole], ['%s', '%s', '%s', '%d', '%d', '%s', '%s'], ['%d', '%d', '%s']);
		if ($result === false) {
			throw new \RuntimeException(__('Could not save the team profile.', 'js-tools'));
		}
		if ($result !== 1) {
			throw new \DomainException(__('This profile changed. Reload before saving or approving it.', 'js-tools'));
		}
		return $profile;
	}

	/** @return array{members:list<array<string,mixed>>,total:int,page:int,perPage:int} */
	public function page(int $page, int $perPage): array {
		$this->requireSchema();
		$offset = ($page - 1) > intdiv(PHP_INT_MAX, $perPage) ? PHP_INT_MAX : ($page - 1) * $perPage;
		$query = $this->users($offset, $perPage, true);
		$members = [];
		foreach ($query->get_results() as $id) {
			$profile = $this->get((int) $id, true);
			if ($profile !== null) {
				$members[] = $this->privateData($profile);
			}
		}
		return ['members' => $members, 'total' => (int) $query->get_total(), 'page' => $page, 'perPage' => $perPage];
	}

	private function users(int $offset, int $limit, bool $count): \WP_User_Query {
		return new \WP_User_Query([
			'role__in' => RolePolicy::ROLES, 'role__not_in' => ['administrator'],
			'fields' => 'ID', 'number' => $limit, 'offset' => $offset, 'count_total' => $count,
			'orderby' => ['display_name' => 'ASC', 'ID' => 'ASC'],
		]);
	}

	/** @return array<string,mixed> */
	public function privateData(Profile $profile): array {
		return $profile->toArray() + ['pictureUrl' => ProfilePictures::url($profile->pictureId, $profile->pictureStyle === 'portrait' ? 'large' : 'medium')];
	}

	/** @return list<Profile> */
	public function all(bool $approvedOnly = false): array {
		return iterator_to_array($this->iterate($approvedOnly), false);
	}

	/** @return \Generator<int,Profile> */
	private function iterate(bool $approvedOnly): \Generator {
		$this->requireSchema();
		$offset = 0;
		do {
			$ids = $this->users($offset, 100, false)->get_results();
			foreach ($ids as $id) {
				$profile = $this->get((int) $id);
				if ($profile !== null && (!$approvedOnly || $profile->status === 'approved')) {
					yield $profile;
				}
			}
			$offset += 100;
		} while (count($ids) === 100);
	}

	/** @return list<array{displayName:string,bio:string,pictureStyle:string,cardColor:string,teamRole:string,pictureUrl:?string}> */
	public function publicMembers(): array {
		$members = [];
		foreach ($this->iterate(true) as $profile) {
			$user = get_userdata($profile->userId);
			$role = $user instanceof \WP_User ? RolePolicy::teamRoleKey($user) : null;
			$projection = $profile->publicProjection($role !== null && $role === $profile->teamRole);
			if ($projection !== null && $role !== null) {
				$members[] = $projection + ['teamRole' => $role, 'pictureUrl' => ProfilePictures::url($profile->pictureId, $profile->pictureStyle === 'portrait' ? 'large' : 'medium')];
			}
		}
		return $members;
	}

	/** @param array<string,mixed> $row */
	private function fromRow(array $row): Profile {
		return new Profile((int) $row['user_id'], (string) $row['display_name'], (string) $row['bio'], (string) $row['status'], (int) $row['revision'], (int) ($row['picture_id'] ?? 0), isset($row['team_role']) && $row['team_role'] !== '' ? (string) $row['team_role'] : null, (string) ($row['picture_style'] ?? 'circle'), (string) ($row['card_color'] ?? ''));
	}
}
