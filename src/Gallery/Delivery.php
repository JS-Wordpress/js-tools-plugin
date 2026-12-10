<?php

declare(strict_types=1);

namespace JSTools\Gallery;

use JSTools\Contact\Failure;

/**
 * Authorised photo bytes, the public unlock form handler and orphan cleanup. Decisions are pure
 * methods returning status/headers/path; serve() and unlock() only emit them and exit.
 */
final class Delivery {
	public const CRON = 'js_tools_gallery_cleanup';
	private const UUID = '/^[0-9a-f]{8}-[0-9a-f]{4}-4[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$/D';

	public function __construct(private readonly \wpdb $db, private readonly Schema $schema, private readonly Storage $storage, private readonly Access $access) {}

	public function register(): void {
		add_action('init', [$this, 'serve'], 99);
		add_action('admin_post_js_tools_gallery_unlock', [$this, 'unlock']);
		add_action('admin_post_nopriv_js_tools_gallery_unlock', [$this, 'unlock']);
		add_action(self::CRON, [$this, 'cleanup']);
		if (!wp_next_scheduled(self::CRON)) {
			wp_schedule_event(time() + 3600, 'daily', self::CRON);
		}
	}

	public static function url(string $uuid, string $size, bool $download = false): string {
		$args = ['js-tools-photo' => rawurlencode($uuid), 'size' => rawurlencode($size)];
		if ($download) {
			$args['download'] = '1';
		}
		return add_query_arg($args, home_url('/'));
	}

	/** `init` handler: answers ?js-tools-photo requests and exits; every other request passes through. */
	public function serve(): void {
		if (!isset($_GET['js-tools-photo'])) {
			return;
		}
		$method = strtoupper(is_string($_SERVER['REQUEST_METHOD'] ?? null) ? $_SERVER['REQUEST_METHOD'] : 'GET');
		// WordPress slashes $_SERVER, which would turn every quoted ETag into a mismatch.
		$condition = is_string($_SERVER['HTTP_IF_NONE_MATCH'] ?? null) ? wp_unslash($_SERVER['HTTP_IF_NONE_MATCH']) : '';
		$response = $this->photo($_GET, $method, $condition);
		if (!defined('DONOTCACHEPAGE')) {
			define('DONOTCACHEPAGE', true);
		}
		while (ob_get_level() > 0) {
			ob_end_clean();
		}
		http_response_code($response['status']);
		foreach ($response['headers'] as $name => $value) {
			header($name . ': ' . $value);
		}
		if ($response['path'] !== null) {
			readfile($response['path']);
		} else {
			echo $response['body']; // phpcs:ignore -- fixed plain-text body.
		}
		exit;
	}

	/**
	 * Missing, invalid and denied requests share one 404 so photo existence never leaks. The only
	 * anonymous exception is the thumbnail of a published gallery's chosen cover.
	 *
	 * @param array<mixed> $query
	 * @return array{status:int,headers:array<string,string>,path:?string,body:string}
	 */
	public function photo(array $query, string $method, string $ifNoneMatch): array {
		$response = $this->decide($query, $method, $ifNoneMatch);
		if ($method === 'HEAD') {
			$response['path'] = null;
			$response['body'] = '';
		}
		return $response;
	}

	/** `admin_post(_nopriv)` handler. No nonce: unlocking a gallery for someone else is harmless. */
	public function unlock(): void {
		$remoteAddress = is_string($_SERVER['REMOTE_ADDR'] ?? null) ? $_SERVER['REMOTE_ADDR'] : '';
		$location = $this->unlockLocation($_POST, $remoteAddress);
		nocache_headers();
		wp_safe_redirect($location, 303);
		exit;
	}

	/**
	 * Attempts the unlock and returns the same-origin redirect target carrying js-gallery and, on
	 * failure, js-gallery-error=password|throttled|unavailable.
	 *
	 * @param array<mixed> $input slashed $_POST
	 */
	public function unlockLocation(array $input, string $remoteAddress): string {
		$gallery = $input['gallery'] ?? null;
		$galleryId = is_string($gallery) && preg_match('/^[1-9][0-9]{0,18}$/D', $gallery) === 1 ? (int) $gallery : 0;
		$password = is_string($input['password'] ?? null) ? wp_unslash($input['password']) : '';
		$return = is_string($input['return'] ?? null) ? $this->sameOrigin(wp_unslash($input['return'])) : null;
		$error = null;
		try {
			$this->access->unlock($galleryId, $password, $remoteAddress);
		} catch (Failure $failure) {
			$error = match ($failure->status) {
				403 => 'password',
				429 => 'throttled',
				default => 'unavailable',
			};
		}
		$args = [];
		if ($galleryId > 0) {
			$args['js-gallery'] = (string) $galleryId;
		}
		if ($error !== null) {
			$args['js-gallery-error'] = $error;
		}
		return add_query_arg($args, remove_query_arg(['js-gallery', 'js-gallery-error'], $return ?? home_url('/')));
	}

	/** Daily cron: removes orphan gallery directories and expired throttle buckets. */
	public function cleanup(): void {
		$ids = $this->db->get_col('SELECT id FROM ' . $this->schema->table('galleries'));
		// A failed read must never be mistaken for "no galleries exist".
		if (!is_array($ids) || $this->db->last_error !== '') {
			return;
		}
		$this->db->query($this->db->prepare('DELETE FROM ' . $this->schema->table('limits') . ' WHERE window_start < %d LIMIT %d', time() - 1200, 1000));
		try {
			$this->storage->cleanup(array_values(array_map('intval', $ids)));
		} catch (\RuntimeException) {
			// Undeletable orphans are retried by the next daily run; never abort the cron queue.
		}
	}

	/**
	 * @param array<mixed> $query
	 * @return array{status:int,headers:array<string,string>,path:?string,body:string}
	 */
	private function decide(array $query, string $method, string $ifNoneMatch): array {
		if (!in_array($method, ['GET', 'HEAD'], true)) {
			return $this->plain(405, 'Method not allowed.', ['Allow' => 'GET, HEAD']);
		}
		$uuid = $query['js-tools-photo'] ?? null;
		$size = $query['size'] ?? null;
		$download = ($query['download'] ?? null) === '1';
		if (!is_string($uuid) || preg_match(self::UUID, $uuid) !== 1 || !in_array($size, ['thumb', 'web'], true) || ($download && $size !== 'web')) {
			return $this->notFound();
		}
		$photos = $this->schema->table('photos');
		$galleries = $this->schema->table('galleries');
		$row = $this->db->get_row($this->db->prepare("SELECT p.id,p.gallery_id,g.title,g.status,g.password_revision,g.cover_photo_id FROM {$photos} p INNER JOIN {$galleries} g ON g.id = p.gallery_id WHERE p.uuid = %s", $uuid), ARRAY_A);
		if (!is_array($row) || $this->db->last_error !== '') {
			return $this->notFound();
		}
		$publicCover = $size === 'thumb' && $row['status'] === 'published' && (int) $row['cover_photo_id'] === (int) $row['id'];
		if (!$publicCover && !$this->access->canView(['id' => (int) $row['gallery_id'], 'status' => (string) $row['status'], 'password_revision' => (int) $row['password_revision']])) {
			return $this->notFound();
		}
		try {
			$path = $this->storage->path((int) $row['gallery_id'], $uuid, $size);
		} catch (\RuntimeException) {
			return $this->notFound();
		}
		$bytes = is_file($path) && is_readable($path) ? filesize($path) : false;
		if ($bytes === false) {
			return $this->notFound();
		}
		$etag = '"' . $uuid . '-' . $size . '"';
		$headers = [
			'Content-Type' => 'image/jpeg',
			'Content-Length' => (string) $bytes,
			'Cache-Control' => 'private, no-cache',
			'ETag' => $etag,
			'Vary' => 'Cookie',
			'X-Content-Type-Options' => 'nosniff',
			'X-Robots-Tag' => 'noindex, nofollow',
			'Referrer-Policy' => 'same-origin',
			'Content-Disposition' => $download ? 'attachment; filename="' . $this->filename((string) $row['title'], (int) $row['id']) . '"' : 'inline',
		];
		if ($this->matches($ifNoneMatch, $etag)) {
			unset($headers['Content-Type'], $headers['Content-Length'], $headers['Content-Disposition']);
			return ['status' => 304, 'headers' => $headers, 'path' => null, 'body' => ''];
		}
		return ['status' => 200, 'headers' => $headers, 'path' => $path, 'body' => ''];
	}

	/** @return array{status:int,headers:array<string,string>,path:?string,body:string} */
	private function notFound(): array {
		return $this->plain(404, 'Not found.');
	}

	/**
	 * @param array<string,string> $extra
	 * @return array{status:int,headers:array<string,string>,path:?string,body:string}
	 */
	private function plain(int $status, string $body, array $extra = []): array {
		$headers = [
			'Content-Type' => 'text/plain; charset=utf-8',
			'Content-Length' => (string) strlen($body),
			'Cache-Control' => 'private, no-store',
			'Vary' => 'Cookie',
			'X-Content-Type-Options' => 'nosniff',
			'X-Robots-Tag' => 'noindex, nofollow',
			'Referrer-Policy' => 'same-origin',
		];
		return ['status' => $status, 'headers' => $headers + $extra, 'path' => null, 'body' => $body];
	}

	private function matches(string $ifNoneMatch, string $etag): bool {
		foreach (explode(',', $ifNoneMatch) as $candidate) {
			$candidate = trim($candidate);
			if ($candidate === '*' || $candidate === $etag || $candidate === 'W/' . $etag) {
				return true;
			}
		}
		return false;
	}

	private function filename(string $title, int $photoId): string {
		$slug = trim((string) preg_replace('/[^a-z0-9]+/', '-', strtolower(remove_accents($title))), '-');
		$slug = rtrim(substr($slug, 0, 80), '-');
		return ($slug === '' ? 'photo' : $slug) . '-' . $photoId . '.jpg';
	}

	/** Returns an absolute URL on exactly the home origin, or null. */
	private function sameOrigin(string $url): ?string {
		if ($url === '' || preg_match('/[\x00-\x20\x7f\\\\]/', $url) === 1) {
			return null;
		}
		$home = wp_parse_url(home_url('/'));
		if (!is_array($home) || !isset($home['scheme'], $home['host'])) {
			return null;
		}
		$origin = $home['scheme'] . '://' . $home['host'] . (isset($home['port']) ? ':' . $home['port'] : '');
		if (str_starts_with($url, '/') && !str_starts_with($url, '//')) {
			return $origin . $url;
		}
		$parts = wp_parse_url($url);
		if (!is_array($parts) || !isset($parts['scheme'], $parts['host']) || isset($parts['user']) || isset($parts['pass'])) {
			return null;
		}
		$sameOrigin = strtolower($parts['scheme']) === strtolower($home['scheme'])
			&& strtolower($parts['host']) === strtolower($home['host'])
			&& ($parts['port'] ?? null) === ($home['port'] ?? null);
		return $sameOrigin ? $url : null;
	}
}
