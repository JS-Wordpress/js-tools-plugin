<?php

declare(strict_types=1);

namespace JSTools\Forms;

use JSTools\Contact\Failure;
use JSTools\Contact\Inbox;
use JSTools\Contact\Schema as ContactSchema;
use JSTools\Notifications\Delivery;

final class Forms {
	/** @var array<string,Output> */
	private array $outputs = [];

	public function __construct(private readonly \wpdb $db, private readonly Schema $schema, private readonly ContactSchema $contactSchema, private readonly Inbox $inbox, private readonly Delivery $delivery) {
		$this->addOutput(new Notification($db, $contactSchema, $delivery));
	}

	/** Explicit integration extension point; no speculative handlers are registered. */
	public function addOutput(Output $output): void {
		$type = Definition::identifier($output->type());
		if (isset($this->outputs[$type])) { throw new \LogicException('An output handler is already registered.'); }
		$this->outputs[$type] = $output;
	}

	private function ready(): void {
		if (!$this->schema->ensure()) { throw Failure::storage(); }
	}

	private function connection(): int {
		$id = $this->db->get_var('SELECT CONNECTION_ID()');
		if (!is_numeric($id) || (int) $id < 1 || $this->db->last_error !== '') { throw Failure::storage(); }
		return (int) $id;
	}

	private function execute(string $sql): int {
		$result = $this->db->query($sql);
		if ($result === false) { throw Failure::storage(); }
		return $result;
	}

	private function write(string $sql): void {
		if ($this->execute($sql) !== 1) { throw Failure::storage(); }
	}

	/** @param callable():array<mixed> $operation @return array<mixed> */
	private function quiet(callable $operation): array {
		$previous = $this->db->suppress_errors(true);
		try { return $operation(); }
		finally { $this->db->suppress_errors($previous); }
	}

	/** @return list<array<string,mixed>> */
	private function rows(string $sql): array {
		$rows = $this->db->get_results($sql, ARRAY_A);
		if (!is_array($rows) || $this->db->last_error !== '') { throw Failure::storage(); }
		return $rows;
	}

	private function lock(string $name): void {
		if ((string) $this->db->get_var($this->db->prepare('SELECT GET_LOCK(%s, 5)', $name)) !== '1' || $this->db->last_error !== '') { throw Failure::storage(); }
	}

	private function unlock(string $name): void {
		$this->db->get_var($this->db->prepare('SELECT RELEASE_LOCK(%s)', $name));
	}

	private function formLock(int $id): string {
		return 'js_forms_edit_' . substr(hash('sha256', $this->schema->table('forms') . ':' . $id), 0, 40);
	}

	/** @return array<string,mixed> */
	private function current(int $id, bool $locked = false): array {
		$forms = $this->schema->table('forms');
		$versions = $this->schema->table('versions');
		$row = $this->db->get_row($this->db->prepare("SELECT f.id,f.title,f.enabled,f.revision,f.current_version_id,v.definition_json FROM {$forms} f INNER JOIN {$versions} v ON v.id = f.current_version_id AND v.form_id = f.id AND v.revision = f.revision WHERE f.id = %d" . ($locked ? ' FOR UPDATE' : ''), $id), ARRAY_A);
		if ($this->db->last_error !== '') { throw Failure::storage(); }
		if (!is_array($row)) { throw new Failure(404, __('Form not found.', 'js-tools')); }
		return $this->dto($row);
	}

	/** @param array<string,mixed> $row @return array<string,mixed> */
	private function dto(array $row): array {
		$definition = $this->decode($row['definition_json']);
		if ($definition['title'] !== $row['title'] || ($definition['enabled'] ?? null) !== ((int) $row['enabled'] === 1)) { throw Failure::storage(); }
		return ['id' => Definition::positiveId((int) $row['id']), 'title' => $row['title'], 'enabled' => (int) $row['enabled'] === 1, 'revision' => Definition::positiveId((int) $row['revision']), 'versionId' => Definition::positiveId((int) $row['current_version_id']), 'fields' => $definition['fields'], 'outputs' => $definition['outputs']];
	}

	/** @return array<string,mixed> */
	private function decode(string $json): array {
		try { $value = json_decode($json, true, 32, JSON_THROW_ON_ERROR); }
		catch (\JsonException) { throw Failure::storage(); }
		if (!is_array($value) || !isset($value['title'], $value['fields'], $value['outputs']) || !is_string($value['title']) || !is_array($value['fields']) || !array_is_list($value['fields']) || count($value['fields']) > 20 || !is_array($value['outputs']) || !array_is_list($value['outputs']) || count($value['outputs']) > 5) { throw Failure::storage(); }
		return $value;
	}

	/** @return array<string,mixed> */
	public function page(int $page, int $perPage): array {
		if ($page < 1 || $page > 100000 || $perPage < 1 || $perPage > 100) { throw new \InvalidArgumentException(__('Invalid forms pagination.', 'js-tools')); }
		return $this->quiet(function () use ($page, $perPage): array {
			$this->ready();
			$forms = $this->schema->table('forms');
			$versions = $this->schema->table('versions');
			$total = $this->db->get_var("SELECT COUNT(*) FROM {$forms}");
			if ($total === null || $this->db->last_error !== '') { throw Failure::storage(); }
			$rows = $this->rows($this->db->prepare("SELECT f.id,f.title,f.enabled,f.revision,f.current_version_id,v.definition_json FROM {$forms} f INNER JOIN {$versions} v ON v.id = f.current_version_id AND v.form_id = f.id AND v.revision = f.revision ORDER BY f.id DESC LIMIT %d OFFSET %d", $perPage, ($page - 1) * $perPage));
			return ['forms' => array_map(fn(array $row): array => $this->dto($row), $rows), 'total' => (int) $total, 'page' => $page, 'perPage' => $perPage];
		});
	}

	/** @return array<string,mixed> */
	public function get(int $id): array {
		Definition::positiveId($id);
		return $this->quiet(function () use ($id): array { $this->ready(); return $this->current($id); });
	}

	/** @param array<string,mixed> $body @return array<string,mixed> */
	public function create(array $body): array {
		if (array_key_exists('revision', $body)) { throw new \InvalidArgumentException(__('New forms do not have a revision yet.', 'js-tools')); }
		$definition = Definition::from($body, $this->outputs);
		return $this->quiet(function () use ($definition): array {
			$this->ready();
			$connection = $this->connection();
			$forms = $this->schema->table('forms');
			$now = gmdate('Y-m-d H:i:s');
			$this->execute('START TRANSACTION');
			try {
				$this->write($this->db->prepare("INSERT INTO {$forms} (title,enabled,revision,current_version_id,created_at,updated_at) SELECT %s,%d,1,0,%s,%s WHERE CONNECTION_ID() = %d", $definition['title'], (int) $definition['enabled'], $now, $now, $connection));
				$id = Definition::positiveId((int) $this->db->insert_id);
				$version = $this->version($id, 1, $definition, $connection);
				$this->write($this->db->prepare("UPDATE {$forms} SET current_version_id = %d WHERE id = %d AND revision = 1 AND current_version_id = 0 AND CONNECTION_ID() = %d", $version, $id, $connection));
				$this->execute('COMMIT');
				return $this->saved($id, 1, $version, $definition);
			} catch (\Throwable $error) { $this->db->query('ROLLBACK'); throw $error; }
		});
	}

	/** @param array<string,mixed> $body @return array<string,mixed> */
	public function save(int $id, array $body): array {
		Definition::positiveId($id);
		$revision = Definition::positiveId($body['revision'] ?? null);
		if ($revision === Definition::MAX_ID) { throw new \InvalidArgumentException(__('The form revision is exhausted.', 'js-tools')); }
		$definition = Definition::from($body, $this->outputs);
		return $this->quiet(function () use ($id, $revision, $definition): array {
			$this->ready();
			$lock = $this->formLock($id);
			$this->lock($lock);
			try {
				$connection = $this->connection();
				$this->execute('START TRANSACTION');
				try {
					$current = $this->current($id, true);
					if ($current['revision'] !== $revision) { throw Failure::conflict(); }
					$version = $this->version($id, $revision + 1, $definition, $connection);
					$forms = $this->schema->table('forms');
					$this->write($this->db->prepare("UPDATE {$forms} SET title = %s,enabled = %d,revision = revision + 1,current_version_id = %d,updated_at = %s WHERE id = %d AND revision = %d AND current_version_id = %d AND CONNECTION_ID() = %d", $definition['title'], (int) $definition['enabled'], $version, gmdate('Y-m-d H:i:s'), $id, $revision, $current['versionId'], $connection));
					$this->execute('COMMIT');
					return $this->saved($id, $revision + 1, $version, $definition);
				} catch (\Throwable $error) { $this->db->query('ROLLBACK'); throw $error; }
			} finally { $this->unlock($lock); }
		});
	}

	/** @param array<string,mixed> $definition */
	private function version(int $id, int $revision, array $definition, int $connection): int {
		// Membership may have changed since request validation, before the transaction began.
		foreach ($definition['outputs'] as $config) { $this->outputs[$config['type']]->validate($config); }
		$table = $this->schema->table('versions');
		$this->write($this->db->prepare("INSERT INTO {$table} (form_id,revision,definition_json,created_at) SELECT %d,%d,%s,%s WHERE CONNECTION_ID() = %d", $id, $revision, json_encode($definition, JSON_THROW_ON_ERROR), gmdate('Y-m-d H:i:s'), $connection));
		return Definition::positiveId((int) $this->db->insert_id);
	}

	/** @param array<string,mixed> $definition @return array<string,mixed> */
	private function saved(int $id, int $revision, int $version, array $definition): array {
		try { $saved = $this->current($id); }
		catch (Failure) { throw Failure::storage(); }
		$expected = ['id' => $id, 'title' => $definition['title'], 'enabled' => $definition['enabled'], 'revision' => $revision, 'versionId' => $version, 'fields' => $definition['fields'], 'outputs' => $definition['outputs']];
		if ($saved !== $expected) { throw Failure::storage(); }
		return $saved;
	}

	/** @return array<string,mixed>|null */
	private function receipt(string $key): ?array {
		$table = $this->schema->table('submissions');
		$row = $this->db->get_row($this->db->prepare("SELECT id,form_id,version_id,payload_hash FROM {$table} WHERE submission_key = %s", $key), ARRAY_A);
		if ($this->db->last_error !== '') { throw Failure::storage(); }
		return is_array($row) ? $row : null;
	}

	/** @param array<string,mixed>|null $receipt */
	private function accepted(?array $receipt, int $id, Submission $submission): bool {
		if ($receipt === null) { return false; }
		if ((int) $receipt['form_id'] !== $id || (int) $receipt['version_id'] !== $submission->versionId || !hash_equals((string) $receipt['payload_hash'], $submission->hash)) { throw Failure::conflict(); }
		return true;
	}

	/** @param array<string,mixed> $body @return array{received:true} */
	public function submit(int $id, array $body, string $remoteAddress): array {
		Definition::positiveId($id);
		try { $size = strlen(json_encode($body, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_LINE_TERMINATORS)); }
		catch (\JsonException) { throw new \InvalidArgumentException(__('The form submission is invalid.', 'js-tools')); }
		if ($size > 32768) { throw new Failure(413, __('The form request is too large.', 'js-tools')); }
		[$key, $versionId] = Submission::identity($body);
		return $this->quiet(function () use ($id, $body, $remoteAddress, $key, $versionId): array {
			$this->ready();
			$receiptLock = 'js_forms_submit_' . substr(hash('sha256', $this->schema->table('submissions') . $key), 0, 40);
			$this->lock($receiptLock);
			try {
				$receipt = $this->receipt($key);
				if ($receipt !== null && ((int) $receipt['form_id'] !== $id || (int) $receipt['version_id'] !== $versionId)) { throw Failure::conflict(); }
				$versions = $this->schema->table('versions');
				$row = $this->db->get_row($this->db->prepare("SELECT definition_json FROM {$versions} WHERE id = %d AND form_id = %d", $versionId, $id), ARRAY_A);
				if ($this->db->last_error !== '') { throw Failure::storage(); }
				if (!is_array($row)) { throw Failure::conflict(); }
				$definition = $this->decode($row['definition_json']);
				try { $submission = Submission::from($id, $body, $definition['fields']); }
				catch (\InvalidArgumentException $error) {
					if ($receipt !== null) { throw Failure::conflict(); }
					throw $error;
				}
				if ($this->accepted($receipt, $id, $submission)) { return ['received' => true]; }
				// Share the edit lock so stale versions are rejected before even quota writes.
				$formLock = $this->formLock($id);
				$this->lock($formLock);
				try {
					$connection = $this->connection();
					$form = $this->current($id);
					if ($form['versionId'] !== $versionId) { throw Failure::conflict(); }
					if (!$form['enabled']) { throw new Failure(503, __('The form is currently unavailable.', 'js-tools')); }
					if (!$this->contactSchema->ensure()) { throw Failure::storage(); }
					$this->delivery->ensureReady();
					if ($this->connection() !== $connection) { throw Failure::storage(); }
					$this->inbox->reserve($remoteAddress);
					if ($this->connection() !== $connection) { throw Failure::storage(); }
					$this->execute('START TRANSACTION');
					try {
						// Lock the header as well as the named lock; native reconnects must fail closed.
						$current = $this->current($id, true);
						if ($current['versionId'] !== $versionId || !$current['enabled']) { throw Failure::conflict(); }
						$table = $this->schema->table('submissions');
						$this->write($this->db->prepare("INSERT INTO {$table} (form_id,version_id,submission_key,payload_hash,answers_json,created_at) SELECT %d,%d,%s,%s,%s,%s WHERE CONNECTION_ID() = %d", $id, $versionId, $submission->key, $submission->hash, json_encode((object) $submission->answers, JSON_THROW_ON_ERROR), gmdate('Y-m-d H:i:s'), $connection));
						$submissionId = Definition::positiveId((int) $this->db->insert_id);
						foreach ($definition['outputs'] as $config) {
							$handler = $this->outputs[$config['type']] ?? null;
							if ($handler === null) { throw Failure::storage(); }
							$handler->stage($config, $definition, $submission->answers, $submissionId, $connection);
						}
						if ($this->connection() !== $connection) { throw Failure::storage(); }
						$this->execute('COMMIT');
						if (!$this->accepted($this->receipt($key), $id, $submission)) { throw Failure::storage(); }
					} catch (\Throwable $error) {
						$this->db->query('ROLLBACK');
						// A concurrent UUID winner is observable only after leaving the old snapshot.
						if ($error instanceof Failure && $this->accepted($this->receipt($key), $id, $submission)) { return ['received' => true]; }
						throw $error;
					}
					return ['received' => true];
				} finally { $this->unlock($formLock); }
			} finally { $this->unlock($receiptLock); }
		});
	}
}
