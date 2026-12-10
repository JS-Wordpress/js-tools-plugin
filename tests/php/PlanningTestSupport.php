<?php

declare(strict_types=1);

namespace JSTools\Planning;

function __(string $text, string $domain): string { return $text; }
function get_option(string $name, mixed $default = false): mixed { return \TestState::$options[$name] ?? $default; }
function update_option(string $name, mixed $value, bool $autoload = false): bool { \TestState::$options[$name] = $value; return true; }
function get_current_user_id(): int { return \TestState::$currentUser; }
function get_userdata(int $id): \WP_User|false { return \TestState::$users[$id] ?? false; }
function wp_cache_delete(int $id, string $group): bool { return true; }
function wp_timezone_string(): string { return \TestState::$options['timezone_string'] ?? 'Europe/Zurich'; }
function wp_generate_uuid4(): string { $hex = bin2hex(random_bytes(16)); return substr($hex, 0, 8) . '-' . substr($hex, 8, 4) . '-4' . substr($hex, 13, 3) . '-8' . substr($hex, 17, 3) . '-' . substr($hex, 20); }
function register_rest_route(string $namespace, string $route, array $args): void { \TestState::$restRoutes[$namespace . $route] = $args; }

/** SQL-boundary double, NOT a native MySQL/concurrency test. Only synthetic fixtures. */
final class PlanningDatabase extends \wpdb {
	public int $insert_id = 0;
	public int $connectionId = 1;
	public array $data = ['calendars' => [], 'semesters' => [], 'events' => [], 'subscriptions' => []];
	public array $sql = [];
	public array $locks = [];
	public bool $suppressed = false;
	public bool $loseCommit = false;
	public ?string $reconnectOn = null;
	public ?string $failOn = null;
	public ?\Closure $afterLock = null;
	public ?\Closure $afterWrite = null;
	public ?\Closure $afterCommit = null;
	public bool $validIndexes = true;
	private ?array $snapshot = null;
	private array $nextIds = [];
	private array $ddl = [];

	public function suppress_errors(bool $suppress = true): bool { $previous = $this->suppressed; $this->suppressed = $suppress; return $previous; }
	private function name(string $table): string { $name = str_replace($this->prefix . 'js_tools_', '', trim($table, '`')); return $name === 'calendar_subscriptions' ? 'subscriptions' : $name; }

	private function observe(string $sql): void {
		$this->sql[] = $sql;
		$this->last_error = '';
		if ($this->reconnectOn !== null && str_contains($sql, $this->reconnectOn)) {
			if ($this->snapshot !== null) { $this->data = $this->snapshot; $this->snapshot = null; }
			$this->locks = []; ++$this->connectionId; $this->reconnectOn = null;
		}
	}

	public function get_var(string $sql): mixed {
		$this->observe($sql);
		if ($sql === 'SELECT CONNECTION_ID()') { return $this->connectionId; }
		if (preg_match('/SELECT (GET_LOCK|RELEASE_LOCK|IS_USED_LOCK)\(\'([^\']+)\'/', $sql, $m)) {
			if ($m[1] === 'GET_LOCK') {
				if (!$this->lockAvailable) { return 0; }
				$this->locks[$m[2]] = $this->connectionId;
				if ($this->afterLock !== null && str_contains($m[2], '_edit_')) { $callback = $this->afterLock; $this->afterLock = null; $callback(); }
				return 1;
			}
			if ($m[1] === 'IS_USED_LOCK') { return $this->locks[$m[2]] ?? null; }
			unset($this->locks[$m[2]]); return 1;
		}
		if (str_contains($sql, 'information_schema')) { return $this->validSchema ? 'InnoDB' : 'MyISAM'; }
		if (str_contains($sql, 'COUNT(*)')) { return count($this->select($sql)); }
		throw new \LogicException('Unexpected planning scalar query: ' . $sql);
	}

	public function get_row(string $sql, mixed $output): ?array {
		$this->observe($sql);
		return $this->select($sql)[0] ?? null;
	}

	public function get_results(string $sql, mixed $output): array {
		$this->observe($sql);
		if (preg_match('/SHOW (COLUMNS|INDEX) FROM `([^`]+)`/', $sql, $m)) {
			$ddl = $this->ddl[$this->name($m[2])] ?? '';
			if ($m[1] === 'COLUMNS') {
				preg_match_all('/(?:\(|, )(\w+) ((?:bigint|tinyint) unsigned|varchar\(\d+\)|char\(\d+\)|text|date(?:time)?) NOT NULL( AUTO_INCREMENT)?/', $ddl, $columns, PREG_SET_ORDER);
				return array_map(static fn(array $c): array => ['Field' => $c[1], 'Type' => $c[2], 'Null' => 'NO', 'Extra' => isset($c[3]) ? 'auto_increment' : ''], $columns);
			}
			$rows = [];
			preg_match_all('/(PRIMARY KEY|UNIQUE KEY \w+|KEY \w+) \(([^)]+)\)/', $ddl, $indexes, PREG_SET_ORDER);
			foreach ($indexes as $index) {
				$key = $index[1] === 'PRIMARY KEY' ? 'PRIMARY' : substr($index[1], strrpos($index[1], ' ') + 1);
				foreach (explode(',', $index[2]) as $pos => $field) { $rows[] = ['Key_name' => $key, 'Column_name' => $field, 'Seq_in_index' => $pos + 1, 'Non_unique' => str_starts_with($index[1], 'KEY ') ? 1 : 0, 'Sub_part' => null]; }
			}
			return $this->validIndexes ? $rows : [];
		}
		if (str_contains($sql, 'GROUP BY semester_id')) {
			$counts = array_count_values(array_filter(array_column($this->data['events'], 'semester_id')));
			return array_map(static fn(int $id, int $total): array => ['semester_id' => (string) $id, 'total' => (string) $total], array_keys($counts), $counts);
		}
		return $this->select($sql);
	}

	private function select(string $sql): array {
		if (!preg_match('/FROM (\w+)(?: e)?/', $sql, $m)) { throw new \LogicException('Unexpected planning select: ' . $sql); }
		$name = $this->name($m[1]);
		$rows = array_values($this->data[$name]);
		$rows = array_filter($rows, function (array $row) use ($sql, $name): bool {
			foreach (['id', 'calendar_id', 'semester_id'] as $column) {
				if (preg_match('/(?<![\w.])(?:e\.)?' . $column . ' = (\d+)/', $sql, $m) && (int) $row[$column] !== (int) $m[1]) { return false; }
			}
			if (str_contains($sql, 'INNER JOIN') && !isset($this->data['calendars'][$row['calendar_id']])) { return false; }
			if (str_contains($sql, "visibility = 'public'") && ($name === 'events' ? $this->data['calendars'][$row['calendar_id']]['visibility'] : $row['visibility']) !== 'public') { return false; }
			if (str_contains($sql, "status IN ('published','cancelled')") && !in_array($row['status'], ['published', 'cancelled'], true)) { return false; }
			if (preg_match('/e.starts_at < \'([^\']+)\'.*?e.ends_at > \'([^\']+)\'.*?e.ends_at > \'([^\']+)\'/', $sql, $m)) {
				if ($row['starts_at'] >= $m[1] || $row['ends_at'] <= ($row['all_day'] ? $m[2] : $m[3])) { return false; }
			}
			if (preg_match('/\(starts_at < \'([^\']+)\' OR \(all_day = 1 AND ends_at > \'([^\']+)\'\) OR \(all_day = 0 AND ends_at > \'([^\']+)\'\)\)/', $sql, $m)) {
				return $row['starts_at'] < $m[1] || $row['ends_at'] > ($row['all_day'] ? $m[2] : $m[3]);
			}
			return true;
		});
		usort($rows, static fn(array $a, array $b): int => [$a['starts_at'] ?? $a['start_date'] ?? '', $a['id']] <=> [$b['starts_at'] ?? $b['start_date'] ?? '', $b['id']]);
		if (preg_match('/LIMIT (\d+)(?: OFFSET (\d+))?/', $sql, $m)) { $rows = array_slice($rows, (int) ($m[2] ?? 0), (int) $m[1]); }
		return array_values($rows);
	}

	public function query(string $sql): int|false {
		$this->observe($sql);
		if (!$this->suppressed) { throw new \LogicException('Planning SQL must suppress database errors.'); }
		if ($this->failOn !== null && str_contains($sql, $this->failOn)) { $this->last_error = 'synthetic private SQL failure'; return false; }
		if (str_starts_with($sql, 'CREATE TABLE')) {
			if ($this->locks !== [] && count(array_filter(array_keys($this->locks), static fn(string $key): bool => str_contains($key, '_edit_'))) > 0) { throw new \LogicException('DDL inside mutation lock.'); }
			preg_match('/CREATE TABLE IF NOT EXISTS `([^`]+)`/', $sql, $m); $this->ddl[$this->name($m[1])] = $sql; return 0;
		}
		if ($sql === 'START TRANSACTION') { $this->snapshot = $this->data; return 0; }
		if ($sql === 'ROLLBACK' || ($sql === 'COMMIT' && $this->loseCommit)) { if ($this->snapshot !== null) { $this->data = $this->snapshot; $this->snapshot = null; } return 0; }
		if ($sql === 'COMMIT') {
			$this->snapshot = null;
			if ($this->afterCommit !== null) { $callback = $this->afterCommit; $this->afterCommit = null; $callback(); }
			return 0;
		}
		if (!preg_match('/CONNECTION_ID\(\) = (\d+) AND IS_USED_LOCK\(\'([^\']+)\'\) = (\d+)/', $sql, $guard)) { throw new \LogicException('Unguarded planning mutation.'); }
		if ((int) $guard[1] !== $this->connectionId || ($this->locks[$guard[2]] ?? 0) !== (int) $guard[3]) { return 0; }
		if (preg_match('/INSERT INTO (\w+) \(([^)]+)\) SELECT (.*?) WHERE CONNECTION_ID/s', $sql, $m)) {
			$name = $this->name($m[1]);
			preg_match_all('/\'((?:[^\']|\'\')*)\'|[0-9]+/', $m[3], $tokens, PREG_SET_ORDER);
			$values = array_map(static fn(array $v): int|string => str_starts_with($v[0], "'") ? str_replace("''", "'", $v[1]) : (int) $v[0], $tokens);
			$this->insert_id = $this->nextIds[$name] = ($this->nextIds[$name] ?? 0) + 1;
			$this->data[$name][$this->insert_id] = ['id' => $this->insert_id] + array_combine(explode(',', $m[2]), $values);
			$this->written(); return 1;
		}
		if (preg_match('/UPDATE (\w+) SET (.*?) WHERE id = (\d+) AND revision = (\d+)/s', $sql, $m)) {
			$name = $this->name($m[1]); $id = (int) $m[3];
			if (!isset($this->data[$name][$id]) || $this->data[$name][$id]['revision'] !== (int) $m[4]) { return 0; }
			preg_match_all('/(\w+) = (\'(?:[^\']|\'\')*\'|[0-9]+)/s', $m[2], $sets, PREG_SET_ORDER);
			foreach ($sets as $set) { $this->data[$name][$id][$set[1]] = str_starts_with($set[2], "'") ? str_replace("''", "'", substr($set[2], 1, -1)) : (int) $set[2]; }
			$this->written();
			return 1;
		}
		if (preg_match('/DELETE FROM (\w+) WHERE (.*?) AND CONNECTION_ID/s', $sql, $m)) {
			$name = $this->name($m[1]);
			preg_match_all('/(?<!\w)(\w+) = (\d+)/', $m[2], $conditions, PREG_SET_ORDER);
			$deleted = 0;
			foreach ($this->data[$name] as $id => $row) {
				foreach ($conditions as $condition) { if ((int) $row[$condition[1]] !== (int) $condition[2]) { continue 2; } }
				unset($this->data[$name][$id]); ++$deleted;
			}
			$this->written();
			return $deleted;
		}
		throw new \LogicException('Unexpected planning mutation: ' . $sql);
	}

	private function written(): void {
		if ($this->afterWrite !== null) { $callback = $this->afterWrite; $this->afterWrite = null; $callback(); }
	}
}

