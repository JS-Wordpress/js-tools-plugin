<?php

declare(strict_types=1);

namespace JSTools\Contact;

/** Contact-only boundary doubles: no changes to the shared Team/native doubles. */
function __(string $text, string $domain): string { return $text; }
function sanitize_text_field(string $text): string { return trim(strip_tags($text)); }
function wp_json_encode(mixed $value): string|false { return json_encode($value); }
function is_email(string $email): string|false { return filter_var($email, FILTER_VALIDATE_EMAIL) === false ? false : $email; }
function sanitize_textarea_field(string $text): string { return strip_tags($text); }
function wp_salt(string $scheme): string { return 'synthetic-contact-test-salt'; }
function get_option(string $name, mixed $default = false): mixed { return \TestState::$options[$name] ?? $default; }
function update_option(string $name, mixed $value, bool $autoload = false): bool { \TestState::$options[$name] = $value; return true; }
function maybe_serialize(mixed $value): string { return serialize($value); }
function maybe_unserialize(string $value): mixed { return unserialize($value, ['allowed_classes' => false]); }
function get_userdata(int $id): object|false { return \JSTools\Team\get_userdata($id); }
function get_current_user_id(): int { return \TestState::$currentUser; }
function wp_cache_delete(int|string $key, string $group): bool {
	if ($group === 'user_meta' && \TestState::$userMetaCache !== null) { unset(\TestState::$userMetaCache[$key]); }
	return true;
}
function wp_cache_get(string $key, string $group): mixed { return false; }
function wp_cache_set(string $key, mixed $value, string $group): bool { return true; }
function register_rest_route(string $namespace, string $route, array $args): void { \TestState::$restRoutes[$namespace . $route] = $args; }

/** Models only contact SQL/state transitions. It does not prove real InnoDB contention. */
final class ContactDatabase extends \wpdb {
	public string $options = 'test_only_options';
	public int $insert_id = 0;
	public int $connectionId = 1;
	public int $reconnectAtAssignment = 0;
	private int $assignmentWrites = 0;
	public array $messages = [];
	public array $assignments = [];
	public array $limits = [];
	public array $sql = [];
	public ?array $configuration = null;
	public ?string $failOn = null;
	public ?\Closure $onLock = null;
	public ?\Closure $afterRollback = null;
	public bool $suppressed = false;
	public string $engine = 'InnoDB';
	public bool $validContactIndex = true;
	public ?array $snapshot = null;

	public function suppress_errors(bool $suppress = true): bool {
		$previous = $this->suppressed;
		$this->suppressed = $suppress;
		return $previous;
	}

	public function esc_like(string $value): string { return addcslashes($value, '_%\\'); }

	public function get_var(string $sql): mixed {
		$this->sql[] = $sql;
		$this->last_error = '';
		if (str_contains($sql, 'GET_LOCK')) {
			if ($this->onLock !== null) { $callback = $this->onLock; $this->onLock = null; $callback(); }
			return $this->lockAvailable ? 1 : 0;
		}
		if ($sql === 'SELECT CONNECTION_ID()') { return $this->connectionId; }
		if (str_contains($sql, 'RELEASE_LOCK')) { return 1; }
		if (str_contains($sql, 'information_schema')) { return $this->engine; }
		if (str_contains($sql, 'SELECT option_value')) { return $this->configuration === null ? null : serialize($this->configuration); }
		if (preg_match("/submission_key = '([^']+)'/", $sql, $match)) {
			foreach ($this->messages as $row) { if ($row['submission_key'] === $match[1]) { return $row['payload_hash']; } }
			return null;
		}
		if (str_contains($sql, 'COUNT(*)')) { return count($this->matching($sql)); }
		throw new \LogicException('Unsupported contact scalar query: ' . $sql);
	}

	public function get_results(string $sql, mixed $output): array {
		$this->sql[] = $sql;
		$this->last_error = '';
		$name = str_contains($sql, '_messages') ? 'messages' : (str_contains($sql, '_recipients') ? 'recipients' : 'limits');
		if (str_starts_with($sql, 'SHOW COLUMNS')) {
			$fields = [
				'messages' => ['id' => 'bigint unsigned', 'submission_key' => 'char(36)', 'payload_hash' => 'char(64)', 'sender_name' => 'varchar(200)', 'sender_email' => 'varchar(254)', 'message' => 'text', 'created_at' => 'datetime'],
				'recipients' => ['message_id' => 'bigint unsigned', 'user_id' => 'bigint unsigned', 'status' => 'varchar(12)', 'revision' => 'bigint unsigned'],
				'limits' => ['bucket' => 'char(64)', 'hits' => 'int unsigned', 'window_start' => 'bigint unsigned'],
			];
			return $this->validSchema ? array_map(static fn(string $field, string $type): array => ['Field' => $field, 'Type' => $type, 'Null' => 'NO', 'Extra' => $field === 'id' ? 'auto_increment' : '', 'Default' => $field === 'status' ? 'unread' : ($field === 'revision' ? '1' : null)], array_keys($fields[$name]), $fields[$name]) : [];
		}
		if (str_starts_with($sql, 'SHOW INDEX')) {
			$keys = ['messages' => ['PRIMARY' => [0, ['id']], 'submission_key' => [0, ['submission_key']]], 'recipients' => ['PRIMARY' => [0, ['message_id', 'user_id']], 'recipient_status' => [1, ['user_id', 'status', 'message_id']]], 'limits' => ['PRIMARY' => [0, ['bucket']]]];
			$rows = [];
			foreach ($keys[$name] as $key => [$unique, $fields]) {
				foreach ($fields as $position => $field) { $rows[] = ['Key_name' => $key, 'Non_unique' => $unique, 'Column_name' => $field, 'Seq_in_index' => $position + 1, 'Sub_part' => null]; }
			}
			return $this->validContactIndex ? $rows : [];
		}
		return $this->matching($sql);
	}

	private function matching(string $sql): array {
		preg_match('/r.user_id = ([0-9]+)/', $sql, $actor);
		preg_match("/r.status = '([^']+)'/", $sql, $status);
		$rows = [];
		foreach ($this->assignments as $assignment) {
			if ($assignment['user_id'] === (int) $actor[1] && (!isset($status[1]) || $assignment['status'] === $status[1])) {
				$message = $this->messages[$assignment['message_id']];
				$rows[] = $message + ['status' => $assignment['status'], 'revision' => $assignment['revision'], 'preview' => substr($message['message'], 0, 200)];
			}
		}
		return $rows;
	}

	public function get_row(string $sql, mixed $output): ?array {
		$this->sql[] = $sql;
		$this->last_error = '';
		if (preg_match("/WHERE bucket = '([^']+)' FOR UPDATE/", $sql, $match)) { return $this->limits[$match[1]] ?? null; }
		if (preg_match('/WHERE m.id = ([0-9]+) AND r.user_id = ([0-9]+)/', $sql, $match)) {
			$assignment = $this->assignments[$match[1] . ':' . $match[2]] ?? null;
			return $assignment === null ? null : $this->messages[(int) $match[1]] + ['status' => $assignment['status'], 'revision' => $assignment['revision']];
		}
		throw new \LogicException('Unsupported contact row query: ' . $sql);
	}

	public function query(string $sql): int|false {
		$this->sql[] = $sql;
		$this->last_error = '';
		if (str_contains($sql, 'INSERT INTO') && str_contains($sql, '_recipients') && ++$this->assignmentWrites === $this->reconnectAtAssignment) {
			if ($this->snapshot !== null) { [$this->messages, $this->assignments, $this->limits] = $this->snapshot; $this->snapshot = null; }
			++$this->connectionId;
		}
		if (preg_match('/WHERE CONNECTION_ID\(\) = ([0-9]+)/', $sql, $connection) && (int) $connection[1] !== $this->connectionId) { return 0; }
		if ($this->failOn !== null && str_contains($sql, $this->failOn)) { $this->last_error = 'synthetic failure'; return false; }
		if ($sql === 'START TRANSACTION') { $this->snapshot = [$this->messages, $this->assignments, $this->limits]; return 0; }
		if ($sql === 'COMMIT') { $this->snapshot = null; return 0; }
		if ($sql === 'ROLLBACK') {
			if ($this->snapshot !== null) { [$this->messages, $this->assignments, $this->limits] = $this->snapshot; $this->snapshot = null; }
			if ($this->afterRollback !== null) { $callback = $this->afterRollback; $this->afterRollback = null; $callback(); }
			return 0;
		}
		if (str_starts_with($sql, 'CREATE TABLE') || str_starts_with($sql, 'DELETE FROM')) { return 0; }
		if (str_contains($sql, 'INSERT INTO test_only_options')) {
			preg_match("/SELECT 'js_tools_contact_settings', '((?:[^']|'')*)', 'no'/", $sql, $match);
			$this->configuration = unserialize(str_replace("''", "'", $match[1]), ['allowed_classes' => false]);
			return 1;
		}
		if (preg_match("/_limits .*SELECT '([a-f0-9]{64})',0,([0-9]+)/", $sql, $match)) {
			$this->limits[$match[1]] ??= ['hits' => 0, 'window_start' => (int) $match[2]];
			return 1;
		}
		if (preg_match("/UPDATE .*_limits SET hits = (hits \+ 1|1)(?:, window_start = ([0-9]+))? WHERE bucket = '([^']+)'/", $sql, $match)) {
			$row = &$this->limits[$match[3]];
			$row['hits'] = $match[1] === '1' ? 1 : $row['hits'] + 1;
			if ($match[2] !== '') { $row['window_start'] = (int) $match[2]; }
			return 1;
		}
		if (preg_match('/INSERT INTO .*_messages .*SELECT (.*) WHERE CONNECTION_ID\(\) = [0-9]+$/s', $sql, $match)) {
			if (!$this->suppressed) { throw new \LogicException('Private insert must suppress SQL logging.'); }
			preg_match_all("/'((?:[^']|'')*)'/s", $match[1], $values);
			$values = array_map(static fn(string $value): string => str_replace("''", "'", $value), $values[1]);
			foreach ($this->messages as $row) { if ($row['submission_key'] === $values[0]) { return false; } }
			$id = ++$this->insert_id;
			$this->messages[$id] = array_combine(['submission_key', 'payload_hash', 'sender_name', 'sender_email', 'message', 'created_at'], $values) + ['id' => $id];
			return 1;
		}
		if (preg_match("/INSERT INTO .*_recipients .*SELECT ([0-9]+),([0-9]+),'unread',1/", $sql, $match)) {
			$this->assignments[$match[1] . ':' . $match[2]] = ['message_id' => (int) $match[1], 'user_id' => (int) $match[2], 'status' => 'unread', 'revision' => 1];
			return 1;
		}
		if (preg_match("/UPDATE .*_recipients SET status = '([^']+)', revision = revision \+ 1 WHERE message_id = ([0-9]+) AND user_id = ([0-9]+) AND revision = ([0-9]+)/", $sql, $match)) {
			$row = &$this->assignments[$match[2] . ':' . $match[3]];
			if ($row === null || $row['revision'] !== (int) $match[4]) { return 0; }
			$row['status'] = $match[1]; ++$row['revision']; return 1;
		}
		throw new \LogicException('Unsupported contact mutation: ' . $sql);
	}
}

final class ContactRequest extends \WP_REST_Request {
	public ?string $raw = null;
	public function get_body(): string { return $this->raw ?? (string) json_encode($this->body); }
}
