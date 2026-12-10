<?php

declare(strict_types=1);

namespace JSTools\Planning;

use JSTools\Contact\Failure;
use JSTools\Team\RolePolicy;

final class Planning {
	public function __construct(private readonly \wpdb $db, private readonly Schema $schema) {}

	private function allowed(string $capability): bool {
		$id = get_current_user_id();
		wp_cache_delete($id, 'users');
		wp_cache_delete($id, 'user_meta');
		$user = get_userdata($id);
		return $user instanceof \WP_User && RolePolicy::allows($user, $capability);
	}

	private function workspace(): void {
		if (!$this->allowed('js_tools_access_workspace')) { throw new Failure(403, __('Planning access denied.', 'js-tools')); }
	}

	private function manager(): void {
		$this->workspace();
		if (!$this->allowed('js_tools_manage_planning')) { throw new Failure(403, __('Planning changes are not allowed.', 'js-tools')); }
	}

	private function ready(): void { if (!$this->schema->ensure()) { throw Failure::storage(); } }

	/** @param callable():array<mixed> $operation @return array<mixed> */
	private function quiet(callable $operation): array {
		$previous = $this->db->suppress_errors(true);
		try { $this->ready(); return $operation(); }
		finally { $this->db->suppress_errors($previous); }
	}

	/** @return list<array<string,mixed>> */
	private function rows(string $sql): array {
		$rows = $this->db->get_results($sql, ARRAY_A);
		if (!is_array($rows) || $this->db->last_error !== '') { throw Failure::storage(); }
		return $rows;
	}

	private function scalar(string $sql): mixed {
		$value = $this->db->get_var($sql);
		if ($value === null || $this->db->last_error !== '') { throw Failure::storage(); }
		return $value;
	}

	private function execute(string $sql): int {
		$result = $this->db->query($sql);
		if ($result === false || $this->db->last_error !== '') { throw Failure::storage(); }
		return $result;
	}

	/** @param array<string,mixed> $row @return array<string,mixed> */
	private function dto(string $kind, array $row): array {
		$base = ['id' => Definition::positiveId((int) $row['id']), 'title' => $row['title']];
		return match ($kind) {
			'calendars' => $base + ['color' => $row['color'], 'visibility' => $row['visibility'], 'revision' => (int) $row['revision']],
			'semesters' => $base + ['startDate' => $row['start_date'], 'endDate' => $row['end_date'], 'revision' => (int) $row['revision']],
			'events' => $base + ['calendarId' => (int) $row['calendar_id'], 'semesterId' => (int) $row['semester_id'] === 0 ? null : (int) $row['semester_id'], 'description' => $row['description'], 'location' => $row['location'], 'allDay' => (int) $row['all_day'] === 1, 'startsAt' => $row['starts_at'], 'endsAt' => $row['ends_at'], 'timezone' => $row['timezone'], 'status' => $row['status'], 'revision' => (int) $row['revision'], 'uid' => $row['uid'], 'createdAt' => str_replace(' ', 'T', $row['created_at']) . 'Z', 'updatedAt' => str_replace(' ', 'T', $row['updated_at']) . 'Z'],
			default => throw new \LogicException('Unknown planning entity.'),
		};
	}

	/** @return array<string,mixed> */
	private function current(string $kind, int $id): array {
		Definition::positiveId($id);
		$table = $this->schema->table($kind);
		$row = $this->db->get_row($this->db->prepare("SELECT * FROM {$table} WHERE id = %d", $id), ARRAY_A);
		if ($this->db->last_error !== '') { throw Failure::storage(); }
		if (!is_array($row)) { throw new Failure(404, __('Planning item not found.', 'js-tools')); }
		return $this->dto($kind, $row);
	}

	private function timezone(): string {
		$timezone = wp_timezone_string();
		if ($timezone === '+00:00' || $timezone === '-00:00') { $timezone = 'UTC'; }
		try { return Definition::timezone($timezone); }
		catch (\InvalidArgumentException) { throw new Failure(503, __('Configure an IANA site timezone for planning.', 'js-tools')); }
	}

	/** @return array<string,mixed> */
	public function settings(): array {
		$this->workspace();
		return ['calendars' => $this->calendars(), 'semesters' => $this->semesters(), 'timezone' => $this->timezone(), 'canManage' => $this->allowed('js_tools_manage_planning')];
	}

	/** @return list<array<string,mixed>> */
	public function calendars(bool $publicOnly = false): array {
		if (!$publicOnly) { $this->workspace(); }
		return $this->quiet(function () use ($publicOnly): array {
			$table = $this->schema->table('calendars');
			$rows = $this->rows("SELECT * FROM {$table}" . ($publicOnly ? " WHERE visibility = 'public'" : '') . ' ORDER BY id ASC LIMIT 101');
			if (count($rows) > 100) { throw Failure::storage(); }
			return array_map(fn(array $row): array => $this->dto('calendars', $row), $rows);
		});
	}

	/** @return list<array<string,mixed>> */
	public function semesters(): array {
		$this->workspace();
		return $this->quiet(function (): array {
			$table = $this->schema->table('semesters');
			$rows = $this->rows("SELECT * FROM {$table} ORDER BY start_date ASC,id ASC LIMIT 201");
			if (count($rows) > 200) { throw Failure::storage(); }
			return array_map(fn(array $row): array => $this->dto('semesters', $row), $rows);
		});
	}

	/** Trusted metadata lookup for freshly authorized bearer feeds. @return array<string,mixed> */
	public function calendar(int $id, bool $publicOnly = false): array {
		return $this->quiet(function () use ($id, $publicOnly): array {
			$value = $this->current('calendars', $id);
			if ($publicOnly && $value['visibility'] !== 'public') { throw new Failure(404, __('Calendar not found.', 'js-tools')); }
			return $value;
		});
	}

	/** @param array<string,mixed> $query @return array<string,mixed> */
	public function events(array $query = [], bool $publicOnly = false): array {
		if (!$publicOnly) { $this->workspace(); }
		$q = Definition::query($query, $this->timezone());
		return $this->quiet(function () use ($q, $publicOnly): array {
			$events = $this->schema->table('events'); $calendars = $this->schema->table('calendars');
			$next = (new \DateTimeImmutable($q['to'], new \DateTimeZone('UTC')))->modify('+1 day')->format('Y-m-d');
			$where = $this->db->prepare("e.starts_at < %s AND ((e.all_day = 1 AND e.ends_at > %s) OR (e.all_day = 0 AND e.ends_at > %s))", $next, $q['from'], $q['from'] . 'T00:00');
			if ($publicOnly) { $where .= " AND c.visibility = 'public'"; }
			if ($publicOnly || !$this->allowed('js_tools_manage_planning')) { $where .= " AND e.status IN ('published','cancelled')"; }
			foreach (['calendarId' => 'calendar_id', 'semesterId' => 'semester_id'] as $key => $column) { if ($q[$key] !== null) { $where .= $this->db->prepare(" AND e.{$column} = %d", $q[$key]); } }
			$from = "FROM {$events} e INNER JOIN {$calendars} c ON c.id = e.calendar_id WHERE {$where}";
			$total = (int) $this->scalar("SELECT COUNT(*) {$from}");
			$rows = $this->rows($this->db->prepare("SELECT e.* {$from} ORDER BY e.starts_at ASC,e.id ASC LIMIT %d OFFSET %d", $q['perPage'], ($q['page'] - 1) * $q['perPage']));
			return ['events' => array_map(fn(array $row): array => $this->dto('events', $row), $rows), 'total' => $total, 'page' => $q['page'], 'perPage' => $q['perPage']];
		});
	}

	/** @return array<string,mixed> */
	public function event(int $id): array {
		$this->workspace();
		return $this->quiet(function () use ($id): array {
			$value = $this->current('events', $id);
			$this->current('calendars', $value['calendarId']);
			if ($value['status'] === 'draft' && !$this->allowed('js_tools_manage_planning')) { throw new Failure(404, __('Event not found.', 'js-tools')); }
			return $value;
		});
	}

	/** Trusted server-side projection; callers authorize internal bearer access first. @return list<array<string,mixed>> */
	public function feedEvents(int $calendarId, bool $publicOnly): array {
		Definition::positiveId($calendarId);
		return $this->quiet(function () use ($calendarId, $publicOnly): array {
			$this->calendar($calendarId, $publicOnly);
			$events = $this->schema->table('events'); $calendars = $this->schema->table('calendars');
			$sql = $this->db->prepare("SELECT e.* FROM {$events} e INNER JOIN {$calendars} c ON c.id = e.calendar_id WHERE e.calendar_id = %d AND e.status IN ('published','cancelled')", $calendarId);
			if ($publicOnly) { $sql .= " AND c.visibility = 'public'"; }
			$rows = $this->rows($sql . ' ORDER BY e.starts_at ASC,e.id ASC LIMIT 5001');
			if (count($rows) > 5000) { throw new Failure(503, __('This calendar exceeds the feed limit.', 'js-tools')); }
			return array_map(fn(array $row): array => $this->dto('events', $row), $rows);
		});
	}

	/** @param array<string,mixed> $body @return array<string,mixed> */
	public function saveCalendar(?int $id, array $body): array {
		$this->manager();
		return $this->save('calendars', $id, $body, Definition::calendar($body));
	}

	/** @param array<string,mixed> $body @return array<string,mixed> */
	public function saveSemester(?int $id, array $body): array {
		$this->manager();
		return $this->save('semesters', $id, $body, Definition::semester($body));
	}

	/** @param array<string,mixed> $body @return array<string,mixed> */
	public function saveEvent(?int $id, array $body): array {
		$this->manager();
		return $this->save('events', $id, $body, Definition::event($body));
	}

	/** Shared relationship lock; DDL is complete before this transaction starts.
	 * @param array<string,mixed> $body @param array<string,mixed> $value @return array<string,mixed>
	 */
	private function save(string $kind, ?int $id, array $body, array $value): array {
		if ($id !== null) { Definition::positiveId($id); }
		if ($id === null && array_key_exists('revision', $body)) { throw new \InvalidArgumentException(__('New items cannot have a revision.', 'js-tools')); }
		$revision = $id === null ? 0 : Definition::positiveId($body['revision'] ?? null);
		if ($revision >= Definition::MAX_ID) { throw new \InvalidArgumentException(__('The revision is exhausted.', 'js-tools')); }
		return $this->quiet(function () use ($kind, $id, $value, $revision): array {
			$lock = 'js_planning_edit_' . substr(hash('sha256', $this->schema->table('calendars')), 0, 40);
			$connection = (int) $this->scalar('SELECT CONNECTION_ID()');
			if ($connection < 1 || (string) $this->scalar($this->db->prepare('SELECT GET_LOCK(%s, 5)', $lock)) !== '1') { throw Failure::storage(); }
			try {
				$this->guard($connection, $lock);
				$this->execute('START TRANSACTION');
				try {
					$this->manager();
					$current = $id === null ? null : $this->current($kind, $id);
					if ($current !== null && $current['revision'] !== $revision) { throw Failure::conflict(); }
					$this->relationships($kind, $id, $value);
					if ($id === null && $kind !== 'events') {
						$count = (int) $this->scalar('SELECT COUNT(*) FROM ' . $this->schema->table($kind));
						if ($count >= ($kind === 'calendars' ? 100 : 200)) { throw new \InvalidArgumentException(__('The planning collection limit has been reached.', 'js-tools')); }
					}
					$columns = $this->columns($kind, $value);
					$columns['revision'] = $revision + 1;
					if ($kind === 'events') {
						$columns['uid'] = $current['uid'] ?? wp_generate_uuid4();
						$columns['created_at'] = $current === null ? gmdate('Y-m-d H:i:s') : str_replace('T', ' ', substr($current['createdAt'], 0, 19));
						$columns['updated_at'] = gmdate('Y-m-d H:i:s');
					}
					$this->manager();
					$this->guard($connection, $lock);
					$guard = $this->db->prepare('CONNECTION_ID() = %d AND IS_USED_LOCK(%s) = %d', $connection, $lock, $connection);
					$table = $this->schema->table($kind);
					if ($id === null) {
						$fields = implode(',', array_keys($columns));
						$values = implode(',', array_map(fn(mixed $v): string => $this->db->prepare(is_int($v) ? '%d' : '%s', $v), array_values($columns)));
						$affected = $this->execute("INSERT INTO {$table} ({$fields}) SELECT {$values} WHERE {$guard}");
						$id = (int) $this->db->insert_id;
					} else {
						$sets = [];
						foreach ($columns as $column => $v) { $sets[] = $column . ' = ' . $this->db->prepare(is_int($v) ? '%d' : '%s', $v); }
						$affected = $this->execute($this->db->prepare("UPDATE {$table} SET " . implode(',', $sets) . " WHERE id = %d AND revision = %d AND {$guard}", $id, $revision));
					}
					if ($affected !== 1 || $id < 1) { throw Failure::storage(); }
					$expected = $this->dto($kind, ['id' => $id] + $columns);
					$this->guard($connection, $lock);
					$this->execute('COMMIT');
					$this->guard($connection, $lock);
					try { $saved = $this->current($kind, $id); }
					catch (Failure) { throw Failure::storage(); }
					if ($saved !== $expected) { throw Failure::storage(); }
					return $saved;
				} catch (\Throwable $error) { $this->db->query('ROLLBACK'); throw $error; }
			} finally { $this->db->get_var($this->db->prepare('SELECT RELEASE_LOCK(%s)', $lock)); }
		});
	}

	private function guard(int $connection, string $lock): void {
		if ((int) $this->scalar('SELECT CONNECTION_ID()') !== $connection || (int) $this->scalar($this->db->prepare('SELECT IS_USED_LOCK(%s)', $lock)) !== $connection) { throw Failure::storage(); }
	}

	/** @param array<string,mixed> $value */
	private function relationships(string $kind, ?int $id, array $value): void {
		if ($kind === 'events') {
			$this->current('calendars', $value['calendarId']);
			if ($value['semesterId'] !== null) { Definition::withinSemester($value, $this->current('semesters', $value['semesterId'])); }
		}
		if ($kind === 'semesters' && $id !== null) {
			$table = $this->schema->table('events');
			// Ask for one violating row instead of loading an unbounded semester collection.
			$next = (new \DateTimeImmutable($value['endDate'], new \DateTimeZone('UTC')))->modify('+1 day')->format('Y-m-d');
			$bad = $this->rows($this->db->prepare("SELECT id FROM {$table} WHERE semester_id = %d AND (starts_at < %s OR (all_day = 1 AND ends_at > %s) OR (all_day = 0 AND ends_at > %s)) LIMIT 1", $id, $value['startDate'], $next, $next . 'T00:00'));
			if ($bad !== []) { throw new \InvalidArgumentException(__('Existing events must remain inside the semester.', 'js-tools')); }
		}
	}

	/** @param array<string,mixed> $value @return array<string,mixed> */
	private function columns(string $kind, array $value): array {
		if ($kind === 'calendars') { return $value; }
		if ($kind === 'semesters') { return ['title' => $value['title'], 'start_date' => $value['startDate'], 'end_date' => $value['endDate']]; }
		return ['calendar_id' => $value['calendarId'], 'semester_id' => $value['semesterId'] ?? 0, 'title' => $value['title'], 'description' => $value['description'], 'location' => $value['location'], 'all_day' => (int) $value['allDay'], 'starts_at' => $value['startsAt'], 'ends_at' => $value['endsAt'], 'timezone' => $value['timezone'], 'status' => $value['status']];
	}
}
