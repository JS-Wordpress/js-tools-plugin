<?php

declare(strict_types=1);

namespace JSTools\Gallery;

use JSTools\Contact\Failure;
use JSTools\Team\RolePolicy;

/**
 * Viewing authority: fresh workspace roles from the validated logged_in cookie, or a guest grant cookie
 * signed over gallery id and password revision. There is no server-side grant state: incrementing
 * password_revision revokes every grant at once.
 */
final class Access {
	private const GRANT_SECONDS = 7 * 86400;
	private const WINDOW_SECONDS = 600;
	private const ADDRESS_ATTEMPTS = 30;
	private const GALLERY_ATTEMPTS = 10;
	/** Caps guesses from rotating addresses; a lockout only affects guests, never members. */
	private const GALLERY_WIDE_ATTEMPTS = 100;

	public function __construct(private readonly \wpdb $db, private readonly Schema $schema) {}

	/** Image GETs carry no REST nonce, so authority comes from the logged_in cookie itself, re-read freshly. */
	public function member(): bool {
		return $this->allowed('js_tools_access_workspace');
	}

	public function manager(): bool {
		return $this->allowed('js_tools_access_workspace', 'js_tools_manage_galleries');
	}

	public function granted(int $galleryId, int $passwordRevision): bool {
		$value = $_COOKIE[self::cookie($galleryId)] ?? null;
		if ($galleryId < 1 || !is_string($value) || preg_match('/^([1-9][0-9]{0,11})\.([0-9a-f]{64})$/D', wp_unslash($value), $matches) !== 1) {
			return false;
		}
		$expires = (int) $matches[1];
		return $expires > time() && hash_equals($this->signature($galleryId, $passwordRevision, $expires), $matches[2]);
	}

	public function grant(int $galleryId, int $passwordRevision): void {
		$expires = time() + self::GRANT_SECONDS;
		$value = $expires . '.' . $this->signature($galleryId, $passwordRevision, $expires);
		$path = defined('COOKIEPATH') && is_string(\constant('COOKIEPATH')) && \constant('COOKIEPATH') !== '' ? \constant('COOKIEPATH') : '/';
		$domain = defined('COOKIE_DOMAIN') && is_string(\constant('COOKIE_DOMAIN')) ? \constant('COOKIE_DOMAIN') : '';
		if (!setcookie(self::cookie($galleryId), $value, ['expires' => $expires, 'path' => $path, 'domain' => $domain, 'secure' => is_ssl(), 'httponly' => true, 'samesite' => 'Lax'])) {
			throw self::unavailable();
		}
		$_COOKIE[self::cookie($galleryId)] = $value;
	}

	/** @param array{id:int|string,status:string,password_revision:int|string} $gallery */
	public function canView(array $gallery): bool {
		$id = (int) $gallery['id'];
		if ($id < 1) {
			return false;
		}
		if ($gallery['status'] === 'published') {
			return $this->granted($id, (int) $gallery['password_revision']) || $this->member();
		}
		return $gallery['status'] === 'draft' && $this->manager();
	}

	/**
	 * Every attempt reserves budget before the gallery is read (no parallel bursts); a correct password
	 * refunds it, so a camp sharing one address is not locked out. Never logs the password.
	 *
	 * @throws Failure 404 missing/draft/no password, 403 wrong password, 429 throttled, 503 unavailable
	 */
	public function unlock(int $galleryId, string $password, string $remoteAddress): void {
		$buckets = $this->reserve($galleryId, $remoteAddress);
		$gallery = null;
		if ($galleryId > 0) {
			$table = $this->schema->table('galleries');
			$gallery = $this->db->get_row($this->db->prepare("SELECT id,status,password_hash,password_revision FROM {$table} WHERE id = %d", $galleryId), ARRAY_A);
			if ($this->db->last_error !== '') {
				throw self::unavailable();
			}
		}
		if (!is_array($gallery) || $gallery['status'] !== 'published' || !is_string($gallery['password_hash']) || $gallery['password_hash'] === '') {
			throw new Failure(404, __('This gallery is not available.', 'js-tools'));
		}
		// No valid password exceeds 200 characters; skip hashing arbitrarily long input.
		if (mb_strlen($password) > 200 || !Password::verify($password, $gallery['password_hash'])) {
			throw new Failure(403, __('The password is not correct.', 'js-tools'));
		}
		$this->grant($galleryId, (int) $gallery['password_revision']);
		foreach ($buckets as $bucket) {
			// Best effort: a failed refund only leaves the attempt counted.
			$this->db->query($this->db->prepare('UPDATE ' . $this->schema->table('limits') . ' SET hits = hits - 1 WHERE bucket = %s AND hits > 0', $bucket));
		}
	}

	private static function cookie(int $galleryId): string {
		return 'js_tools_gallery_' . $galleryId;
	}

	private static function unavailable(): Failure {
		return new Failure(503, __('Galleries are temporarily unavailable. Please try again later.', 'js-tools'));
	}

	private function signature(int $galleryId, int $passwordRevision, int $expires): string {
		return hash_hmac('sha256', "gallery|{$galleryId}|{$passwordRevision}|{$expires}", wp_salt('auth'));
	}

	private function allowed(string ...$capabilities): bool {
		$cookie = $_COOKIE[LOGGED_IN_COOKIE] ?? null;
		if (!is_string($cookie) || $cookie === '') {
			return false;
		}
		$userId = wp_validate_auth_cookie(wp_unslash($cookie), 'logged_in');
		if (!is_int($userId) || $userId < 1) {
			return false;
		}
		wp_cache_delete($userId, 'users');
		wp_cache_delete($userId, 'user_meta');
		$user = get_userdata($userId);
		if (!$user instanceof \WP_User) {
			return false;
		}
		foreach ($capabilities as $capability) {
			if (!RolePolicy::allows($user, $capability)) {
				return false;
			}
		}
		return true;
	}

	/**
	 * Transactional HMAC buckets as Contact\Inbox::reserve; no raw address is stored or sent in SQL.
	 *
	 * @return list<string> the reserved buckets
	 */
	private function reserve(int $galleryId, string $remoteAddress): array {
		$packed = filter_var($remoteAddress, FILTER_VALIDATE_IP) === false ? false : inet_pton($remoteAddress);
		if ($packed === false) {
			throw self::unavailable();
		}
		if (strlen($packed) === 16) {
			// IPv4-mapped clients are IPv4 clients; one native IPv6 /64 is typically one subscriber.
			$packed = str_starts_with($packed, str_repeat("\0", 10) . "\xff\xff") ? substr($packed, 12) : substr($packed, 0, 8);
		}
		$salt = wp_salt('auth');
		$table = $this->schema->table('limits');
		$now = time();
		// Fixed acquisition order (address, gallery+address, gallery) avoids inverse-order deadlocks.
		$buckets = [
			hash_hmac('sha256', 'gallery-unlock|address|' . $packed, $salt) => self::ADDRESS_ATTEMPTS,
			hash_hmac('sha256', 'gallery-unlock|gallery|' . $galleryId . '|' . $packed, $salt) => self::GALLERY_ATTEMPTS,
			hash_hmac('sha256', 'gallery-unlock|gallery-wide|' . $galleryId, $salt) => self::GALLERY_WIDE_ATTEMPTS,
		];
		$connection = $this->connection();
		$this->execute('START TRANSACTION');
		try {
			foreach ($buckets as $bucket => $maximum) {
				$this->execute($this->db->prepare("INSERT INTO {$table} (bucket,hits,window_start) SELECT %s,0,%d WHERE CONNECTION_ID() = %d ON DUPLICATE KEY UPDATE bucket = bucket", $bucket, $now, $connection));
				$row = $this->db->get_row($this->db->prepare("SELECT hits,window_start FROM {$table} WHERE bucket = %s FOR UPDATE", $bucket), ARRAY_A);
				if (!is_array($row) || $this->db->last_error !== '') {
					throw self::unavailable();
				}
				$expired = (int) $row['window_start'] <= $now - self::WINDOW_SECONDS;
				if (!$expired && (int) $row['hits'] >= $maximum) {
					throw new Failure(429, __('Too many password attempts. Please try again later.', 'js-tools'), max(1, min(self::WINDOW_SECONDS, (int) $row['window_start'] + self::WINDOW_SECONDS - $now)));
				}
				$sql = $expired
					? $this->db->prepare("UPDATE {$table} SET hits = 1, window_start = %d WHERE bucket = %s AND CONNECTION_ID() = %d", $now, $bucket, $connection)
					: $this->db->prepare("UPDATE {$table} SET hits = hits + 1 WHERE bucket = %s AND hits < %d AND CONNECTION_ID() = %d", $bucket, $maximum, $connection);
				if ($this->execute($sql) !== 1) {
					throw self::unavailable();
				}
			}
			$this->execute('COMMIT');
			if ($this->connection() !== $connection) {
				throw self::unavailable();
			}
		} catch (\Throwable $error) {
			$this->db->query('ROLLBACK');
			throw $error;
		}
		return array_keys($buckets);
	}

	private function execute(string $sql): int {
		$result = $this->db->query($sql);
		if ($result === false) {
			throw self::unavailable();
		}
		return (int) $result;
	}

	private function connection(): int {
		$id = $this->db->get_var('SELECT CONNECTION_ID()');
		if (!is_numeric($id) || (int) $id < 1 || $this->db->last_error !== '') {
			throw self::unavailable();
		}
		return (int) $id;
	}
}
