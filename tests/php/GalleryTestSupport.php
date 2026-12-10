<?php

declare(strict_types=1);

/** Gallery SQL-boundary double and namespaced WordPress functions. Safe to load in the main
 * PHPUnit process: functions are guarded because sibling gallery tests share the namespace.
 * Models only the SQL shapes Schema/Galleries emit; it is NOT native MySQL/InnoDB evidence.
 */

namespace JSTools\Gallery {
	if (!function_exists(__NAMESPACE__ . '\__')) { function __(string $text, string $domain): string { return $text; } }
	if (!function_exists(__NAMESPACE__ . '\get_option')) { function get_option(string $name, mixed $default = false): mixed { return \TestState::$options[$name] ?? $default; } }
	if (!function_exists(__NAMESPACE__ . '\update_option')) { function update_option(string $name, mixed $value, bool $autoload = false): bool { \TestState::$options[$name] = $value; return true; } }
	if (!function_exists(__NAMESPACE__ . '\register_rest_route')) { function register_rest_route(string $namespace, string $route, array $args): void { \TestState::$restRoutes[$namespace . $route] = $args; } }
	if (!function_exists(__NAMESPACE__ . '\wp_max_upload_size')) { function wp_max_upload_size(): int { return \GalleryServiceState::$maxUpload; } }
	if (!function_exists(__NAMESPACE__ . '\wp_generate_uuid4')) {
		function wp_generate_uuid4(): string { $hex = bin2hex(random_bytes(16)); return substr($hex, 0, 8) . '-' . substr($hex, 8, 4) . '-4' . substr($hex, 13, 3) . '-8' . substr($hex, 17, 3) . '-' . substr($hex, 20); }
	}
	if (!function_exists(__NAMESPACE__ . '\wp_delete_file')) { function wp_delete_file(string $path): void { unlink($path); } }
	if (!function_exists(__NAMESPACE__ . '\current_time')) { function current_time(string $type): string { return \GalleryServiceState::$now; } }
	if (!function_exists(__NAMESPACE__ . '\is_uploaded_file')) { function is_uploaded_file(string $path): bool { return in_array($path, \GalleryServiceState::$uploaded, true); } }

	final class GalleryDatabase extends \wpdb {
		public int $insert_id = 0;
		public int $connectionId = 1;
		/** @var array{galleries:array<int,array<string,mixed>>,photos:array<int,array<string,mixed>>,limits:array<string,array<string,mixed>>} */
		public array $data = ['galleries' => [], 'photos' => [], 'limits' => []];
		public array $sql = [];
		public array $locks = [];
		public array $ddl = [];
		public bool $suppressed = false;
		public bool $loseCommit = false;
		public bool $validIndexes = true;
		public ?string $reconnectOn = null;
		public ?string $failOn = null;
		public ?\Closure $afterLock = null;
		public ?\Closure $afterWrite = null;
		public ?\Closure $afterCommit = null;
		public ?\Closure $tamperDdl = null;
		private ?array $snapshot = null;
		private array $nextIds = ['galleries' => 0, 'photos' => 0];

		public function suppress_errors(bool $suppress = true): bool { $previous = $this->suppressed; $this->suppressed = $suppress; return $previous; }

		/** Literal substitution: password hashes contain `$2y$`, which preg_replace would treat as backreferences. */
		public function prepare(string $query, mixed ...$args): string {
			foreach ($args as $arg) {
				$value = is_int($arg) ? (string) $arg : "'" . str_replace("'", "''", (string) $arg) . "'";
				$query = (string) preg_replace_callback('/%[ds]/', static fn(): string => $value, $query, 1);
			}
			return $query;
		}

		private function name(string $table): string {
			$name = str_replace($this->prefix . 'js_tools_', '', trim($table, '`'));
			return match ($name) { 'gallery_photos' => 'photos', 'gallery_limits' => 'limits', default => $name };
		}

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
				unset($this->locks[$m[2]]);
				return 1;
			}
			if (str_contains($sql, 'information_schema')) { return $this->validSchema ? 'InnoDB' : 'MyISAM'; }
			if (str_starts_with($sql, 'SELECT COUNT(*) FROM')) { return count($this->select($sql)); }
			throw new \LogicException('Unexpected gallery scalar query: ' . $sql);
		}

		public function get_row(string $sql, mixed $output): ?array {
			$this->observe($sql);
			return $this->select($sql)[0] ?? null;
		}

		public function get_results(string $sql, mixed $output): array {
			$this->observe($sql);
			if (preg_match('/SHOW (COLUMNS|INDEX) FROM `([^`]+)`/', $sql, $m)) {
				$ddl = $this->ddl[$this->name($m[2])] ?? '';
				if ($this->tamperDdl !== null) { $ddl = ($this->tamperDdl)($ddl); }
				if ($m[1] === 'COLUMNS') {
					preg_match_all('/(?:\(|, )(\w+) ((?:bigint|int) unsigned|varchar\(\d+\)|char\(\d+\)|date(?:time)?) NOT NULL( AUTO_INCREMENT)?/', $ddl, $columns, PREG_SET_ORDER);
					return array_map(static fn(array $c): array => ['Field' => $c[1], 'Type' => str_replace(' unsigned', '(20) unsigned', $c[2]), 'Null' => 'NO', 'Extra' => isset($c[3]) ? 'auto_increment' : ''], $columns);
				}
				$rows = [];
				preg_match_all('/(PRIMARY KEY|UNIQUE KEY \w+|KEY \w+) \(([^)]+)\)/', $ddl, $indexes, PREG_SET_ORDER);
				foreach ($indexes as $index) {
					$key = $index[1] === 'PRIMARY KEY' ? 'PRIMARY' : substr($index[1], strrpos($index[1], ' ') + 1);
					foreach (explode(',', $index[2]) as $position => $field) { $rows[] = ['Key_name' => $key, 'Column_name' => $field, 'Seq_in_index' => $position + 1, 'Non_unique' => str_starts_with($index[1], 'KEY ') ? 1 : 0, 'Sub_part' => null]; }
				}
				return $this->validIndexes ? $rows : [];
			}
			return $this->select($sql);
		}

		/** @return list<array<string,mixed>> */
		private function select(string $sql): array {
			if (!preg_match('/FROM (\w+) g\b/', $sql, $m) && !preg_match('/FROM (\w+)/', $sql, $m)) { throw new \LogicException('Unexpected gallery select: ' . $sql); }
			$name = $this->name($m[1]);
			$rows = array_values(array_filter($this->data[$name], fn(array $row): bool => $this->matches($row, $sql)));
			if (str_contains($sql, 'AS photo_count')) {
				foreach ($rows as &$row) { $row['photo_count'] = (string) count(array_filter($this->data['photos'], static fn(array $photo): bool => $photo['gallery_id'] === $row['id'])); }
				unset($row);
			}
			if (str_contains($sql, 'AS cover_uuid')) {
				foreach ($rows as &$row) {
					$cover = $this->data['photos'][$row['cover_photo_id'] ?? 0] ?? null;
					$row['cover_uuid'] = $cover !== null && $cover['gallery_id'] === $row['id'] ? $cover['uuid'] : null;
				}
				unset($row);
			}
			usort($rows, static fn(array $a, array $b): int => $name === 'galleries' ? [$b['gallery_date'], $b['id']] <=> [$a['gallery_date'], $a['id']] : [$a['taken_at'], $a['id']] <=> [$b['taken_at'], $b['id']]);
			if (preg_match('/LIMIT (\d+)(?: OFFSET (\d+))?/', $sql, $m)) { $rows = array_slice($rows, (int) ($m[2] ?? 0), (int) $m[1]); }
			// Native wpdb returns strings for every column.
			return array_map(static fn(array $row): array => array_map('strval', $row), $rows);
		}

		/** @param array<string,mixed> $row */
		private function matches(array $row, string $sql): bool {
			foreach (['id', 'gallery_id', 'revision'] as $column) {
				if (preg_match('/(?<![\w.])(?:g\.)?' . $column . ' = (\d+)/', $sql, $m) && $row[$column] !== (int) $m[1]) { return false; }
			}
			if (preg_match('/source_hash = \'([0-9a-f]+)\'/', $sql, $m) && $row['source_hash'] !== $m[1]) { return false; }
			if (preg_match('/(?<![\w.])id IN \(([0-9,]+)\)/', $sql, $m) && !in_array($row['id'], array_map('intval', explode(',', $m[1])), true)) { return false; }
			return !str_contains($sql, "status = 'published'") || $row['status'] === 'published';
		}

		public function query(string $sql): int|false {
			$this->observe($sql);
			if (!$this->suppressed) { throw new \LogicException('Gallery SQL must suppress database errors.'); }
			if ($this->failOn !== null && str_contains($sql, $this->failOn)) { $this->last_error = 'synthetic private SQL failure'; return false; }
			if (str_starts_with($sql, 'CREATE TABLE')) {
				if (array_filter(array_keys($this->locks), static fn(string $key): bool => str_contains($key, '_edit_')) !== []) { throw new \LogicException('DDL inside mutation lock.'); }
				preg_match('/CREATE TABLE IF NOT EXISTS `([^`]+)`/', $sql, $m);
				$this->ddl[$this->name($m[1])] ??= $sql;
				return 0;
			}
			if (preg_match('/^ALTER TABLE `([^`]+)` ADD COLUMN (\w+ bigint unsigned NOT NULL DEFAULT 0)$/', $sql, $m)) {
				$name = $this->name($m[1]);
				$this->ddl[$name] = (string) preg_replace('/, PRIMARY KEY/', ', ' . $m[2] . ', PRIMARY KEY', $this->ddl[$name], 1);
				foreach ($this->data[$name] as &$row) { $row[explode(' ', $m[2])[0]] = 0; }
				unset($row);
				return 0;
			}
			if ($sql === 'START TRANSACTION') { $this->snapshot = $this->data; return 0; }
			if ($sql === 'ROLLBACK' || ($sql === 'COMMIT' && $this->loseCommit)) { if ($this->snapshot !== null) { $this->data = $this->snapshot; $this->snapshot = null; } return 0; }
			if ($sql === 'COMMIT') {
				$this->snapshot = null;
				if ($this->afterCommit !== null) { $callback = $this->afterCommit; $this->afterCommit = null; $callback(); }
				return 0;
			}
			if (!preg_match('/CONNECTION_ID\(\) = (\d+) AND IS_USED_LOCK\(\'([^\']+)\'\) = (\d+)/', $sql, $guard)) { throw new \LogicException('Unguarded gallery mutation: ' . $sql); }
			if ((int) $guard[1] !== $this->connectionId || ($this->locks[$guard[2]] ?? 0) !== (int) $guard[3]) { return 0; }
			if (preg_match('/^INSERT INTO (\w+) \(([^)]+)\) SELECT (.*?) WHERE CONNECTION_ID/s', $sql, $m)) {
				$name = $this->name($m[1]);
				preg_match_all('/\'((?:[^\']|\'\')*)\'|[0-9]+/', $m[3], $tokens, PREG_SET_ORDER);
				$values = array_map(static fn(array $v): int|string => str_starts_with($v[0], "'") ? str_replace("''", "'", $v[1]) : (int) $v[0], $tokens);
				$row = array_combine(explode(',', $m[2]), $values);
				foreach ($this->data[$name] as $existing) {
					if ($name === 'photos' && ($existing['uuid'] === $row['uuid'] || [$existing['gallery_id'], $existing['source_hash']] === [$row['gallery_id'], $row['source_hash']])) {
						$this->last_error = 'Duplicate entry for key gallery_source';
						return false;
					}
				}
				$this->insert_id = ++$this->nextIds[$name];
				$this->data[$name][$this->insert_id] = ['id' => $this->insert_id] + $row;
				$this->written();
				return 1;
			}
			if (preg_match('/^UPDATE (\w+) SET (.*?) WHERE id = (\d+) AND revision = (\d+)/s', $sql, $m)) {
				$name = $this->name($m[1]); $id = (int) $m[3];
				if (!isset($this->data[$name][$id]) || $this->data[$name][$id]['revision'] !== (int) $m[4]) { return 0; }
				preg_match_all('/(\w+) = (\'(?:[^\']|\'\')*\'|[0-9]+)/s', $m[2], $sets, PREG_SET_ORDER);
				foreach ($sets as $set) { $this->data[$name][$id][$set[1]] = str_starts_with($set[2], "'") ? str_replace("''", "'", substr($set[2], 1, -1)) : (int) $set[2]; }
				$this->written();
				return 1;
			}
			if (preg_match('/^DELETE FROM (\w+) WHERE (.*) AND CONNECTION_ID/s', $sql, $m)) {
				$name = $this->name($m[1]);
				$deleted = 0;
				foreach ($this->data[$name] as $id => $row) {
					if ($this->matches($row, $m[2])) { unset($this->data[$name][$id]); ++$deleted; }
				}
				$this->written();
				return $deleted;
			}
			throw new \LogicException('Unexpected gallery mutation: ' . $sql);
		}

		private function written(): void {
			if ($this->afterWrite !== null) { $callback = $this->afterWrite; $this->afterWrite = null; $callback(); }
		}
	}
}

namespace {
	final class GalleryServiceState {
		public static int $maxUpload = 104857600;
		public static string $now = '2026-12-10 12:00:00';
		/** @var list<string> */
		public static array $uploaded = [];
	}
}
