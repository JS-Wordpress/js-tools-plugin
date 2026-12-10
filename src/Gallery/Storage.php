<?php

declare(strict_types=1);

namespace JSTools\Gallery;

/**
 * Private photo files. A directory inside a web root is used only after an HTTP probe proved direct
 * access is denied. Paths never leave the server; callers address files by gallery id, UUID and size.
 */
final class Storage {
	public const OPTION = 'js_tools_gallery_storage';
	public const KEY_OPTION = 'js_tools_gallery_dir_key';
	public const STATUSES = ['private', 'protected', 'exposed', 'unverified', 'unwritable'];
	private const SIZES = ['thumb', 'web'];
	private const UUID = '/^[0-9a-f]{8}-[0-9a-f]{4}-4[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$/D';
	private const RECHECK_SECONDS = 86400;
	/** A gallery directory written this recently may belong to a gallery created after the cleanup id snapshot. */
	private const ORPHAN_GRACE_SECONDS = 3600;
	private const PROTECTION = [
		'.htaccess' => "# JS Tools private photos: never served directly.\n<IfModule mod_authz_core.c>\n\tRequire all denied\n</IfModule>\n<IfModule !mod_authz_core.c>\n\tOrder deny,allow\n\tDeny from all\n</IfModule>\n",
		'index.php' => "<?php\n",
		'web.config' => "<?xml version=\"1.0\" encoding=\"UTF-8\"?>\n<configuration>\n\t<system.webServer>\n\t\t<security>\n\t\t\t<authorization>\n\t\t\t\t<remove users=\"*\" roles=\"\" verbs=\"\" />\n\t\t\t\t<add accessType=\"Deny\" users=\"*\" />\n\t\t\t</authorization>\n\t\t</security>\n\t</system.webServer>\n</configuration>\n",
	];

	/** @var array{path:?string,location:string,inside:bool}|null */
	private ?array $root = null;

	/** Both parameters are integration/test seams; production constructs Storage() and the constants apply. */
	public function __construct(private readonly ?string $customDirectory = null, private readonly string $wordpressDirectory = ABSPATH) {}

	/** @return array{status:string,location:string} */
	public function status(bool $refresh = false): array {
		if ($refresh) {
			$this->root = null;
		}
		$root = $this->root();
		if ($root['path'] === null) {
			return ['status' => 'unwritable', 'location' => $root['location']];
		}
		$cached = get_option(self::OPTION);
		$now = time();
		if (!$refresh && is_array($cached) && ($cached['location'] ?? null) === $root['location'] && in_array($cached['status'] ?? null, self::STATUSES, true) && $cached['status'] !== 'unwritable' && is_int($cached['checkedAt'] ?? null) && $cached['checkedAt'] > $now - self::RECHECK_SECONDS && $cached['checkedAt'] <= $now) {
			return ['status' => $cached['status'], 'location' => $root['location']];
		}
		$status = $root['inside'] ? $this->probe($root['path']) : 'private';
		update_option(self::OPTION, ['status' => $status, 'location' => $root['location'], 'checkedAt' => $now], false);
		return ['status' => $status, 'location' => $root['location']];
	}

	public function accepts(): bool {
		return in_array($this->status()['status'], ['private', 'protected'], true);
	}

	/** Moves $sourcePath into place via a temporary name in the target directory, then an atomic rename. */
	public function store(int $galleryId, string $uuid, string $size, string $sourcePath): void {
		$target = $this->path($galleryId, $uuid, $size);
		if (!$this->accepts()) {
			throw new \RuntimeException('Private photo storage is not available.');
		}
		$directory = dirname($target);
		if (!is_dir($directory) && !wp_mkdir_p($directory)) {
			throw new \RuntimeException('The photo directory could not be created.');
		}
		$temporary = $directory . '/.' . $uuid . '-' . $size . '-' . bin2hex(random_bytes(6)) . '.tmp';
		$copied = false;
		try {
			if (!@rename($sourcePath, $temporary)) {
				if (!is_file($sourcePath) || !@copy($sourcePath, $temporary)) {
					throw new \RuntimeException('The photo could not be stored.');
				}
				$copied = true;
			}
			if (!@rename($temporary, $target)) {
				throw new \RuntimeException('The photo could not be stored.');
			}
		} catch (\RuntimeException $error) {
			if (is_file($temporary)) {
				@unlink($temporary);
			}
			throw $error;
		}
		if ($copied) {
			@unlink($sourcePath);
		}
	}

	public function path(int $galleryId, string $uuid, string $size): string {
		if (preg_match(self::UUID, $uuid) !== 1 || !in_array($size, self::SIZES, true)) {
			throw new \InvalidArgumentException('Invalid photo file reference.');
		}
		return $this->galleryDirectory($galleryId) . '/' . $uuid . '-' . $size . '.jpg';
	}

	public function deletePhoto(int $galleryId, string $uuid): void {
		$failed = false;
		foreach (self::SIZES as $size) {
			$file = $this->path($galleryId, $uuid, $size);
			if ((is_file($file) || is_link($file)) && !@unlink($file)) {
				$failed = true;
			}
		}
		if ($failed) {
			throw new \RuntimeException('A photo file could not be deleted.');
		}
	}

	public function deleteGallery(int $galleryId): void {
		$directory = $this->galleryDirectory($galleryId);
		if (is_link($directory)) {
			$removed = @unlink($directory);
		} elseif (is_dir($directory)) {
			$removed = $this->removeTree($directory);
		} else {
			return;
		}
		if (!$removed) {
			throw new \RuntimeException('The gallery files could not be deleted.');
		}
	}

	/**
	 * Removes gallery directories without a gallery row and stale temporary files. Callers must pass the
	 * complete id list from a successful read: an empty list means "no galleries exist".
	 *
	 * @param list<int> $existingGalleryIds
	 */
	public function cleanup(array $existingGalleryIds): void {
		$root = $this->root()['path'];
		if ($root === null) {
			return;
		}
		$galleries = $root . '/galleries';
		$entries = is_dir($galleries) ? scandir($galleries) : false;
		if ($entries === false) {
			return;
		}
		$keep = array_fill_keys(array_map('intval', $existingGalleryIds), true);
		$now = time();
		$failed = false;
		foreach ($entries as $entry) {
			$path = $galleries . '/' . $entry;
			if (preg_match('/^probe-[0-9a-f]{32}\.txt$/D', $entry) === 1 && (int) @filemtime($path) < $now - self::RECHECK_SECONDS) {
				@unlink($path);
				continue;
			}
			if (preg_match('/^[1-9][0-9]{0,17}$/D', $entry) !== 1 || is_link($path) || !is_dir($path)) {
				continue;
			}
			if (isset($keep[(int) $entry])) {
				foreach (glob($path . '/.*.tmp') ?: [] as $temporary) {
					if ((int) @filemtime($temporary) < $now - self::RECHECK_SECONDS) {
						@unlink($temporary);
					}
				}
				continue;
			}
			if ((int) @filemtime($path) >= $now - self::ORPHAN_GRACE_SECONDS) {
				continue;
			}
			try {
				$this->deleteGallery((int) $entry);
			} catch (\RuntimeException) {
				$failed = true;
			}
		}
		if ($failed) {
			throw new \RuntimeException('Some orphaned gallery files could not be deleted.');
		}
	}

	private function galleryDirectory(int $galleryId): string {
		if ($galleryId < 1) {
			throw new \InvalidArgumentException('Invalid photo file reference.');
		}
		$root = $this->root()['path'];
		if ($root === null) {
			throw new \RuntimeException('Private photo storage is not available.');
		}
		return $root . '/galleries/' . $galleryId;
	}

	/** @return array{path:?string,location:string,inside:bool} */
	private function root(): array {
		if ($this->root !== null) {
			return $this->root;
		}
		$custom = $this->customDirectory ?? (defined('JS_TOOLS_PRIVATE_DIR') ? (string) \constant('JS_TOOLS_PRIVATE_DIR') : null);
		if ($custom !== null) {
			// An explicit configuration never silently falls back to another location.
			$path = $this->prepare($custom);
			return $this->root = ['path' => $path, 'location' => 'custom', 'inside' => $path === null || $this->insideWebRoot($path)];
		}
		$outside = $this->outside();
		if ($outside !== null) {
			return $this->root = ['path' => $outside, 'location' => 'outside', 'inside' => false];
		}
		$uploads = wp_upload_dir();
		$key = $this->key();
		$path = null;
		if (empty($uploads['error']) && is_string($uploads['basedir'] ?? null) && $uploads['basedir'] !== '' && $key !== null) {
			$path = $this->prepare(rtrim($uploads['basedir'], '/\\') . '/js-tools-private-' . $key);
		}
		return $this->root = ['path' => $path, 'location' => 'uploads', 'inside' => true];
	}

	private function key(): ?string {
		$key = get_option(self::KEY_OPTION);
		if (!is_string($key) || preg_match('/^[0-9a-f]{16}$/D', $key) !== 1) {
			// add_option is an atomic insert: concurrent first requests converge on one directory key.
			add_option(self::KEY_OPTION, bin2hex(random_bytes(8)), '', false);
			$key = get_option(self::KEY_OPTION);
		}
		return is_string($key) && preg_match('/^[0-9a-f]{16}$/D', $key) === 1 ? $key : null;
	}

	/**
	 * Sibling installations (production, staging clone, other sites) share this parent folder, so the name
	 * binds the per-site key and the WordPress directory: a clone copies the key but not the directory.
	 */
	private function outside(): ?string {
		$wordpress = realpath($this->wordpressDirectory);
		$parent = $wordpress === false ? false : realpath(dirname($wordpress));
		$key = $this->key();
		if ($parent === false || $key === null || $this->servesFiles($parent)) {
			return null;
		}
		$path = rtrim($parent, '/\\') . '/js-tools-private-' . substr(hash('sha256', $key . '|' . $wordpress), 0, 16);
		$documentRoot = wp_unslash($_SERVER['DOCUMENT_ROOT'] ?? '');
		// Without a known document root (CLI/system cron) the check is incomplete: only reuse a directory a web request accepted.
		$knownDocumentRoot = is_string($documentRoot) && $documentRoot !== '';
		if ($this->insideWebRoot($path) || (!$knownDocumentRoot && !is_dir($path))) {
			return null;
		}
		return $this->prepare($path);
	}

	/** Heuristic for a parent that is another site's document root, e.g. an addon domain inside public_html. */
	private function servesFiles(string $directory): bool {
		if (in_array(strtolower(basename($directory)), ['public_html', 'htdocs', 'httpdocs'], true)) {
			return true;
		}
		foreach (['index.php', 'index.html', 'index.htm', '.htaccess'] as $file) {
			if (is_file($directory . '/' . $file)) {
				return true;
			}
		}
		return false;
	}

	private function insideWebRoot(string $path): bool {
		$roots = [$this->wordpressDirectory];
		if (defined('WP_CONTENT_DIR')) {
			$roots[] = (string) WP_CONTENT_DIR;
		}
		$documentRoot = wp_unslash($_SERVER['DOCUMENT_ROOT'] ?? '');
		if (is_string($documentRoot) && $documentRoot !== '') {
			$roots[] = $documentRoot;
		}
		$candidate = rtrim(realpath($path) ?: $path, '/\\') . '/';
		foreach ($roots as $root) {
			$prefix = rtrim(realpath($root) ?: $root, '/\\') . '/';
			if (str_starts_with($candidate, $prefix)) {
				return true;
			}
		}
		return false;
	}

	/** Creates the directory and its deny files; null when it is not an absolute, writable directory. */
	private function prepare(string $path): ?string {
		if (preg_match('#^(/|[A-Za-z]:[\\\\/])#', $path) !== 1 || (!is_dir($path) && !wp_mkdir_p($path))) {
			return null;
		}
		$root = realpath($path);
		if ($root === false || !is_writable($root) || (!is_dir($root . '/galleries') && !wp_mkdir_p($root . '/galleries'))) {
			return null;
		}
		$files = self::PROTECTION + ['galleries/index.php' => self::PROTECTION['index.php']];
		foreach ($files as $name => $content) {
			$file = $root . '/' . $name;
			if ((!is_file($file) || file_get_contents($file) !== $content) && file_put_contents($file, $content, LOCK_EX) !== strlen($content)) {
				return null;
			}
		}
		return $root;
	}

	private function probe(string $root): string {
		$file = $root . '/galleries/probe-' . bin2hex(random_bytes(16)) . '.txt';
		$url = $this->publicUrl($file);
		if ($url === null) {
			return 'unverified';
		}
		$content = bin2hex(random_bytes(32));
		try {
			if (file_put_contents($file, $content, LOCK_EX) !== strlen($content)) {
				return 'unwritable';
			}
			$response = wp_remote_get($url, ['timeout' => 5, 'redirection' => 0, 'sslverify' => apply_filters('https_local_ssl_verify', false)]);
			if (is_wp_error($response)) {
				return 'unverified';
			}
			$code = (int) wp_remote_retrieve_response_code($response);
			if ($code >= 200 && $code < 300 && wp_remote_retrieve_body($response) === $content) {
				return 'exposed';
			}
			// Only an explicit denial proves the rules apply; a redirect, auth wall or CDN error proves nothing.
			return $code === 403 ? 'protected' : 'unverified';
		} finally {
			if (is_file($file)) {
				@unlink($file);
			}
		}
	}

	private function publicUrl(string $file): ?string {
		$uploads = wp_upload_dir();
		$map = [];
		if (empty($uploads['error']) && is_string($uploads['basedir'] ?? null) && is_string($uploads['baseurl'] ?? null)) {
			$map[] = [$uploads['basedir'], $uploads['baseurl']];
		}
		if (defined('WP_CONTENT_DIR')) {
			$map[] = [(string) WP_CONTENT_DIR, content_url()];
		}
		$map[] = [$this->wordpressDirectory, site_url()];
		$documentRoot = wp_unslash($_SERVER['DOCUMENT_ROOT'] ?? '');
		$home = wp_parse_url(home_url('/'));
		if (is_string($documentRoot) && $documentRoot !== '' && is_array($home) && isset($home['scheme'], $home['host'])) {
			$map[] = [$documentRoot, $home['scheme'] . '://' . $home['host'] . (isset($home['port']) ? ':' . $home['port'] : '')];
		}
		foreach ($map as [$directory, $url]) {
			$base = rtrim(realpath($directory) ?: $directory, '/\\') . '/';
			if (str_starts_with($file, $base)) {
				$relative = explode('/', substr($file, strlen($base)));
				return rtrim($url, '/') . '/' . implode('/', array_map('rawurlencode', $relative));
			}
		}
		return null;
	}

	private function removeTree(string $directory): bool {
		$entries = scandir($directory);
		if ($entries === false) {
			return false;
		}
		$removed = true;
		foreach (array_diff($entries, ['.', '..']) as $entry) {
			$path = $directory . '/' . $entry;
			$removed = (is_dir($path) && !is_link($path) ? $this->removeTree($path) : @unlink($path)) && $removed;
		}
		return @rmdir($directory) && $removed;
	}
}
