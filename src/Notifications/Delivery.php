<?php

declare(strict_types=1);

namespace JSTools\Notifications;

use JSTools\Assets;
use JSTools\Contact\Failure;
use JSTools\Contact\Settings;
use JSTools\Workspace;

/** Durable work only in stage(); irreversible transports run only from cron. */
final class Delivery {
	private const HOOK = 'js_tools_notification_delivery';
	private const MAX_ATTEMPTS = 5;
	private bool $ready = false;

	public function __construct(private readonly \wpdb $db, private readonly Schema $schema) {}

	public function ensureReady(): void {
		if (!$this->schema->ensure()) {
			throw Failure::storage();
		}
		$this->ready = true;
	}

	public function register(): void {
		add_filter('cron_schedules', static function (array $schedules): array {
			$schedules['js_tools_minute'] = ['interval' => 60, 'display' => 'JS Tools notification queue'];
			return $schedules;
		});
		add_action(self::HOOK, [$this, 'dispatch']);
		if (!wp_next_scheduled(self::HOOK)) {
			wp_schedule_event(time() + 60, 'js_tools_minute', self::HOOK);
		}
	}

	/** Forms owns START/COMMIT/ROLLBACK and has already ensured all schemas. @param list<int> $recipientIds @param list<string> $channels */
	public function stage(int $submissionId, string $outputId, array $recipientIds, array $channels, int $connectionId): void {
		if (!$this->ready || $submissionId < 1 || $connectionId < 1 || preg_match('/\A[a-z][a-z0-9_]{0,39}\z/', $outputId) !== 1 || !array_is_list($recipientIds) || count($recipientIds) < 1 || count($recipientIds) > 20 || count(array_unique($recipientIds)) !== count($recipientIds)
			|| !array_is_list($channels) || $channels === [] || count($channels) > 2 || count(array_unique($channels)) !== count($channels) || array_diff($channels, ['email', 'pwa']) !== []) {
			throw Failure::storage();
		}
		foreach ($recipientIds as $id) {
			if (!is_int($id) || $id < 1) {
				throw Failure::storage();
			}
		}
		$previous = $this->db->suppress_errors();
		try {
			$this->connection($connectionId);
			$table = $this->schema->table('deliveries');
			$devices = $this->schema->table('subscriptions');
			foreach ($recipientIds as $userId) {
				foreach ($channels as $channel) {
					if ($channel === 'email') {
						$this->write($this->db->prepare("INSERT INTO {$table} (submission_id,output_id,user_id,channel,subscription_id,status,attempts,available_at,claimed_at,claim_token,created_at) SELECT %d,%s,%d,'email',0,'queued',0,UTC_TIMESTAMP(),UTC_TIMESTAMP(),'',UTC_TIMESTAMP() WHERE CONNECTION_ID() = %d", $submissionId, $outputId, $userId, $connectionId), true);
					} else {
						$rows = $this->rows($this->db->prepare("SELECT id FROM {$devices} WHERE user_id = %d ORDER BY id LIMIT 10", $userId));
						foreach ($rows as $row) {
							$written = $this->db->query($this->db->prepare("INSERT INTO {$table} (submission_id,output_id,user_id,channel,subscription_id,status,attempts,available_at,claimed_at,claim_token,created_at) SELECT %d,%s,%d,'pwa',id,'queued',0,UTC_TIMESTAMP(),UTC_TIMESTAMP(),'',UTC_TIMESTAMP() FROM {$devices} WHERE id = %d AND user_id = %d AND CONNECTION_ID() = %d", $submissionId, $outputId, $userId, (int) $row['id'], $userId, $connectionId));
							// Device deletion between the read and INSERT is an explicit opt-out.
							if ($written === false) {
								throw Failure::storage();
							}
						}
					}
				}
			}
			$this->connection($connectionId);
		} finally {
			$this->db->suppress_errors($previous);
		}
	}

	/** At most ten jobs per tick. No worker ever replays an abandoned sending claim. */
	public function dispatch(): void {
		$previous = $this->db->suppress_errors();
		try {
			$this->ensureReady();
			$table = $this->schema->table('deliveries');
			$this->write("UPDATE {$table} SET status = 'uncertain' WHERE status = 'sending' AND claimed_at < UTC_TIMESTAMP() - INTERVAL 15 MINUTE ORDER BY id LIMIT 20");
			$candidates = $this->rows("SELECT id FROM {$table} WHERE status = 'queued' AND attempts < 5 AND available_at <= UTC_TIMESTAMP() ORDER BY available_at,id LIMIT 10");
			foreach ($candidates as $candidate) {
				$id = (int) $candidate['id'];
				$token = bin2hex(random_bytes(32));
				$claimed = $this->db->query($this->db->prepare("UPDATE {$table} SET status = 'sending',attempts = attempts + 1,claim_token = %s,claimed_at = UTC_TIMESTAMP() WHERE id = %d AND status = 'queued' AND attempts < 5 AND available_at <= UTC_TIMESTAMP()", $token, $id));
				if ($claimed === false) {
					throw Failure::storage();
				}
				if ($claimed !== 1) {
					continue;
				}
				$jobs = $this->rows($this->db->prepare("SELECT * FROM {$table} WHERE id = %d AND claim_token = %s AND status = 'sending' LIMIT 1", $id, $token));
				if (count($jobs) !== 1) {
					continue;
				}
				$job = $jobs[0];
				try {
					$outcome = $this->send($job);
				} catch (\Throwable) {
					// A transport/plugin may throw after accepting. Never guess that nothing was sent.
					$outcome = 'uncertain';
				}
				$attempt = (int) $job['attempts'];
				$status = $outcome === 'retry' ? ($attempt < self::MAX_ATTEMPTS ? 'queued' : 'failed') : $outcome;
				$delay = min(3600, 60 * (2 ** min($attempt, self::MAX_ATTEMPTS)));
				$this->write($this->db->prepare("UPDATE {$table} SET status = %s,available_at = DATE_ADD(UTC_TIMESTAMP(), INTERVAL %d SECOND) WHERE id = %d AND claim_token = %s AND status = 'sending'", $status, $delay, $id, $token));
			}
		} catch (\Throwable) {
			// Next cron tick can retry unclaimed rows. SQL/provider exceptions may contain PII.
			// Claimed rows intentionally remain sending until marked uncertain by stale recovery.
		} finally {
			$this->db->suppress_errors($previous);
		}
	}

	/** @param array<string,mixed> $job */
	private function send(array $job): string {
		$userId = (int) $job['user_id'];
		if ($this->freshMember($userId) === null) {
			return 'skipped';
		}
		if ($job['channel'] === 'email') {
			$content = $this->email((int) $job['submission_id']);
			$user = $this->freshMember($userId);
			if ($user === null) {
				return 'skipped';
			}
			if (!is_email($user->user_email) || preg_match('/[\r\n]/', $user->user_email)) {
				return 'failed';
			}
			// Plugins can return false after remote acceptance; replay could duplicate mail.
			return wp_mail($user->user_email, __('New form submission', 'js-tools'), $content, ['Content-Type: text/plain; charset=UTF-8']) ? 'accepted' : 'uncertain';
		}
		if ($job['channel'] !== 'pwa') {
			return 'failed';
		}
		$table = $this->schema->table('subscriptions');
		$rows = $this->rows($this->db->prepare("SELECT * FROM {$table} WHERE id = %d AND user_id = %d LIMIT 1", (int) $job['subscription_id'], $userId));
		if ($rows === []) {
			return 'skipped';
		}
		$device = $rows[0];
		try {
			Endpoint::keys(['p256dh' => $device['p256dh'], 'auth' => $device['auth']]);
			$destination = Endpoint::destination($device['endpoint']);
		} catch (\InvalidArgumentException) {
			return 'failed';
		} catch (\RuntimeException) {
			return 'retry';
		}
		$keys = (new Vapid($this->db))->read();
		if ($keys === null) {
			return 'failed';
		}
		$payload = json_encode(['title' => 'JS Tools', 'body' => __('There is a new message in your inbox.', 'js-tools'), 'url' => $this->inboxUrl()], JSON_THROW_ON_ERROR);
		if ($this->freshMember($userId) === null) {
			return 'skipped';
		}
		// Recheck opt-out immediately before transport, not only at claim time.
		if ($this->rows($this->db->prepare("SELECT id FROM {$table} WHERE id = %d AND user_id = %d LIMIT 1", (int) $device['id'], $userId)) === []) {
			return 'skipped';
		}
		$outcome = Push::send($device, $keys, $payload, Push::client($destination));
		if ($outcome === 'expired') {
			$this->write($this->db->prepare("DELETE FROM {$table} WHERE id = %d AND user_id = %d AND endpoint_hash = %s AND p256dh = %s AND auth = %s", (int) $device['id'], $userId, $device['endpoint_hash'], $device['p256dh'], $device['auth']));
			return 'failed';
		}
		return $outcome;
	}

	/**
	 * Authority reads evict caches and must not be memoized between dispatch checks.
	 * @phpstan-impure
	 */
	private function freshMember(int $userId): ?\WP_User {
		return Settings::member($userId);
	}

	private function inboxUrl(): string {
		return (new Workspace(new Assets()))->url() . 'inbox';
	}

	/** Render only the immutable version + canonical submission answers, never the mutable form. */
	private function email(int $submissionId): string {
		$submissions = $this->db->prefix . 'js_tools_form_submissions';
		$versions = $this->db->prefix . 'js_tools_form_versions';
		$rows = $this->rows($this->db->prepare("SELECT s.answers_json,v.definition_json FROM {$submissions} s INNER JOIN {$versions} v ON v.id = s.version_id AND v.form_id = s.form_id WHERE s.id = %d LIMIT 1", $submissionId));
		if (count($rows) !== 1) {
			throw Failure::storage();
		}
		$answers = json_decode($rows[0]['answers_json'], true, 32, JSON_THROW_ON_ERROR);
		$definition = json_decode($rows[0]['definition_json'], true, 32, JSON_THROW_ON_ERROR);
		if (!is_array($answers) || !is_array($definition) || !isset($definition['title'], $definition['fields']) || !is_string($definition['title']) || !is_array($definition['fields']) || count($definition['fields']) > 20) {
			throw Failure::storage();
		}
		$lines = [$definition['title'], ''];
		foreach ($definition['fields'] as $field) {
			if (!is_array($field) || !isset($field['id'], $field['label']) || !is_string($field['id']) || !is_string($field['label'])) {
				throw Failure::storage();
			}
			$value = $answers[$field['id']] ?? '';
			if (!is_string($value) && !is_bool($value)) {
				throw Failure::storage();
			}
			$lines[] = $field['label'] . ': ' . (is_bool($value) ? ($value ? 'Yes' : 'No') : $value);
		}
		return implode("\n", $lines);
	}

	private function connection(int $id): void {
		if ((int) $this->db->get_var('SELECT CONNECTION_ID()') !== $id || $this->db->last_error !== '') {
			throw Failure::storage();
		}
	}

	/** @return list<array<string,mixed>> */
	private function rows(string $sql): array {
		$rows = $this->db->get_results($sql, ARRAY_A);
		if (!is_array($rows) || $this->db->last_error !== '') {
			throw Failure::storage();
		}
		return $rows;
	}

	private function write(string $sql, bool $exactlyOne = false): void {
		$result = $this->db->query($sql);
		if ($result === false || ($exactlyOne && $result !== 1)) {
			throw Failure::storage();
		}
	}
}
