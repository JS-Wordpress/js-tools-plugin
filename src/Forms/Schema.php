<?php

declare(strict_types=1);

namespace JSTools\Forms;

/** Independently versioned, additive-only storage; incompatible existing tables fail closed. */
final class Schema {
	public const VERSION = 1;
	private ?bool $ready = null;

	public function __construct(private readonly \wpdb $db) {}

	public function table(string $name): string {
		if (!in_array($name, ['forms', 'versions', 'submissions'], true)) {
			throw new \InvalidArgumentException('Unknown forms table.');
		}
		return $this->db->prefix . ($name === 'forms' ? 'js_tools_forms' : 'js_tools_form_' . $name);
	}

	/** @return array<string,array<string,string>> */
	private function columns(): array {
		return [
			'forms' => ['id' => 'bigint unsigned', 'title' => 'varchar(200)', 'enabled' => 'tinyint unsigned', 'revision' => 'bigint unsigned', 'current_version_id' => 'bigint unsigned', 'created_at' => 'datetime', 'updated_at' => 'datetime'],
			'versions' => ['id' => 'bigint unsigned', 'form_id' => 'bigint unsigned', 'revision' => 'bigint unsigned', 'definition_json' => 'mediumtext', 'created_at' => 'datetime'],
			'submissions' => ['id' => 'bigint unsigned', 'form_id' => 'bigint unsigned', 'version_id' => 'bigint unsigned', 'submission_key' => 'char(36)', 'payload_hash' => 'char(64)', 'answers_json' => 'mediumtext', 'created_at' => 'datetime'],
		];
	}

	/** @return array<string,array<string,array{int,list<string>}>> */
	private function indexes(): array {
		return [
			'forms' => ['PRIMARY' => [0, ['id']]],
			'versions' => ['PRIMARY' => [0, ['id']], 'form_revision' => [0, ['form_id', 'revision']]],
			'submissions' => ['PRIMARY' => [0, ['id']], 'submission_key' => [0, ['submission_key']], 'form_created' => [1, ['form_id', 'id']]],
		];
	}

	public function ensure(): bool {
		if ($this->ready !== null) { return $this->ready; }
		$this->ready = false;
		$lock = 'js_forms_schema_' . substr(hash('sha256', $this->table('forms')), 0, 40);
		if ((string) $this->db->get_var($this->db->prepare('SELECT GET_LOCK(%s, 5)', $lock)) !== '1') { return false; }
		try {
			$version = (int) get_option('js_tools_forms_schema_version', 0);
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
				update_option('js_tools_forms_schema_version', self::VERSION, false);
				if ((int) get_option('js_tools_forms_schema_version') !== self::VERSION) { return false; }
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
