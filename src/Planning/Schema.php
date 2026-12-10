<?php

declare(strict_types=1);

namespace JSTools\Planning;

/** Independently versioned, additive-only storage; incompatible existing tables fail closed. */
final class Schema {
	public const VERSION = 1;
	private ?bool $ready = null;

	public function __construct(private readonly \wpdb $db) {}

	public function table(string $name): string {
		if (!in_array($name, ['calendars', 'semesters', 'events', 'subscriptions'], true)) {
			throw new \InvalidArgumentException('Unknown planning table.');
		}
		return $this->db->prefix . ($name === 'subscriptions' ? 'js_tools_calendar_subscriptions' : 'js_tools_' . $name);
	}

	/** @return array<string,array<string,string>> */
	private function columns(): array {
		return [
			'calendars' => ['id' => 'bigint unsigned', 'title' => 'varchar(100)', 'color' => 'char(7)', 'visibility' => 'varchar(8)', 'revision' => 'bigint unsigned'],
			'semesters' => ['id' => 'bigint unsigned', 'title' => 'varchar(100)', 'start_date' => 'date', 'end_date' => 'date', 'revision' => 'bigint unsigned'],
			'events' => ['id' => 'bigint unsigned', 'calendar_id' => 'bigint unsigned', 'semester_id' => 'bigint unsigned', 'title' => 'varchar(160)', 'description' => 'text', 'location' => 'varchar(300)', 'all_day' => 'tinyint unsigned', 'starts_at' => 'varchar(16)', 'ends_at' => 'varchar(16)', 'timezone' => 'varchar(64)', 'status' => 'varchar(9)', 'revision' => 'bigint unsigned', 'uid' => 'char(36)', 'created_at' => 'datetime', 'updated_at' => 'datetime'],
			'subscriptions' => ['id' => 'bigint unsigned', 'user_id' => 'bigint unsigned', 'calendar_id' => 'bigint unsigned', 'token_hash' => 'char(64)', 'created_at' => 'datetime'],
		];
	}

	/** @return array<string,array<string,array{int,list<string>}>> */
	private function indexes(): array {
		return [
			'calendars' => ['PRIMARY' => [0, ['id']]],
			'semesters' => ['PRIMARY' => [0, ['id']]],
			'events' => ['PRIMARY' => [0, ['id']], 'uid' => [0, ['uid']], 'calendar_interval' => [1, ['calendar_id', 'starts_at', 'ends_at']], 'semester' => [1, ['semester_id']]],
			'subscriptions' => ['PRIMARY' => [0, ['id']], 'owner_calendar' => [0, ['user_id', 'calendar_id']], 'token_hash' => [0, ['token_hash']]],
		];
	}

	public function ensure(): bool {
		$previous = $this->db->suppress_errors(true);
		try { return $this->install(); }
		finally { $this->db->suppress_errors($previous); }
	}

	private function install(): bool {
		if ($this->ready !== null) { return $this->ready; }
		$this->ready = false;
		$lock = 'js_planning_schema_' . substr(hash('sha256', $this->table('calendars')), 0, 40);
		if ((string) $this->db->get_var($this->db->prepare('SELECT GET_LOCK(%s, 5)', $lock)) !== '1') { return false; }
		try {
			$version = (int) get_option('js_tools_planning_schema_version', 0);
			if ($version > self::VERSION) { return false; }
			if ($version < self::VERSION) {
				foreach ($this->columns() as $name => $columns) {
					$parts = [];
					foreach ($columns as $column => $type) {
						$parts[] = "{$column} {$type} NOT NULL" . ($column === 'id' ? ' AUTO_INCREMENT' : '');
					}
					foreach ($this->indexes()[$name] as $key => [$nonUnique, $fields]) {
						$parts[] = ($key === 'PRIMARY' ? 'PRIMARY KEY' : ($nonUnique === 0 ? 'UNIQUE KEY ' : 'KEY ') . $key) . ' (' . implode(',', $fields) . ')';
					}
					$table = $this->table($name);
					$definition = implode(', ', $parts);
					$collation = $this->db->get_charset_collate();
					if ($this->db->query("CREATE TABLE IF NOT EXISTS `{$table}` ({$definition}) ENGINE=InnoDB {$collation}") === false) { return false; }
				}
			}
			if (!$this->verify()) { return false; }
			if ($version !== self::VERSION) {
				update_option('js_tools_planning_schema_version', self::VERSION, false);
				if ((int) get_option('js_tools_planning_schema_version') !== self::VERSION) { return false; }
			}
			return $this->ready = true;
		} finally {
			$this->db->get_var($this->db->prepare('SELECT RELEASE_LOCK(%s)', $lock));
		}
	}

	/** @return list<array<string,mixed>>|null */
	private function rows(string $sql): ?array {
		$rows = $this->db->get_results($sql, ARRAY_A);
		return is_array($rows) && $this->db->last_error === '' ? $rows : null;
	}

	private function verify(): bool {
		foreach ($this->columns() as $name => $expected) {
			$table = $this->table($name);
			$engine = $this->db->get_var($this->db->prepare('SELECT ENGINE FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = %s', $table));
			if ($this->db->last_error !== '' || strtolower((string) $engine) !== 'innodb') { return false; }
			$columns = $this->rows("SHOW COLUMNS FROM `{$table}`");
			if ($columns === null) { return false; }
			foreach ($columns as $column) {
				$field = $column['Field'];
				$type = preg_replace('/\b(bigint|int|tinyint)\(\d+\)/', '$1', strtolower($column['Type']));
				if (isset($expected[$field]) && $type === $expected[$field] && $column['Null'] === 'NO') {
					if ($field === 'id' && !str_contains($column['Extra'], 'auto_increment')) { return false; }
					unset($expected[$field]);
				}
			}
			$indexes = $this->rows("SHOW INDEX FROM `{$table}`");
			if ($expected !== [] || $indexes === null) { return false; }
			foreach ($this->indexes()[$name] as $key => [$nonUnique, $fields]) {
				$found = array_values(array_filter($indexes, static fn(array $row): bool => $row['Key_name'] === $key));
				usort($found, static fn(array $a, array $b): int => (int) $a['Seq_in_index'] <=> (int) $b['Seq_in_index']);
				if (count($found) !== count($fields)) { return false; }
				foreach ($found as $position => $row) {
					if ($row['Column_name'] !== $fields[$position] || (int) $row['Non_unique'] !== $nonUnique || (int) $row['Seq_in_index'] !== $position + 1 || $row['Sub_part'] !== null) { return false; }
				}
			}
		}
		return true;
	}
}
