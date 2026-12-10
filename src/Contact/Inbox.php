<?php

declare(strict_types=1);

namespace JSTools\Contact;

final class Inbox {
	public function __construct(private readonly \wpdb $db, private readonly Schema $schema) {}

	private function ready(): void {
		if (!$this->schema->ensure()) {
			throw Failure::storage();
		}
	}

	private function execute(string $sql): int {
		$result = $this->db->query($sql);
		if ($result === false) {
			throw Failure::storage();
		}
		return $result;
	}

	private function connection(): int {
		$id = $this->db->get_var('SELECT CONNECTION_ID()');
		if (!is_numeric($id) || (int) $id < 1 || $this->db->last_error !== '') {
			throw Failure::storage();
		}
		return (int) $id;
	}

	/** A committed message is the idempotency record; incomplete transactions are never accepted. */
	private function accepted(Submission $submission): bool {
		$table = $this->schema->table('messages');
		$hash = $this->db->get_var($this->db->prepare("SELECT payload_hash FROM {$table} WHERE submission_key = %s", $submission->key));
		if ($this->db->last_error !== '') {
			throw Failure::storage();
		}
		if ($hash === null) {
			return false;
		}
		if (!hash_equals((string) $hash, $submission->hash)) {
			throw new Failure(409, __('This submission ID was already used for a different message.', 'js-tools'));
		}
		return true;
	}

	/** @return array{received:true} */
	public function submit(Submission $submission, Settings $settings, string $remoteAddress): array {
		$this->ready();
		// Serialize retries of the same key before reserving rate capacity. Uniqueness is also enforced by SQL.
		$lock = 'js_contact_submit_' . substr(hash('sha256', $this->schema->table('messages') . $submission->key), 0, 40);
		if ((string) $this->db->get_var($this->db->prepare('SELECT GET_LOCK(%s, 5)', $lock)) !== '1') {
			throw Failure::storage();
		}
		$previousSuppression = $this->db->suppress_errors(true);
		try {
			if ($this->accepted($submission)) {
				return ['received' => true];
			}
			$recipients = $settings->activeRecipientIds();
			if ($recipients === []) {
				throw new Failure(503, __('The contact form is currently unavailable.', 'js-tools'));
			}
			$this->reserve($remoteAddress);
			$messages = $this->schema->table('messages');
			$assignments = $this->schema->table('recipients');
			$connection = $this->connection();
			$this->execute('START TRANSACTION');
			try {
				// wpdb can reconnect and replay a query; never write outside the original transaction.
				if ($this->execute($this->db->prepare("INSERT INTO {$messages} (submission_key,payload_hash,sender_name,sender_email,message,created_at) SELECT %s,%s,%s,%s,%s,%s WHERE CONNECTION_ID() = %d", $submission->key, $submission->hash, $submission->name, $submission->email, $submission->message, gmdate('Y-m-d H:i:s'), $connection)) !== 1) {
					throw Failure::storage();
				}
				$id = (int) $this->db->insert_id;
				if ($id < 1) {
					throw Failure::storage();
				}
				foreach ($recipients as $recipient) {
					if (Settings::member($recipient) === null) {
						throw Failure::storage();
					}
					if ($this->execute($this->db->prepare("INSERT INTO {$assignments} (message_id,user_id,status,revision) SELECT %d,%d,'unread',1 WHERE CONNECTION_ID() = %d", $id, $recipient, $connection)) !== 1) {
						throw Failure::storage();
					}
				}
				$this->execute('COMMIT');
				if (!$this->accepted($submission)) {
					throw Failure::storage();
				}
			} catch (\Throwable $error) {
				$this->db->query('ROLLBACK');
				// A unique-key winner is visible after rollback, including under REPEATABLE READ.
				if ($error instanceof Failure && $this->accepted($submission)) {
					return ['received' => true];
				}
				throw $error;
			}
			return ['received' => true];
		} finally {
			$this->db->get_var($this->db->prepare('SELECT RELEASE_LOCK(%s)', $lock));
			$this->db->suppress_errors($previousSuppression);
		}
	}

	/** Reserve both buckets in one short transaction; every read/decision holds an InnoDB row lock. */
	public function reserve(string $remoteAddress): void {
		if (filter_var($remoteAddress, FILTER_VALIDATE_IP) === false) {
			throw Failure::storage();
		}
		$packed = inet_pton($remoteAddress);
		if ($packed === false) {
			throw Failure::storage();
		}
		$table = $this->schema->table('limits');
		$now = time();
		$buckets = [hash_hmac('sha256', 'global', wp_salt('auth')) => 100, hash_hmac('sha256', 'ip:' . $packed, wp_salt('auth')) => 5];
		$connection = $this->connection();
		// All requests acquire global then IP, avoiding inverse-order deadlocks.
		$this->execute('START TRANSACTION');
		try {
			foreach ($buckets as $bucket => $maximum) {
				$this->execute($this->db->prepare("INSERT INTO {$table} (bucket,hits,window_start) SELECT %s,0,%d WHERE CONNECTION_ID() = %d ON DUPLICATE KEY UPDATE bucket = bucket", $bucket, $now, $connection));
				$row = $this->db->get_row($this->db->prepare("SELECT hits,window_start FROM {$table} WHERE bucket = %s FOR UPDATE", $bucket), ARRAY_A);
				if (!is_array($row) || $this->db->last_error !== '') {
					throw Failure::storage();
				}
				$expired = (int) $row['window_start'] <= $now - 600;
				if (!$expired && (int) $row['hits'] >= $maximum) {
					throw new Failure(429, __('Too many contact attempts. Please try again later.', 'js-tools'), max(1, min(600, (int) $row['window_start'] + 600 - $now)));
				}
				$sql = $expired
					? $this->db->prepare("UPDATE {$table} SET hits = 1, window_start = %d WHERE bucket = %s AND CONNECTION_ID() = %d", $now, $bucket, $connection)
					: $this->db->prepare("UPDATE {$table} SET hits = hits + 1 WHERE bucket = %s AND hits < %d AND CONNECTION_ID() = %d", $bucket, $maximum, $connection);
				if ($this->execute($sql) !== 1) {
					throw Failure::storage();
				}
			}
			$this->execute('COMMIT');
			if ($this->connection() !== $connection) {
				throw Failure::storage();
			}
		} catch (\Throwable $error) {
			$this->db->query('ROLLBACK');
			throw $error;
		}
		// Bounded maintenance is not part of accepting the message. No raw addresses are persisted.
		$this->db->query($this->db->prepare("DELETE FROM {$table} WHERE window_start < %d LIMIT 100", $now - 1200));
	}

	private function count(string $sql): int {
		$total = $this->db->get_var($sql);
		if ($total === null || $this->db->last_error !== '') {
			throw Failure::storage();
		}
		return (int) $total;
	}

	private function requireMember(int $actor): void {
		if (Settings::member($actor) === null) {
			throw Failure::notFound();
		}
	}

	/** @return array<string,mixed> */
	public function page(int $actor, string $status, int $page, int $perPage): array {
		$this->requireMember($actor);
		if (!in_array($status, ['all', 'unread', 'read', 'resolved'], true) || $page < 1 || $page > 100000 || $perPage < 1 || $perPage > 100) {
			throw new \InvalidArgumentException(__('Invalid inbox filter or pagination.', 'js-tools'));
		}
		$this->ready();
		$messages = $this->schema->table('messages');
		$recipients = $this->schema->table('recipients');
		$where = $this->db->prepare('r.user_id = %d', $actor);
		if ($status !== 'all') {
			$where .= $this->db->prepare(' AND r.status = %s', $status);
		}
		$total = $this->count("SELECT COUNT(*) FROM {$recipients} r INNER JOIN {$messages} m ON m.id = r.message_id WHERE {$where}");
		$rows = $this->db->get_results($this->db->prepare("SELECT m.id,m.sender_name,LEFT(m.message,200) AS preview,m.created_at,r.status,r.revision FROM {$recipients} r INNER JOIN {$messages} m ON m.id = r.message_id WHERE {$where} ORDER BY m.id DESC LIMIT %d OFFSET %d", $perPage, ($page - 1) * $perPage), ARRAY_A);
		if (!is_array($rows) || $this->db->last_error !== '') {
			throw Failure::storage();
		}
		$this->requireMember($actor);
		return ['messages' => array_map(fn(array $row): array => $this->dto($row, false), $rows), 'total' => (int) $total, 'page' => $page, 'perPage' => $perPage];
	}

	/** @return array<string,mixed> */
	public function detail(int $actor, int $id): array {
		$this->requireMember($actor);
		$this->ready();
		$messages = $this->schema->table('messages');
		$recipients = $this->schema->table('recipients');
		$row = $this->db->get_row($this->db->prepare("SELECT m.id,m.sender_name,m.sender_email,m.message,m.created_at,r.status,r.revision FROM {$messages} m INNER JOIN {$recipients} r ON r.message_id = m.id WHERE m.id = %d AND r.user_id = %d", $id, $actor), ARRAY_A);
		if ($this->db->last_error !== '') {
			throw Failure::storage();
		}
		$this->requireMember($actor);
		if (!is_array($row)) {
			throw Failure::notFound();
		}
		return $this->dto($row, true);
	}

	/** @return array<string,mixed> */
	public function state(int $actor, int $id, int $revision, string $status): array {
		if ($revision < 1 || $revision === PHP_INT_MAX || !in_array($status, ['unread', 'read', 'resolved'], true)) {
			throw new \InvalidArgumentException(__('Choose a valid inbox status and positive revision.', 'js-tools'));
		}
		$this->detail($actor, $id);
		$this->requireMember($actor);
		$table = $this->schema->table('recipients');
		$result = $this->execute($this->db->prepare("UPDATE {$table} SET status = %s, revision = revision + 1 WHERE message_id = %d AND user_id = %d AND revision = %d", $status, $id, $actor, $revision));
		if ($result !== 1) {
			throw Failure::conflict();
		}
		return $this->detail($actor, $id);
	}

	/** @param array<string,mixed> $row @return array<string,mixed> */
	private function dto(array $row, bool $detail): array {
		$data = ['id' => (int) $row['id'], 'name' => $row['sender_name'], 'createdAt' => str_replace(' ', 'T', $row['created_at']) . 'Z', 'status' => $row['status'], 'revision' => (int) $row['revision']];
		return $detail ? $data + ['email' => $row['sender_email'], 'message' => $row['message']] : $data + ['preview' => $row['preview']];
	}
}
