<?php

declare(strict_types=1);

namespace JSTools\Notifications;

use JSTools\Contact\Failure;
use Minishlink\WebPush\VAPID as WebPushVapid;

/** One native, non-autoloaded option; no implicit generation, replacement or rotation. */
final class Vapid {
	private const OPTION = 'js_tools_notification_vapid';

	public function __construct(private readonly \wpdb $db) {}

	/** @return array{publicKey:string,privateKey:string}|null */
	public function read(): ?array {
		$previous = $this->db->suppress_errors();
		try {
			$raw = $this->db->get_var($this->db->prepare("SELECT option_value FROM {$this->db->options} WHERE option_name = %s", self::OPTION));
			if ($this->db->last_error !== '') {
				throw Failure::storage();
			}
			if ($raw === null) {
				return null;
			}
			$keys = json_decode((string) $raw, true);
			if (!is_array($keys) || !isset($keys['publicKey'], $keys['privateKey']) || !is_string($keys['publicKey']) || !is_string($keys['privateKey'])
				|| preg_match('/\A[A-Za-z0-9_-]{87}\z/', $keys['publicKey']) !== 1 || preg_match('/\A[A-Za-z0-9_-]{43}\z/', $keys['privateKey']) !== 1) {
				throw Failure::storage();
			}
			return ['publicKey' => $keys['publicKey'], 'privateKey' => $keys['privateKey']];
		} finally {
			$this->db->suppress_errors($previous);
		}
	}

	/** Called only after explicit authenticated opt-in. Returns only the public key. */
	public function generate(): string {
		$previous = $this->db->suppress_errors();
		$lock = 'js_notification_vapid_' . substr(hash('sha256', $this->db->options), 0, 35);
		try {
			if ((string) $this->db->get_var($this->db->prepare('SELECT GET_LOCK(%s, 5)', $lock)) !== '1') {
				throw Failure::storage();
			}
			try {
				$keys = $this->read();
				if ($keys !== null) {
					return $keys['publicKey'];
				}
				$keys = WebPushVapid::createVapidKeys();
				$encoded = json_encode($keys, JSON_THROW_ON_ERROR);
				$written = $this->db->query($this->db->prepare("INSERT INTO {$this->db->options} (option_name,option_value,autoload) SELECT %s,%s,'no' WHERE IS_USED_LOCK(%s) = CONNECTION_ID()", self::OPTION, $encoded, $lock));
				if ($written !== 1 || $this->read() !== $keys) {
					throw Failure::storage();
				}
				wp_cache_delete(self::OPTION, 'options');
				wp_cache_delete('notoptions', 'options');
				return $keys['publicKey'];
			} finally {
				$this->db->get_var($this->db->prepare('SELECT RELEASE_LOCK(%s)', $lock));
			}
		} finally {
			$this->db->suppress_errors($previous);
		}
	}
}
