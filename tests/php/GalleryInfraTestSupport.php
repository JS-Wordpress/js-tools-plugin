<?php

declare(strict_types=1);

/**
 * Doubles for Gallery Storage/Images/Access/Delivery. Every namespaced function is guarded because
 * sibling Gallery test support files share the JSTools\Gallery namespace within one PHPUnit process.
 * Only synthetic fixtures; no WordPress, web server or database is loaded.
 */
namespace {
	final class GalleryInfraState {
		/** @var list<array{string,string,array<string,mixed>}> */
		public static array $cookies = [];
		/** @var list<array{string,array<string,mixed>}> */
		public static array $requests = [];
		public static ?\Closure $remote = null;
		/** @var array<string,list<array{callable,int}>> */
		public static array $actions = [];
		/** @var array<string,array{int,string}> */
		public static array $events = [];
		/** @var list<array{int|string,string}> */
		public static array $evictions = [];
		public static string $tempDir = '';
		public static int $maxUpload = 64 * 1024 * 1024;
		public static string $uploadBase = '';
		public static string $uploadUrl = 'https://test-only.invalid/wp-content/uploads';
		public static bool $uploadError = false;
		public static ?string $failSaveFor = null;
		public static bool $ssl = false;
		public static string $now = '2026-12-10 12:00:00';
		public static bool $setcookieResult = true;

		public static function reset(): void {
			self::$cookies = [];
			self::$requests = [];
			self::$remote = null;
			self::$actions = [];
			self::$events = [];
			self::$evictions = [];
			self::$tempDir = '';
			self::$maxUpload = 64 * 1024 * 1024;
			self::$uploadBase = '';
			self::$uploadError = false;
			self::$failSaveFor = null;
			self::$ssl = false;
			self::$setcookieResult = true;
			$_COOKIE = [];
		}

		public static function scratch(string $name): string {
			$directory = sys_get_temp_dir() . '/js-tools-gallery-test-' . $name . '-' . bin2hex(random_bytes(6));
			mkdir($directory, 0777, true);
			return realpath($directory);
		}

		public static function remove(string $path): void {
			if (is_link($path) || is_file($path)) {
				unlink($path);
				return;
			}
			if (!is_dir($path)) {
				return;
			}
			foreach (array_diff(scandir($path), ['.', '..']) as $entry) {
				self::remove($path . '/' . $entry);
			}
			chmod($path, 0777);
			rmdir($path);
		}
	}
}

namespace JSTools\Gallery {
	if (!class_exists(Schema::class)) {
		/** Contract stand-in only while the real Schema is absent; the real class wins via autoload. */
		final class Schema {
			public function __construct(private readonly \wpdb $db) {}
			public function table(string $name): string {
				return $this->db->prefix . match ($name) {
					'galleries' => 'js_tools_galleries',
					'photos' => 'js_tools_gallery_photos',
					'limits' => 'js_tools_gallery_limits',
				};
			}
			public function ensure(): bool { return true; }
		}
	}

	if (!function_exists(__NAMESPACE__ . '\\__')) { function __(string $text, string $domain = 'default'): string { return $text; } }
	if (!function_exists(__NAMESPACE__ . '\\get_option')) { function get_option(string $name, mixed $default = false): mixed { return \TestState::$options[$name] ?? $default; } }
	if (!function_exists(__NAMESPACE__ . '\\update_option')) { function update_option(string $name, mixed $value, bool|string|null $autoload = null): bool { \TestState::$options[$name] = $value; return true; } }
	if (!function_exists(__NAMESPACE__ . '\\add_option')) {
		function add_option(string $name, mixed $value = '', string $deprecated = '', bool|string|null $autoload = null): bool {
			if (array_key_exists($name, \TestState::$options)) { return false; }
			\TestState::$options[$name] = $value;
			return true;
		}
	}
	if (!function_exists(__NAMESPACE__ . '\\apply_filters')) { function apply_filters(string $name, mixed $value, mixed ...$args): mixed { return $value; } }
	if (!function_exists(__NAMESPACE__ . '\\wp_salt')) { function wp_salt(string $scheme = 'auth'): string { return 'synthetic-gallery-test-salt'; } }
	if (!function_exists(__NAMESPACE__ . '\\wp_unslash')) { function wp_unslash(mixed $value): mixed { return is_string($value) ? stripslashes($value) : $value; } }
	if (!function_exists(__NAMESPACE__ . '\\wp_validate_auth_cookie')) { function wp_validate_auth_cookie(string $cookie = '', string $scheme = ''): int|false { return $cookie === 'synthetic-logged-in' ? \TestState::$cookieUser : false; } }
	if (!function_exists(__NAMESPACE__ . '\\wp_cache_delete')) {
		function wp_cache_delete(int|string $key, string $group = ''): bool {
			\GalleryInfraState::$evictions[] = [$key, $group];
			if ($group === 'user_meta' && \TestState::$userMetaCache !== null) { unset(\TestState::$userMetaCache[$key]); }
			return true;
		}
	}
	if (!function_exists(__NAMESPACE__ . '\\get_userdata')) { function get_userdata(int $id): object|false { return \JSTools\Team\get_userdata($id); } }
	if (!function_exists(__NAMESPACE__ . '\\is_ssl')) { function is_ssl(): bool { return \GalleryInfraState::$ssl; } }
	if (!function_exists(__NAMESPACE__ . '\\setcookie')) {
		/** @param array<string,mixed> $options */
		function setcookie(string $name, string $value = '', array $options = []): bool {
			\GalleryInfraState::$cookies[] = [$name, $value, $options];
			return \GalleryInfraState::$setcookieResult;
		}
	}
	if (!function_exists(__NAMESPACE__ . '\\is_wp_error')) { function is_wp_error(mixed $value): bool { return $value instanceof \WP_Error; } }
	if (!function_exists(__NAMESPACE__ . '\\wp_mkdir_p')) { function wp_mkdir_p(string $path): bool { return is_dir($path) || @mkdir($path, 0777, true); } }
	if (!function_exists(__NAMESPACE__ . '\\wp_upload_dir')) {
		/** @return array<string,mixed> */
		function wp_upload_dir(?string $time = null, bool $create = true, bool $refresh = false): array {
			return ['basedir' => \GalleryInfraState::$uploadBase, 'baseurl' => \GalleryInfraState::$uploadUrl, 'error' => \GalleryInfraState::$uploadError ? 'Synthetic upload error' : false];
		}
	}
	if (!function_exists(__NAMESPACE__ . '\\site_url')) { function site_url(string $path = ''): string { return 'https://test-only.invalid/wp' . $path; } }
	if (!function_exists(__NAMESPACE__ . '\\content_url')) { function content_url(string $path = ''): string { return 'https://test-only.invalid/wp-content' . $path; } }
	if (!function_exists(__NAMESPACE__ . '\\home_url')) { function home_url(string $path = ''): string { return \TestState::$home . $path; } }
	if (!function_exists(__NAMESPACE__ . '\\wp_parse_url')) { function wp_parse_url(string $url, int $component = -1): mixed { return parse_url($url, $component); } }
	if (!function_exists(__NAMESPACE__ . '\\wp_remote_get')) {
		/** @param array<string,mixed> $args */
		function wp_remote_get(string $url, array $args = []): mixed {
			\GalleryInfraState::$requests[] = [$url, $args];
			$respond = \GalleryInfraState::$remote ?? static fn(): \WP_Error => new \WP_Error('http_request_failed', 'Synthetic transport failure', []);
			return $respond($url, $args);
		}
	}
	if (!function_exists(__NAMESPACE__ . '\\wp_remote_retrieve_response_code')) { function wp_remote_retrieve_response_code(mixed $response): int|string { return is_array($response) ? ($response['response']['code'] ?? '') : ''; } }
	if (!function_exists(__NAMESPACE__ . '\\wp_remote_retrieve_body')) { function wp_remote_retrieve_body(mixed $response): string { return is_array($response) ? (string) ($response['body'] ?? '') : ''; } }
	if (!function_exists(__NAMESPACE__ . '\\add_query_arg')) {
		/** WordPress semantics: values are NOT encoded by add_query_arg. @param array<string,string|int> $args */
		function add_query_arg(array $args, string $url): string {
			[$base, $fragment] = array_pad(explode('#', $url, 2), 2, null);
			[$path, $query] = array_pad(explode('?', $base, 2), 2, '');
			$pairs = [];
			foreach ($query === '' ? [] : explode('&', $query) as $pair) {
				[$key, $value] = array_pad(explode('=', $pair, 2), 2, '');
				$pairs[$key] = $value;
			}
			foreach ($args as $key => $value) { $pairs[$key] = (string) $value; }
			$built = implode('&', array_map(static fn(string $key, string $value): string => $key . '=' . $value, array_keys($pairs), $pairs));
			return $path . ($built === '' ? '' : '?' . $built) . ($fragment === null ? '' : '#' . $fragment);
		}
	}
	if (!function_exists(__NAMESPACE__ . '\\remove_query_arg')) {
		/** @param list<string> $keys */
		function remove_query_arg(array $keys, string $url): string {
			[$base, $fragment] = array_pad(explode('#', $url, 2), 2, null);
			[$path, $query] = array_pad(explode('?', $base, 2), 2, '');
			$kept = array_filter($query === '' ? [] : explode('&', $query), static fn(string $pair): bool => !in_array(explode('=', $pair, 2)[0], $keys, true));
			return $path . ($kept === [] ? '' : '?' . implode('&', $kept)) . ($fragment === null ? '' : '#' . $fragment);
		}
	}
	if (!function_exists(__NAMESPACE__ . '\\remove_accents')) { function remove_accents(string $text): string { return strtr($text, ['ä' => 'ae', 'ö' => 'oe', 'ü' => 'ue', 'é' => 'e', 'Ä' => 'Ae', 'Ö' => 'Oe']); } }
	if (!function_exists(__NAMESPACE__ . '\\add_action')) {
		function add_action(string $hook, callable $callback, int $priority = 10, int $arguments = 1): bool {
			\GalleryInfraState::$actions[$hook][] = [$callback, $priority];
			return true;
		}
	}
	if (!function_exists(__NAMESPACE__ . '\\wp_next_scheduled')) { function wp_next_scheduled(string $hook): int|false { return isset(\GalleryInfraState::$events[$hook]) ? \GalleryInfraState::$events[$hook][0] : false; } }
	if (!function_exists(__NAMESPACE__ . '\\wp_schedule_event')) {
		function wp_schedule_event(int $timestamp, string $recurrence, string $hook): bool {
			\GalleryInfraState::$events[$hook] = [$timestamp, $recurrence];
			return true;
		}
	}
	if (!function_exists(__NAMESPACE__ . '\\get_temp_dir')) { function get_temp_dir(): string { return \GalleryInfraState::$tempDir . '/'; } }
	if (!function_exists(__NAMESPACE__ . '\\wp_max_upload_size')) { function wp_max_upload_size(): int { return \GalleryInfraState::$maxUpload; } }
	if (!function_exists(__NAMESPACE__ . '\\wp_raise_memory_limit')) { function wp_raise_memory_limit(string $context = 'admin'): string|false { return false; } }
	if (!function_exists(__NAMESPACE__ . '\\current_time')) { function current_time(string $type): string { return \GalleryInfraState::$now; } }
	if (!function_exists(__NAMESPACE__ . '\\wp_get_image_editor')) {
		function wp_get_image_editor(string $path): object {
			$details = @getimagesize($path);
			$image = match (is_array($details) ? $details['mime'] : '') {
				'image/jpeg' => @imagecreatefromjpeg($path),
				'image/png' => @imagecreatefrompng($path),
				'image/webp' => function_exists('imagecreatefromwebp') ? @imagecreatefromwebp($path) : false,
				default => false,
			};
			return $image instanceof \GdImage ? new GalleryGdEditor($path, $image) : new \WP_Error('invalid_image', 'Synthetic decode failure', []);
		}
	}

	/** Minimal GD-backed stand-in for WP_Image_Editor_GD: real pixels and real JPEG encoding. */
	final class GalleryGdEditor {
		private int $quality = 90;
		public function __construct(private readonly string $file, private \GdImage $image) {}
		public function set_quality(int $quality): bool { $this->quality = $quality; return true; }
		public function maybe_exif_rotate(): bool {
			$exif = function_exists('exif_read_data') ? @exif_read_data($this->file) : false;
			$angle = match (is_array($exif) ? (int) ($exif['Orientation'] ?? 1) : 1) { 3 => 180, 6 => 270, 8 => 90, default => 0 };
			if ($angle === 0) { return false; }
			$this->image = imagerotate($this->image, $angle, 0);
			return true;
		}
		/** @return array{width:int,height:int} */
		public function get_size(): array { return ['width' => imagesx($this->image), 'height' => imagesy($this->image)]; }
		public function resize(int $maxWidth, int $maxHeight, bool $crop = false): bool|\WP_Error {
			$width = imagesx($this->image);
			$height = imagesy($this->image);
			$ratio = min($maxWidth / $width, $maxHeight / $height);
			if ($ratio >= 1) { return new \WP_Error('error_getting_dimensions', 'Could not calculate resized image dimensions', []); }
			$resized = imagecreatetruecolor(max(1, (int) round($width * $ratio)), max(1, (int) round($height * $ratio)));
			imagecopyresampled($resized, $this->image, 0, 0, 0, 0, imagesx($resized), imagesy($resized), $width, $height);
			$this->image = $resized;
			return true;
		}
		/** @return array<string,mixed>|\WP_Error */
		public function save(string $filename, string $mime): array|\WP_Error {
			if (\GalleryInfraState::$failSaveFor !== null && max(imagesx($this->image), imagesy($this->image)) <= (int) \GalleryInfraState::$failSaveFor) {
				return new \WP_Error('image_save_error', 'Synthetic save failure', []);
			}
			imagejpeg($this->image, $filename, $this->quality);
			return ['path' => $filename, 'file' => basename($filename), 'width' => imagesx($this->image), 'height' => imagesy($this->image), 'mime-type' => 'image/jpeg', 'filesize' => filesize($filename)];
		}
	}

	/** SQL-boundary double for the gallery tables only; NOT a native InnoDB locking test. */
	final class GalleryInfraDatabase extends \wpdb {
		/** @var array<int,array<string,mixed>> */
		public array $galleries = [];
		/** @var array<int,array<string,mixed>> */
		public array $photos = [];
		/** @var array<string,array{hits:int,window_start:int}> */
		public array $limits = [];
		/** @var list<string> */
		public array $sql = [];
		public int $connectionId = 7;
		public ?string $failOn = null;
		/** @var array<string,array{hits:int,window_start:int}>|null */
		private ?array $snapshot = null;

		private function observe(string $sql): bool {
			$this->sql[] = $sql;
			$this->last_error = '';
			if ($this->failOn !== null && str_contains($sql, $this->failOn)) {
				$this->last_error = 'Synthetic database failure';
				return false;
			}
			return true;
		}

		public function get_var(string $sql): mixed {
			if (!$this->observe($sql)) { return null; }
			if ($sql === 'SELECT CONNECTION_ID()') { return (string) $this->connectionId; }
			throw new \LogicException('Unexpected gallery scalar query: ' . $sql);
		}

		/** @return list<string>|null */
		public function get_col(string $sql): ?array {
			if (!$this->observe($sql)) { return null; }
			if (preg_match('/^SELECT id FROM test_only_js_tools_galleries$/', $sql) === 1) {
				return array_map('strval', array_keys($this->galleries));
			}
			throw new \LogicException('Unexpected gallery column query: ' . $sql);
		}

		public function get_row(string $sql, mixed $output): ?array {
			if (!$this->observe($sql)) { return null; }
			if (preg_match("/^SELECT hits,window_start FROM test_only_js_tools_gallery_limits WHERE bucket = '([0-9a-f]{64})' FOR UPDATE$/", $sql, $m) === 1) {
				$row = $this->limits[$m[1]] ?? null;
				return $row === null ? null : ['hits' => (string) $row['hits'], 'window_start' => (string) $row['window_start']];
			}
			if (preg_match('/^SELECT id,status,password_hash,password_revision FROM test_only_js_tools_galleries WHERE id = ([0-9]+)$/', $sql, $m) === 1) {
				$row = $this->galleries[(int) $m[1]] ?? null;
				return $row === null ? null : array_map('strval', array_intersect_key($row, array_flip(['id', 'status', 'password_hash', 'password_revision'])));
			}
			if (preg_match("/^SELECT p\\.id,p\\.gallery_id,g\\.title,g\\.status,g\\.password_revision,g\\.cover_photo_id FROM test_only_js_tools_gallery_photos p INNER JOIN test_only_js_tools_galleries g ON g\\.id = p\\.gallery_id WHERE p\\.uuid = '([^']*)'$/", $sql, $m) === 1) {
				foreach ($this->photos as $id => $photo) {
					$gallery = $this->galleries[$photo['gallery_id']] ?? null;
					if ($photo['uuid'] === $m[1] && $gallery !== null) {
						return ['id' => (string) $id, 'gallery_id' => (string) $photo['gallery_id'], 'title' => $gallery['title'], 'status' => $gallery['status'], 'password_revision' => (string) $gallery['password_revision'], 'cover_photo_id' => (string) ($gallery['cover_photo_id'] ?? 0)];
					}
				}
				return null;
			}
			throw new \LogicException('Unexpected gallery row query: ' . $sql);
		}

		public function query(string $sql): int|false {
			if (!$this->observe($sql)) { return false; }
			if ($sql === 'START TRANSACTION') { $this->snapshot = $this->limits; return 0; }
			if ($sql === 'COMMIT') { $this->snapshot = null; return 0; }
			if ($sql === 'ROLLBACK') {
				if ($this->snapshot !== null) { $this->limits = $this->snapshot; }
				$this->snapshot = null;
				return 0;
			}
			if (preg_match("/^INSERT INTO test_only_js_tools_gallery_limits \\(bucket,hits,window_start\\) SELECT '([0-9a-f]{64})',0,([0-9]+) WHERE CONNECTION_ID\\(\\) = ([0-9]+) ON DUPLICATE KEY UPDATE bucket = bucket$/", $sql, $m) === 1) {
				if ((int) $m[3] !== $this->connectionId || isset($this->limits[$m[1]])) { return 0; }
				$this->limits[$m[1]] = ['hits' => 0, 'window_start' => (int) $m[2]];
				return 1;
			}
			if (preg_match("/^UPDATE test_only_js_tools_gallery_limits SET hits = 1, window_start = ([0-9]+) WHERE bucket = '([0-9a-f]{64})' AND CONNECTION_ID\\(\\) = ([0-9]+)$/", $sql, $m) === 1) {
				if ((int) $m[3] !== $this->connectionId || !isset($this->limits[$m[2]])) { return 0; }
				$this->limits[$m[2]] = ['hits' => 1, 'window_start' => (int) $m[1]];
				return 1;
			}
			if (preg_match("/^UPDATE test_only_js_tools_gallery_limits SET hits = hits \\+ 1 WHERE bucket = '([0-9a-f]{64})' AND hits < ([0-9]+) AND CONNECTION_ID\\(\\) = ([0-9]+)$/", $sql, $m) === 1) {
				if ((int) $m[3] !== $this->connectionId || !isset($this->limits[$m[1]]) || $this->limits[$m[1]]['hits'] >= (int) $m[2]) { return 0; }
				++$this->limits[$m[1]]['hits'];
				return 1;
			}
			if (preg_match("/^UPDATE test_only_js_tools_gallery_limits SET hits = hits - 1 WHERE bucket = '([0-9a-f]{64})' AND hits > 0$/", $sql, $m) === 1) {
				if (!isset($this->limits[$m[1]]) || $this->limits[$m[1]]['hits'] < 1) { return 0; }
				--$this->limits[$m[1]]['hits'];
				return 1;
			}
			if (preg_match('/^DELETE FROM test_only_js_tools_gallery_limits WHERE window_start < ([0-9]+) LIMIT ([0-9]+)$/', $sql, $m) === 1) {
				$before = count($this->limits);
				$this->limits = array_filter($this->limits, static fn(array $row): bool => $row['window_start'] >= (int) $m[1]);
				return $before - count($this->limits);
			}
			throw new \LogicException('Unsupported gallery SQL: ' . $sql);
		}
	}
}
