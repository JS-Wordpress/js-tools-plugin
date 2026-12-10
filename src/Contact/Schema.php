<?php

declare(strict_types=1);

namespace JSTools\Contact;

/** Independent of the Team schema and deliberately fail-closed on incompatible tables. */
final class Schema {
	public const VERSION = 1;
	private ?bool $ready = null;

	public function __construct(private readonly \wpdb $db) {}

	public function table(string $name): string {
		if (!in_array($name, ['messages', 'recipients', 'limits'], true)) {
			throw new \InvalidArgumentException('Unknown contact table.');
		}
		return $this->db->prefix . 'js_tools_contact_' . $name;
	}

	public function ensure(): bool {
		if ($this->ready !== null) {
			return $this->ready;
		}
		$this->ready = false;
		$lock = 'js_contact_schema_' . substr(hash('sha256', $this->table('messages')), 0, 40);
		if ((string) $this->db->get_var($this->db->prepare('SELECT GET_LOCK(%s, 5)', $lock)) !== '1') {
			return false;
		}
		try {
			$version = (int) get_option('js_tools_contact_schema_version', 0);
			if ($version > self::VERSION) {
				return false;
			}
			if ($version < self::VERSION) {
				$collation = $this->db->get_charset_collate();
				$definitions = [
					'messages' => "id bigint unsigned NOT NULL AUTO_INCREMENT, submission_key char(36) NOT NULL, payload_hash char(64) NOT NULL, sender_name varchar(200) NOT NULL, sender_email varchar(254) NOT NULL, message text NOT NULL, created_at datetime NOT NULL, PRIMARY KEY (id), UNIQUE KEY submission_key (submission_key)",
					'recipients' => "message_id bigint unsigned NOT NULL, user_id bigint unsigned NOT NULL, status varchar(12) NOT NULL DEFAULT 'unread', revision bigint unsigned NOT NULL DEFAULT 1, PRIMARY KEY (message_id,user_id), KEY recipient_status (user_id,status,message_id)",
					'limits' => 'bucket char(64) NOT NULL, hits int unsigned NOT NULL, window_start bigint unsigned NOT NULL, PRIMARY KEY (bucket)',
				];
				foreach ($definitions as $name => $definition) {
					$table = $this->table($name);
					if ($this->db->query("CREATE TABLE IF NOT EXISTS `{$table}` ({$definition}) ENGINE=InnoDB {$collation}") === false) {
						return false;
					}
				}
			}
			if (!$this->verify()) {
				return false;
			}
			if ($version !== self::VERSION) {
				update_option('js_tools_contact_schema_version', self::VERSION, false);
				if ((int) get_option('js_tools_contact_schema_version') !== self::VERSION) {
					return false;
				}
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
		$definitions = [
			'messages' => ['id' => 'bigint unsigned', 'submission_key' => 'char(36)', 'payload_hash' => 'char(64)', 'sender_name' => 'varchar(200)', 'sender_email' => 'varchar(254)', 'message' => 'text', 'created_at' => 'datetime'],
			'recipients' => ['message_id' => 'bigint unsigned', 'user_id' => 'bigint unsigned', 'status' => 'varchar(12)', 'revision' => 'bigint unsigned'],
			'limits' => ['bucket' => 'char(64)', 'hits' => 'int unsigned', 'window_start' => 'bigint unsigned'],
		];
		$indexes = [
			'messages' => ['PRIMARY' => [0, ['id']], 'submission_key' => [0, ['submission_key']]],
			'recipients' => ['PRIMARY' => [0, ['message_id', 'user_id']], 'recipient_status' => [1, ['user_id', 'status', 'message_id']]],
			'limits' => ['PRIMARY' => [0, ['bucket']]],
		];
		foreach ($definitions as $name => $expected) {
			$table = $this->table($name);
			$engine = $this->db->get_var($this->db->prepare('SELECT ENGINE FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = %s', $table));
			if (strtolower((string) $engine) !== 'innodb') {
				return false;
			}
			$columns = $this->rows("SHOW COLUMNS FROM `{$table}`");
			if ($columns === null) {
				return false;
			}
			foreach ($columns as $column) {
				$field = $column['Field'];
				$type = preg_replace('/\b(bigint|int)\(\d+\)/', '$1', strtolower($column['Type']));
				if (isset($expected[$field]) && $type === $expected[$field] && $column['Null'] === 'NO') {
					if (($field === 'id' && !str_contains($column['Extra'], 'auto_increment'))
						|| ($field === 'status' && $column['Default'] !== 'unread')
						|| ($field === 'revision' && (string) $column['Default'] !== '1')) {
						return false;
					}
					unset($expected[$field]);
				}
			}
			$rows = $this->rows("SHOW INDEX FROM `{$table}`");
			if ($expected !== [] || $rows === null) {
				return false;
			}
			foreach ($indexes[$name] as $key => [$nonUnique, $fields]) {
				$found = array_values(array_filter($rows, static fn(array $row): bool => $row['Key_name'] === $key));
				usort($found, static fn(array $a, array $b): int => (int) $a['Seq_in_index'] <=> (int) $b['Seq_in_index']);
				if (count($found) !== count($fields)) {
					return false;
				}
				foreach ($found as $position => $row) {
					if ($row['Column_name'] !== $fields[$position] || (int) $row['Non_unique'] !== $nonUnique || (int) $row['Seq_in_index'] !== $position + 1 || $row['Sub_part'] !== null) {
						return false;
					}
				}
			}
		}
		return true;
	}
}
