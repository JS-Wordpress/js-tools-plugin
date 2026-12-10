<?php

declare(strict_types=1);

namespace JSTools\Forms;

function __(string $text, string $domain): string { return $text; }
function sanitize_text_field(string $text): string { return \JSTools\Contact\sanitize_text_field($text); }
function sanitize_textarea_field(string $text): string { return \JSTools\Contact\sanitize_textarea_field($text); }
function is_email(string $email): string|false { return \JSTools\Contact\is_email($email); }
function get_option(string $name, mixed $default = false): mixed { return \TestState::$options[$name] ?? $default; }
function update_option(string $name, mixed $value, bool $autoload = false): bool { \TestState::$options[$name] = $value; return true; }
function wp_generate_uuid4(): string { $hex = bin2hex(random_bytes(16)); return substr($hex, 0, 8) . '-' . substr($hex, 8, 4) . '-4' . substr($hex, 13, 3) . '-8' . substr($hex, 17, 3) . '-' . substr($hex, 20); }
function register_rest_route(string $namespace, string $route, array $args): void { \TestState::$restRoutes[$namespace . $route] = $args; }

/** SQL-boundary state machine only: not a MySQL engine or concurrency simulator. */
final class FormsDatabase extends \wpdb {
	public int $insert_id = 0;
	public int $connectionId = 1;
	public bool $suppressed = false;
	public array $data = [];
	public array $sql = [];
	public ?array $snapshot = null;
	public ?string $failOn = null;
	public ?string $reconnectOn = null;
	public bool $loseCommit = false;
	public string $engine = 'InnoDB';
	public bool $validIndexes = true;
	private array $nextIds = [];

	public const COLUMNS = [
		'forms' => ['id' => 'bigint unsigned', 'title' => 'varchar(200)', 'enabled' => 'tinyint unsigned', 'revision' => 'bigint unsigned', 'current_version_id' => 'bigint unsigned', 'created_at' => 'datetime', 'updated_at' => 'datetime'],
		'form_versions' => ['id' => 'bigint unsigned', 'form_id' => 'bigint unsigned', 'revision' => 'bigint unsigned', 'definition_json' => 'mediumtext', 'created_at' => 'datetime'],
		'form_submissions' => ['id' => 'bigint unsigned', 'form_id' => 'bigint unsigned', 'version_id' => 'bigint unsigned', 'submission_key' => 'char(36)', 'payload_hash' => 'char(64)', 'answers_json' => 'mediumtext', 'created_at' => 'datetime'],
	];

	public function suppress_errors(bool $suppress = true): bool { $previous = $this->suppressed; $this->suppressed = $suppress; return $previous; }

	private function name(string $table): string { return str_replace($this->prefix . 'js_tools_', '', trim($table, '`')); }

	public function get_var(string $sql): mixed {
		$this->sql[] = $sql;
		$this->last_error = '';
		if ($sql === 'SELECT CONNECTION_ID()') { return $this->connectionId; }
		if (str_contains($sql, 'GET_LOCK')) { return $this->lockAvailable ? 1 : 0; }
		if (str_contains($sql, 'RELEASE_LOCK')) { return 1; }
		if (str_contains($sql, 'information_schema')) { return $this->engine; }
		if (preg_match('/SELECT COUNT\(\*\) FROM (\w+)/', $sql, $match)) { return count($this->data[$this->name($match[1])] ?? []); }
		throw new \LogicException('Unexpected forms scalar query: ' . $sql);
	}

	public function get_row(string $sql, mixed $output): ?array {
		$this->sql[] = $sql;
		$this->last_error = '';
		if (preg_match('/FROM (\w+) .*WHERE submission_key = \'([^\']+)\'/', $sql, $match)) {
			foreach ($this->data[$this->name($match[1])] ?? [] as $row) { if ($row['submission_key'] === $match[2]) { return $row; } }
			return null;
		}
		if (preg_match('/WHERE bucket = \'([^\']+)\' FOR UPDATE/', $sql, $match)) { return $this->data['contact_limits'][$match[1]] ?? null; }
		if (preg_match('/WHERE f.id = (\d+)/', $sql, $match)) { return $this->header((int) $match[1]); }
		if (preg_match('/FROM (\w+) WHERE id = (\d+) AND form_id = (\d+)/', $sql, $match)) {
			$row = $this->data[$this->name($match[1])][(int) $match[2]] ?? null;
			return $row !== null && $row['form_id'] === (int) $match[3] ? $row : null;
		}
		throw new \LogicException('Unexpected forms row query: ' . $sql);
	}

	private function header(int $id): ?array {
		$row = $this->data['forms'][$id] ?? null;
		$version = $row === null ? null : ($this->data['form_versions'][$row['current_version_id']] ?? null);
		return $row !== null && $version !== null && $version['form_id'] === $id && $version['revision'] === $row['revision'] ? $row + ['definition_json' => $version['definition_json']] : null;
	}

	public function get_results(string $sql, mixed $output): array {
		$this->sql[] = $sql;
		$this->last_error = '';
		if (preg_match('/SHOW (COLUMNS|INDEX) FROM `([^`]+)`/', $sql, $match)) {
			$name = $this->name($match[2]);
			if ($match[1] === 'COLUMNS') {
				return $this->validSchema ? array_map(static fn(string $field, string $type): array => ['Field' => $field, 'Type' => $type, 'Null' => 'NO', 'Extra' => $field === 'id' ? 'auto_increment' : ''], array_keys(self::COLUMNS[$name]), self::COLUMNS[$name]) : [];
			}
			$keys = ['PRIMARY' => [0, ['id']]] + match ($name) {
				'form_versions' => ['form_revision' => [0, ['form_id', 'revision']]],
				'form_submissions' => ['submission_key' => [0, ['submission_key']], 'form_created' => [1, ['form_id', 'id']]],
				default => [],
			};
			$rows = [];
			foreach ($keys as $key => [$nonUnique, $fields]) {
				foreach ($fields as $position => $field) { $rows[] = ['Key_name' => $key, 'Column_name' => $field, 'Seq_in_index' => $position + 1, 'Non_unique' => $nonUnique, 'Sub_part' => null]; }
			}
			return $this->validIndexes ? $rows : [];
		}
		if (str_contains($sql, 'notification_subscriptions')) {
			preg_match('/user_id = (\d+)/', $sql, $match);
			return array_values(array_filter($this->data['notification_subscriptions'] ?? [], static fn(array $row): bool => $row['user_id'] === (int) $match[1]));
		}
		if (preg_match('/LIMIT (\d+) OFFSET (\d+)/', $sql, $match)) {
			$rows = [];
			foreach (array_reverse(array_keys($this->data['forms'] ?? [])) as $id) { $rows[] = $this->header($id); }
			return array_slice($rows, (int) $match[2], (int) $match[1]);
		}
		throw new \LogicException('Unexpected forms rows query: ' . $sql);
	}

	public function query(string $sql): int|false {
		$this->sql[] = $sql;
		$this->last_error = '';
		if ($this->reconnectOn !== null && str_contains($sql, $this->reconnectOn)) {
			if ($this->snapshot !== null) { $this->data = $this->snapshot; $this->snapshot = null; }
			++$this->connectionId;
			$this->reconnectOn = null;
		}
		if (preg_match('/CONNECTION_ID\(\) = (\d+)/', $sql, $match) && (int) $match[1] !== $this->connectionId) { return 0; }
		if ($this->failOn !== null && str_contains($sql, $this->failOn)) { $this->last_error = 'synthetic forms failure'; return false; }
		if ($sql === 'START TRANSACTION') { $this->snapshot = $this->data; return 0; }
		if ($sql === 'ROLLBACK' || ($sql === 'COMMIT' && $this->loseCommit)) {
			if ($this->snapshot !== null) { $this->data = $this->snapshot; $this->snapshot = null; }
			return 0;
		}
		if ($sql === 'COMMIT') { $this->snapshot = null; return 0; }
		if (str_starts_with($sql, 'CREATE TABLE') || str_starts_with($sql, 'DELETE FROM')) { return 0; }
		if (preg_match('/INSERT INTO (\w+) \(([^)]+)\) SELECT (.*?) FROM (\w+) WHERE id = (\d+) AND user_id = (\d+) AND CONNECTION_ID\(\) = (\d+)/s', $sql, $device)) {
			$subscription = $this->data[$this->name($device[4])][(int) $device[5]] ?? null;
			if ($subscription === null || $subscription['user_id'] !== (int) $device[6]) { return 0; }
			$sql = 'INSERT INTO ' . $device[1] . ' (' . $device[2] . ') SELECT ' . str_replace(',id,', ',' . $device[5] . ',', $device[3]) . ' WHERE CONNECTION_ID() = ' . $device[7];
		}
		if (preg_match('/INSERT INTO (\w+) \(([^)]+)\) SELECT (.*?) WHERE CONNECTION_ID/s', $sql, $match)) {
			if (!$this->suppressed) { throw new \LogicException('Private SQL must suppress errors.'); }
			$name = $this->name($match[1]);
			preg_match_all('/\'((?:[^\']|\'\')*)\'|UTC_TIMESTAMP\(\)|-?[0-9]+/', $match[3], $tokens, PREG_SET_ORDER);
			$values = array_map(static fn(array $token): int|string => str_starts_with($token[0], "'") ? str_replace("''", "'", $token[1]) : ($token[0] === 'UTC_TIMESTAMP()' ? '2026-12-09 12:00:00' : (int) $token[0]), $tokens);
			$row = array_combine(explode(',', $match[2]), $values);
			if ($name === 'contact_limits') { $this->data[$name][$row['bucket']] ??= $row; return 1; }
			if (isset($row['submission_key'])) {
				foreach ($this->data[$name] ?? [] as $existing) { if ($existing['submission_key'] === $row['submission_key']) { return false; } }
			}
			if ($name === 'contact_recipients') { $this->data[$name][$row['message_id'] . ':' . $row['user_id']] = $row; return 1; }
			$this->insert_id = $this->nextIds[$name] = ($this->nextIds[$name] ?? 0) + 1;
			$this->data[$name][$this->insert_id] = $row + ['id' => $this->insert_id];
			return 1;
		}
		if (preg_match('/UPDATE \w+_contact_limits SET hits = (hits \+ 1|1)(?:, window_start = (\d+))? WHERE bucket = \'([^\']+)\'/', $sql, $match)) {
			$row = &$this->data['contact_limits'][$match[3]];
			$row['hits'] = $match[1] === '1' ? 1 : $row['hits'] + 1;
			if ($match[2] !== '') { $row['window_start'] = (int) $match[2]; }
			return 1;
		}
		if (preg_match('/UPDATE \w+_forms SET (.*?) WHERE id = (\d+) AND revision = (\d+)/s', $sql, $match)) {
			$row = &$this->data['forms'][(int) $match[2]];
			if ($row === null || $row['revision'] !== (int) $match[3]) { return 0; }
			preg_match_all('/(\w+) = (\'(?:[^\']|\'\')*\'|revision \+ 1|[0-9]+)/s', $match[1], $sets, PREG_SET_ORDER);
			foreach ($sets as $set) { $row[$set[1]] = $set[2] === 'revision + 1' ? $row['revision'] + 1 : (str_starts_with($set[2], "'") ? str_replace("''", "'", substr($set[2], 1, -1)) : (int) $set[2]); }
			return 1;
		}
		throw new \LogicException('Unexpected forms mutation: ' . $sql);
	}
}
