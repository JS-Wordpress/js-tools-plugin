<?php

declare(strict_types=1);

namespace JSTools\Forms;

use JSTools\Contact\Failure;
use JSTools\Contact\Schema as ContactSchema;
use JSTools\Contact\Settings;
use JSTools\Notifications\Delivery;

final class Notification implements Output {
	public function __construct(private readonly \wpdb $db, private readonly ContactSchema $schema, private readonly Delivery $delivery) {}

	public function type(): string { return 'notification'; }

	/** @param array<string,mixed> $config @return array<string,mixed> */
	public function validate(array $config): array {
		Definition::keys($config, ['id', 'type', 'channels', 'recipientIds']);
		$id = Definition::identifier($config['id'] ?? null);
		$channels = $config['channels'] ?? null;
		$recipients = $config['recipientIds'] ?? null;
		if (($config['type'] ?? null) !== $this->type() || !is_array($channels) || !array_is_list($channels) || count($channels) < 1 || count($channels) > 2 || !is_array($recipients) || !array_is_list($recipients) || count($recipients) < 1 || count($recipients) > 20) {
			throw new \InvalidArgumentException(__('Notifications require channels and between 1 and 20 current team recipients.', 'js-tools'));
		}
		foreach ($channels as $channel) {
			if (!in_array($channel, ['email', 'pwa'], true)) { throw new \InvalidArgumentException(__('Choose email or PWA notification channels.', 'js-tools')); }
		}
		foreach ($recipients as $recipient) {
			Definition::positiveId($recipient);
			if (Settings::member($recipient) === null) { throw new \InvalidArgumentException(__('Choose current team members as notification recipients.', 'js-tools')); }
		}
		if (count(array_unique($channels)) !== count($channels) || count(array_unique($recipients)) !== count($recipients)) {
			throw new \InvalidArgumentException(__('Channels and recipients must be unique.', 'js-tools'));
		}
		return ['id' => $id, 'type' => $this->type(), 'channels' => $channels, 'recipientIds' => $recipients];
	}

	/** @param array<string,mixed> $config @param array<string,mixed> $definition @param array<string,string|bool> $answers */
	public function stage(array $config, array $definition, array $answers, int $submissionId, int $connectionId): void {
		foreach ($config['recipientIds'] as $recipient) {
			if (Settings::member($recipient) === null) { throw Failure::storage(); }
		}
		if (in_array('pwa', $config['channels'], true)) {
			$lines = [];
			foreach ($definition['fields'] as $field) {
				if (array_key_exists($field['id'], $answers)) {
					$value = $answers[$field['id']];
					$lines[] = $field['label'] . ': ' . (is_bool($value) ? ($value ? 'Yes' : 'No') : $value);
				}
			}
			$message = implode("\n\n", $lines);
			$messages = $this->schema->table('messages');
			$recipients = $this->schema->table('recipients');
			// Each output is a distinct inbox message, not another claim on the public receipt UUID.
			$this->write($this->db->prepare("INSERT INTO {$messages} (submission_key,payload_hash,sender_name,sender_email,message,created_at) SELECT %s,%s,%s,'',%s,%s WHERE CONNECTION_ID() = %d", wp_generate_uuid4(), hash('sha256', $message), $definition['title'], $message, gmdate('Y-m-d H:i:s'), $connectionId));
			$id = Definition::positiveId((int) $this->db->insert_id);
			foreach ($config['recipientIds'] as $recipient) {
				if (Settings::member($recipient) === null) { throw Failure::storage(); }
				$this->write($this->db->prepare("INSERT INTO {$recipients} (message_id,user_id,status,revision) SELECT %d,%d,'unread',1 WHERE CONNECTION_ID() = %d", $id, $recipient, $connectionId));
			}
		}
		$this->delivery->stage($submissionId, $config['id'], $config['recipientIds'], $config['channels'], $connectionId);
	}

	private function write(string $sql): void {
		if ($this->db->query($sql) !== 1) { throw Failure::storage(); }
	}
}
