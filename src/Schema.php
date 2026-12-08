<?php

declare(strict_types=1);

namespace JSTools;

final class Schema {
	public const VERSION = 4;
	private ?bool $ready = null;

	public function __construct(private readonly \wpdb $db) {}

	public function table(): string {
		return $this->db->prefix . 'js_tools_profiles';
	}

	public function ensure(): bool {
		if ($this->ready !== null) {
			return $this->ready;
		}
		$this->ready = false;
		$table = $this->table();
		$lock = 'js_tools_' . substr(hash('sha256', $table), 0, 40);
		if ((string) $this->db->get_var($this->db->prepare('SELECT GET_LOCK(%s, 5)', $lock)) !== '1') {
			return false;
		}
		try {
			$version = (int) get_option('js_tools_schema_version', 0);
			if ($version > self::VERSION) {
				return false;
			}
			if ($version < self::VERSION) {
				if (!function_exists('dbDelta')) {
					require_once ABSPATH . 'wp-admin/includes/upgrade.php';
				}
				$collation = $this->db->get_charset_collate();
				dbDelta("CREATE TABLE {$table} (
					user_id bigint(20) unsigned NOT NULL,
					display_name varchar(200) NOT NULL,
					bio text NOT NULL,
					status varchar(20) NOT NULL DEFAULT 'pending',
					revision bigint(20) unsigned NOT NULL DEFAULT 1,
					picture_id bigint(20) unsigned NOT NULL DEFAULT 0,
					team_role varchar(32) DEFAULT NULL,
					picture_style varchar(12) NOT NULL DEFAULT 'circle',
					card_color varchar(64) NOT NULL DEFAULT '',
					PRIMARY KEY  (user_id),
					KEY status (status)
				) {$collation};");
				// Preserve installation failure before successful SHOW queries clear last_error.
				if ($this->db->last_error !== '') {
					return false;
				}
			}
			if (!$this->verify()) {
				return false;
			}
			if ($version !== self::VERSION) {
				update_option('js_tools_schema_version', self::VERSION, false);
				if ((int) get_option('js_tools_schema_version') !== self::VERSION) {
					return false;
				}
			}
			$this->ready = true;
			return true;
		} finally {
			$this->db->get_var($this->db->prepare('SELECT RELEASE_LOCK(%s)', $lock));
		}
	}

	private function verify(): bool {
		$columns = $this->db->get_results('SHOW COLUMNS FROM `' . $this->table() . '`', ARRAY_A);
		if (!is_array($columns) || $this->db->last_error !== '') {
			return false;
		}
		$expected = ['user_id' => 'bigint', 'display_name' => 'varchar(200)', 'bio' => 'text', 'status' => 'varchar(20)', 'revision' => 'bigint', 'picture_id' => 'bigint', 'team_role' => 'varchar(32)', 'picture_style' => 'varchar(12)', 'card_color' => 'varchar(64)'];
		foreach ($columns as $column) {
			$name = $column['Field'];
			if (isset($expected[$name]) && str_starts_with(strtolower($column['Type']), $expected[$name]) && $column['Null'] === ($name === 'team_role' ? 'YES' : 'NO')) {
				unset($expected[$name]);
			}
		}
		$indexes = $this->db->get_results('SHOW INDEX FROM `' . $this->table() . '`', ARRAY_A);
		if (!is_array($indexes)) {
			return false;
		}
		$primary = array_values(array_filter($indexes, static fn(array $index): bool => $index['Key_name'] === 'PRIMARY'));
		$status = array_values(array_filter($indexes, static fn(array $index): bool => $index['Key_name'] === 'status'));
		return $expected === []
			&& count($primary) === 1 && $primary[0]['Column_name'] === 'user_id' && (int) $primary[0]['Non_unique'] === 0
			&& (int) $primary[0]['Seq_in_index'] === 1 && $primary[0]['Sub_part'] === null
			&& count($status) === 1 && $status[0]['Column_name'] === 'status' && (int) $status[0]['Non_unique'] === 1
			&& (int) $status[0]['Seq_in_index'] === 1 && $status[0]['Sub_part'] === null;
	}
}
