<?php

declare(strict_types=1);

namespace JSTools\Notifications;

final class Schema {
	public const VERSION = 1;
	private bool $ready = false;
	private const COLUMNS = [
		'subscriptions' => ['id' => 'bigint unsigned', 'user_id' => 'bigint unsigned', 'endpoint_hash' => 'char(64)', 'endpoint' => 'varchar(2048)', 'p256dh' => 'varchar(87)', 'auth' => 'varchar(22)', 'created_at' => 'datetime'],
		'deliveries' => ['id' => 'bigint unsigned', 'submission_id' => 'bigint unsigned', 'output_id' => 'varchar(40)', 'user_id' => 'bigint unsigned', 'channel' => 'varchar(8)', 'subscription_id' => 'bigint unsigned', 'status' => 'varchar(12)', 'attempts' => 'int unsigned', 'available_at' => 'datetime', 'claimed_at' => 'datetime', 'claim_token' => 'char(64)', 'created_at' => 'datetime'],
	];
	private const INDEXES = [
		'subscriptions' => ['PRIMARY' => [0, ['id']], 'endpoint_hash' => [0, ['endpoint_hash']], 'owner' => [1, ['user_id', 'id']]],
		'deliveries' => ['PRIMARY' => [0, ['id']], 'job' => [0, ['submission_id', 'output_id', 'user_id', 'channel', 'subscription_id']], 'pending' => [1, ['status', 'available_at', 'id']], 'stale' => [1, ['status', 'claimed_at', 'id']]],
	];

	public function __construct(private readonly \wpdb $db) {}

	public function table(string $name): string {
		if (!isset(self::COLUMNS[$name])) {
			throw new \InvalidArgumentException('Unknown notification table.');
		}
		return $this->db->prefix . 'js_tools_notification_' . $name;
	}

	/** Read-only readiness for GET; never creates tables or updates options. */
	public function isReady(): bool {
		$previous = $this->db->suppress_errors();
		try {
			return (int) get_option('js_tools_notification_schema_version', 0) === self::VERSION && $this->verify();
		} finally {
			$this->db->suppress_errors($previous);
		}
	}

	public function ensure(): bool {
		if ($this->ready) {
			return true;
		}
		$previous = $this->db->suppress_errors();
		$lock = 'js_notification_schema_' . substr(hash('sha256', $this->table('deliveries')), 0, 35);
		try {
			if ((string) $this->db->get_var($this->db->prepare('SELECT GET_LOCK(%s, 5)', $lock)) !== '1') {
				return false;
			}
			try {
				$version = (int) get_option('js_tools_notification_schema_version', 0);
				if ($version > self::VERSION) {
					return false;
				}
				if ($version < self::VERSION) {
					foreach (self::COLUMNS as $name => $columns) {
						$parts = [];
						foreach ($columns as $column => $type) {
							$parts[] = "`{$column}` {$type} NOT NULL" . ($column === 'id' ? ' AUTO_INCREMENT' : '');
						}
						foreach (self::INDEXES[$name] as $index => [$nonUnique, $fields]) {
							$parts[] = ($index === 'PRIMARY' ? 'PRIMARY KEY' : ($nonUnique === 0 ? 'UNIQUE KEY' : 'KEY') . " `{$index}`") . ' (`' . implode('`,`', $fields) . '`)';
						}
						$table = $this->table($name);
						if ($this->db->query("CREATE TABLE IF NOT EXISTS `{$table}` (" . implode(',', $parts) . ') ENGINE=InnoDB ' . $this->db->get_charset_collate()) === false) {
							return false;
						}
					}
				}
				if (!$this->verify() || (string) $this->db->get_var($this->db->prepare('SELECT IS_USED_LOCK(%s) = CONNECTION_ID()', $lock)) !== '1') {
					return false;
				}
				if ($version !== self::VERSION) {
					update_option('js_tools_notification_schema_version', self::VERSION, false);
				}
				return $this->ready = (int) get_option('js_tools_notification_schema_version', 0) === self::VERSION;
			} finally {
				$this->db->get_var($this->db->prepare('SELECT RELEASE_LOCK(%s)', $lock));
			}
		} finally {
			$this->db->suppress_errors($previous);
		}
	}

	/** @return list<array<string,mixed>>|null */
	private function rows(string $sql): ?array {
		$rows = $this->db->get_results($sql, ARRAY_A);
		return is_array($rows) && $this->db->last_error === '' ? $rows : null;
	}

	private function verify(): bool {
		foreach (self::COLUMNS as $name => $expected) {
			$table = $this->table($name);
			$engine = $this->db->get_var($this->db->prepare('SELECT ENGINE FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = %s', $table));
			$columns = $this->rows("SHOW COLUMNS FROM `{$table}`");
			if (strtolower((string) $engine) !== 'innodb' || $columns === null) {
				return false;
			}
			foreach ($columns as $column) {
				$field = $column['Field'];
				$type = preg_replace('/\b(bigint|int)\(\d+\)/', '$1', strtolower($column['Type']));
				if (isset($expected[$field]) && $expected[$field] === $type && $column['Null'] === 'NO' && ($field !== 'id' || str_contains($column['Extra'], 'auto_increment'))) {
					unset($expected[$field]);
				}
			}
			$indexes = $this->rows("SHOW INDEX FROM `{$table}`");
			if ($expected !== [] || $indexes === null) {
				return false;
			}
			foreach (self::INDEXES[$name] as $key => [$nonUnique, $fields]) {
				$found = array_values(array_filter($indexes, static fn(array $row): bool => $row['Key_name'] === $key));
				usort($found, static fn(array $a, array $b): int => (int) $a['Seq_in_index'] <=> (int) $b['Seq_in_index']);
				if (count($found) !== count($fields)) {
					return false;
				}
				foreach ($found as $position => $row) {
					if ($row['Column_name'] !== $fields[$position] || (int) $row['Non_unique'] !== $nonUnique || $row['Sub_part'] !== null) {
						return false;
					}
				}
			}
		}
		return true;
	}
}
