<?php

declare(strict_types=1);

namespace JSTools\Gallery;

/** Independently versioned, additive-only gallery storage; incompatible existing tables fail closed. */
final class Schema {
	public const VERSION = 2;
	private const TABLES = ['galleries' => 'js_tools_galleries', 'photos' => 'js_tools_gallery_photos', 'limits' => 'js_tools_gallery_limits'];
	private ?bool $ready = null;

	public function __construct(private readonly \wpdb $db) {}

	public function table(string $name): string {
		if (!isset(self::TABLES[$name])) { throw new \InvalidArgumentException('Unknown gallery table.'); }
		return $this->db->prefix . self::TABLES[$name];
	}

	/** @return array<string,array<string,string>> */
	private function columns(): array {
		return [
			'galleries' => ['id' => 'bigint unsigned', 'title' => 'varchar(120)', 'gallery_date' => 'date', 'status' => 'varchar(9)', 'password_hash' => 'varchar(255)', 'password_revision' => 'bigint unsigned', 'revision' => 'bigint unsigned', 'created_at' => 'datetime', 'updated_at' => 'datetime', 'cover_photo_id' => 'bigint unsigned'],
			'photos' => ['id' => 'bigint unsigned', 'gallery_id' => 'bigint unsigned', 'uuid' => 'char(36)', 'source_hash' => 'char(64)', 'taken_at' => 'datetime', 'width' => 'int unsigned', 'height' => 'int unsigned', 'thumb_width' => 'int unsigned', 'thumb_height' => 'int unsigned', 'bytes' => 'int unsigned', 'created_at' => 'datetime'],
			'limits' => ['bucket' => 'char(64)', 'hits' => 'int unsigned', 'window_start' => 'bigint unsigned'],
		];
	}

	/** @return array<string,array<string,array{int,list<string>}>> */
	private function indexes(): array {
		return [
			'galleries' => ['PRIMARY' => [0, ['id']], 'status_date' => [1, ['status', 'gallery_date']]],
			'photos' => ['PRIMARY' => [0, ['id']], 'uuid' => [0, ['uuid']], 'gallery_source' => [0, ['gallery_id', 'source_hash']], 'gallery_order' => [1, ['gallery_id', 'taken_at', 'id']]],
			'limits' => ['PRIMARY' => [0, ['bucket']]],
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
		$lock = 'js_gallery_schema_' . substr(hash('sha256', $this->table('galleries')), 0, 40);
		if ((string) $this->db->get_var($this->db->prepare('SELECT GET_LOCK(%s, 5)', $lock)) !== '1') { return false; }
		try {
			$version = (int) get_option('js_tools_gallery_schema_version', 0);
			if ($version > self::VERSION) { return false; }
			if ($version < self::VERSION) {
				foreach ($this->columns() as $name => $columns) {
					$parts = [];
					foreach ($columns as $column => $type) {
						$parts[] = "{$column} {$type} NOT NULL" . ($column === 'id' ? ' AUTO_INCREMENT' : '') . ($column === 'cover_photo_id' ? ' DEFAULT 0' : '');
					}
					foreach ($this->indexes()[$name] as $key => [$nonUnique, $fields]) {
						$parts[] = ($key === 'PRIMARY' ? 'PRIMARY KEY' : ($nonUnique === 0 ? 'UNIQUE KEY ' : 'KEY ') . $key) . ' (' . implode(',', $fields) . ')';
					}
					$table = $this->table($name);
					$definition = implode(', ', $parts);
					$collation = $this->db->get_charset_collate();
					if ($this->db->query("CREATE TABLE IF NOT EXISTS `{$table}` ({$definition}) ENGINE=InnoDB {$collation}") === false) { return false; }
				}
				if (!$this->addCover()) { return false; }
			}
			if (!$this->verify()) { return false; }
			if ($version !== self::VERSION) {
				update_option('js_tools_gallery_schema_version', self::VERSION, false);
				if ((int) get_option('js_tools_gallery_schema_version') !== self::VERSION) { return false; }
			}
			return $this->ready = true;
		} finally {
			$this->db->get_var($this->db->prepare('SELECT RELEASE_LOCK(%s)', $lock));
		}
	}

	/** Version 2: a v1 galleries table gains cover_photo_id (0 = none). Idempotent, so an interrupted
	 * upgrade simply repeats; DEFAULT 0 keeps v1 writers still running during cutover working.
	 */
	private function addCover(): bool {
		$table = $this->table('galleries');
		$columns = $this->rows("SHOW COLUMNS FROM `{$table}`");
		if ($columns === null) { return false; }
		if (in_array('cover_photo_id', array_column($columns, 'Field'), true)) { return true; }
		return $this->db->query("ALTER TABLE `{$table}` ADD COLUMN cover_photo_id bigint unsigned NOT NULL DEFAULT 0") !== false;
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
