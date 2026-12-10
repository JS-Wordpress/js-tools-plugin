<?php

declare(strict_types=1);

namespace JSTools\Notifications;

/** Notification-local doubles; never a substitute for WordPress/InnoDB/runtime QA. */
function __(string $text, string $domain): string { return $text; }
function get_option(string $name, mixed $default = false): mixed { return \TestState::$options[$name] ?? $default; }
function update_option(string $name, mixed $value, bool $autoload = false): bool { \TestState::$options[$name] = $value; return true; }
function get_current_user_id(): int { return \TestState::$currentUser; }
function wp_cache_delete(string $key, string $group): bool { return true; }
function register_rest_route(string $namespace, string $route, array $args): void { \TestState::$restRoutes[$namespace . $route] = $args; }
function home_url(string $path): string { return 'https://synthetic.invalid' . $path; }
function is_email(string $email): string|false { return filter_var($email, FILTER_VALIDATE_EMAIL) ? $email : false; }
function wp_mail(string $to, string $subject, string $body, array $headers): bool {
	NotificationState::$mail[] = compact('to', 'subject', 'body', 'headers');
	if (NotificationState::$mailThrows) { throw new \RuntimeException('Synthetic ambiguous transport error'); }
	return NotificationState::$mailAccepted;
}
function dns_get_record(string $host, int $type): array|false { return NotificationState::$dns; }

final class NotificationState {
	public static array $mail = [];
	public static bool $mailAccepted = true;
	public static bool $mailThrows = false;
	public static array $dns = [['ip' => '8.8.8.8']];
}

final class NotificationUser extends \WP_User {
	public string $user_email = 'synthetic@example.invalid';
}

final class NotificationRequest extends \WP_REST_Request {
	public function get_body(): string { return (string) json_encode($this->body); }
}

final class NotificationDatabase extends \wpdb {
	public string $options = 'test_only_options';
	public bool $suppressed = false;
	public array $sql = [];
	public array $devices = [];
	public array $jobs = [];
	public ?string $vapid = null;
	public int $connectionId = 7;
	public bool $ownsLock = true;
	public bool $goodIndex = true;
	public string $engine = 'InnoDB';
	public ?string $failOn = null;
	public ?\Closure $onEmailRead = null;
	public bool $stealClaim = false;
	public bool $reconnectOnStage = false;
	public array $source = ['answers_json' => '{"question":"Canonical answer","yes":true}', 'definition_json' => '{"title":"Immutable title","fields":[{"id":"question","label":"Saved label"},{"id":"yes","label":"Consent"}]}'];

	private const COLUMNS = [
		'subscriptions' => ['id' => 'bigint unsigned', 'user_id' => 'bigint unsigned', 'endpoint_hash' => 'char(64)', 'endpoint' => 'varchar(2048)', 'p256dh' => 'varchar(87)', 'auth' => 'varchar(22)', 'created_at' => 'datetime'],
		'deliveries' => ['id' => 'bigint unsigned', 'submission_id' => 'bigint unsigned', 'output_id' => 'varchar(40)', 'user_id' => 'bigint unsigned', 'channel' => 'varchar(8)', 'subscription_id' => 'bigint unsigned', 'status' => 'varchar(12)', 'attempts' => 'int unsigned', 'available_at' => 'datetime', 'claimed_at' => 'datetime', 'claim_token' => 'char(64)', 'created_at' => 'datetime'],
	];
	private const INDEXES = [
		'subscriptions' => ['PRIMARY' => [0, ['id']], 'endpoint_hash' => [0, ['endpoint_hash']], 'owner' => [1, ['user_id', 'id']]],
		'deliveries' => ['PRIMARY' => [0, ['id']], 'job' => [0, ['submission_id', 'output_id', 'user_id', 'channel', 'subscription_id']], 'pending' => [1, ['status', 'available_at', 'id']], 'stale' => [1, ['status', 'claimed_at', 'id']]],
	];

	public function suppress_errors(bool $suppress = true): bool { $old = $this->suppressed; $this->suppressed = $suppress; return $old; }
	private function record(string $sql): bool {
		$this->sql[] = $sql;
		$this->last_error = '';
		if (!$this->suppressed) { throw new \LogicException('Notification SQL must suppress errors.'); }
		if ($this->failOn !== null && str_contains($sql, $this->failOn)) { $this->last_error = 'Synthetic SQL failure'; return false; }
		return true;
	}
	public function get_var(string $sql): mixed {
		if (!$this->record($sql)) { return null; }
		if (str_contains($sql, 'GET_LOCK')) { return $this->lockAvailable ? 1 : 0; }
		if (str_contains($sql, 'RELEASE_LOCK')) { return 1; }
		if (str_contains($sql, 'IS_USED_LOCK')) { return $this->ownsLock ? 1 : 0; }
		if ($sql === 'SELECT CONNECTION_ID()') { return $this->connectionId; }
		if (str_contains($sql, 'information_schema')) { return $this->engine; }
		if (str_contains($sql, 'SELECT option_value')) { return $this->vapid; }
		if (preg_match('/SELECT COUNT\(\*\).*user_id = (\d+)/', $sql, $m)) { return count(array_filter($this->devices, static fn(array $d): bool => $d['user_id'] === (int) $m[1])); }
		throw new \LogicException('Unsupported notification scalar: ' . $sql);
	}
	public function get_results(string $sql, mixed $output): array {
		if (!$this->record($sql)) { return []; }
		$name = str_contains($sql, '_subscriptions') ? 'subscriptions' : 'deliveries';
		if (str_starts_with($sql, 'SHOW COLUMNS')) {
			return array_map(static fn(string $field, string $type): array => ['Field' => $field, 'Type' => $type, 'Null' => 'NO', 'Extra' => $field === 'id' ? 'auto_increment' : ''], array_keys(self::COLUMNS[$name]), self::COLUMNS[$name]);
		}
		if (str_starts_with($sql, 'SHOW INDEX')) {
			$rows = [];
			foreach (self::INDEXES[$name] as $index => [$unique, $fields]) {
				foreach ($fields as $i => $field) { $rows[] = ['Key_name' => $index, 'Column_name' => $field, 'Non_unique' => $this->goodIndex ? $unique : 1, 'Seq_in_index' => $i + 1, 'Sub_part' => null]; }
			}
			return $rows;
		}
		if (str_contains($sql, 'INNER JOIN')) {
			if ($this->onEmailRead !== null) { ($this->onEmailRead)(); }
			return [$this->source];
		}
		$rows = $name === 'subscriptions' ? $this->devices : $this->jobs;
		if (preg_match('/\buser_id = (\d+)/', $sql, $m)) { $rows = array_filter($rows, static fn(array $d): bool => (int) $d['user_id'] === (int) $m[1]); }
		if (preg_match('/\bid = (\d+)/', $sql, $m)) { $rows = array_filter($rows, static fn(array $d): bool => (int) $d['id'] === (int) $m[1]); }
		if (preg_match("/endpoint_hash = '([^']+)'/", $sql, $m)) { $rows = array_filter($rows, static fn(array $d): bool => $d['endpoint_hash'] === $m[1]); }
		if (preg_match("/claim_token = '([^']+)'/", $sql, $m)) { $rows = array_filter($rows, static fn(array $d): bool => $d['claim_token'] === $m[1]); }
		if (str_contains($sql, "status = 'queued'")) { $rows = array_filter($rows, static fn(array $d): bool => $d['status'] === 'queued' && $d['attempts'] < 5 && ($d['delay'] ?? 0) === 0); }
		if (str_contains($sql, "status = 'sending'")) { $rows = array_filter($rows, static fn(array $d): bool => $d['status'] === 'sending'); }
		if (preg_match('/LIMIT (\d+)/', $sql, $m)) { $rows = array_slice($rows, 0, (int) $m[1]); }
		return array_values($rows);
	}
	public function query(string $sql): int|false {
		if (!$this->record($sql)) { return false; }
		if (str_starts_with($sql, 'CREATE TABLE')) { return 0; }
		if (str_starts_with($sql, 'INSERT INTO test_only_options')) {
			if (!$this->ownsLock || $this->vapid !== null) { return 0; }
			preg_match("/SELECT '[^']+','([^']+)'/", $sql, $m); $this->vapid = $m[1]; return 1;
		}
		if (preg_match("/INSERT INTO .*_subscriptions .*SELECT (\d+),'([^']+)','([^']+)','([^']+)','([^']+)'/", $sql, $m)) {
			if (!$this->ownsLock) { return 0; }
			$id = count($this->devices) + 1;
			$this->devices[$id] = ['id' => $id, 'user_id' => (int) $m[1], 'endpoint_hash' => $m[2], 'endpoint' => $m[3], 'p256dh' => $m[4], 'auth' => $m[5], 'created_at' => '2026-01-01 00:00:00']; return 1;
		}
		if (preg_match("/UPDATE .*_subscriptions SET p256dh = '([^']+)',auth = '([^']+)' WHERE id = (\d+) AND user_id = (\d+)/", $sql, $m)) {
			if (!$this->ownsLock || !isset($this->devices[$m[3]]) || $this->devices[$m[3]]['user_id'] !== (int) $m[4]) { return 0; }
			$this->devices[$m[3]]['p256dh'] = $m[1]; $this->devices[$m[3]]['auth'] = $m[2]; return 1;
		}
		if (preg_match('/DELETE FROM .*_subscriptions WHERE id = (\d+) AND user_id = (\d+)/', $sql, $m)) {
			if (!isset($this->devices[$m[1]]) || $this->devices[$m[1]]['user_id'] !== (int) $m[2]) { return 0; }
			unset($this->devices[$m[1]]); return 1;
		}
		if (str_contains($sql, 'INSERT INTO') && str_contains($sql, '_deliveries')) {
			if ($this->reconnectOnStage) { ++$this->connectionId; $this->reconnectOnStage = false; }
			preg_match('/CONNECTION_ID\(\) = (\d+)/', $sql, $guard);
			if ($this->connectionId !== (int) $guard[1]) { return 0; }
			preg_match("/SELECT (\d+),'([^']+)',(\d+),'(email|pwa)',(0|id)/", $sql, $m);
			$device = 0;
			if ($m[4] === 'pwa') { preg_match('/WHERE id = (\d+)/', $sql, $d); $device = (int) $d[1]; }
			$id = count($this->jobs) + 1;
			$this->jobs[$id] = ['id' => $id, 'submission_id' => (int) $m[1], 'output_id' => $m[2], 'user_id' => (int) $m[3], 'channel' => $m[4], 'subscription_id' => $device, 'status' => 'queued', 'attempts' => 0, 'claim_token' => '', 'stale' => false]; return 1;
		}
		if (str_contains($sql, "SET status = 'uncertain' WHERE status = 'sending'")) {
			$count = 0; foreach ($this->jobs as &$job) { if ($job['status'] === 'sending' && $job['stale']) { $job['status'] = 'uncertain'; ++$count; } } unset($job); return $count;
		}
		if (preg_match("/SET status = 'sending',attempts = attempts \+ 1,claim_token = '([^']+)'.*WHERE id = (\d+)/", $sql, $m)) {
			$job = &$this->jobs[$m[2]];
			if ($this->stealClaim) { $job['status'] = 'sending'; return 0; }
			if ($job['status'] !== 'queued' || $job['attempts'] >= 5) { return 0; }
			$job['status'] = 'sending'; ++$job['attempts']; $job['claim_token'] = $m[1]; return 1;
		}
		if (preg_match("/SET status = '([^']+)',available_at = DATE_ADD\(UTC_TIMESTAMP\(\), INTERVAL (\d+) SECOND\) WHERE id = (\d+) AND claim_token = '([^']+)'/", $sql, $m)) {
			$job = &$this->jobs[$m[3]];
			if ($job['status'] !== 'sending' || $job['claim_token'] !== $m[4]) { return 0; }
			$job['status'] = $m[1]; $job['delay'] = (int) $m[2]; return 1;
		}
		throw new \LogicException('Unsupported notification mutation: ' . $sql);
	}
}
