<?php

declare(strict_types=1);

/** Synthetic WordPress functions and gallery service doubles for isolated block render tests.
 * The doubles take the production class names so Block's constructor types resolve; they are
 * declared before autoloading in a separate PHPUnit process and never load the real services.
 */

namespace JSTools\Gallery {
	final class Galleries {
		/** @var list<array<string,mixed>> */
		public array $list = [];
		/** @var array<int,array<string,mixed>> */
		public array $galleries = [];
		public int $total = 0;
		public array $calls = [];
		public ?\Throwable $failure = null;

		public function publicList(): array {
			$this->calls[] = ['publicList'];
			if ($this->failure !== null) { throw $this->failure; }
			return $this->list;
		}

		public function publicGallery(int $id): ?array {
			$this->calls[] = ['publicGallery', $id];
			if ($this->failure !== null) { throw $this->failure; }
			return $this->galleries[$id] ?? null;
		}

		public function publicPhotos(int $id, int $page, int $perPage): array {
			$this->calls[] = ['publicPhotos', $id, $page, $perPage];
			if ($page > 100000) { throw new \InvalidArgumentException('Invalid photo page.'); }
			$photos = [];
			for ($index = ($page - 1) * $perPage; $index < min($this->total, $page * $perPage); $index++) {
				$uuid = sprintf('00000000-0000-4000-8000-%012d', $index + 1);
				$photos[] = ['id' => $index + 1, 'uuid' => $uuid, 'width' => 2048, 'height' => 1365, 'thumbWidth' => 480, 'thumbHeight' => 320, 'takenAt' => '2026-06-01T10:00:00Z', 'sourceHash' => str_repeat('a', 64),
					'thumbUrl' => 'https://test-only.invalid/?js-tools-photo=' . $uuid . '&size=thumb', 'webUrl' => 'https://test-only.invalid/?js-tools-photo=' . $uuid . '&size=web', 'downloadUrl' => 'https://test-only.invalid/?js-tools-photo=' . $uuid . '&size=web&download=1'];
			}
			return ['photos' => $photos, 'total' => $this->total];
		}
	}

	final class Access {
		public bool $viewable = false;
		public array $checked = [];

		public function canView(array $gallery): bool {
			$this->checked[] = $gallery;
			return $this->viewable;
		}
	}
}

namespace {
	require_once __DIR__ . '/constants.php';

	final class GalleryTestState {
		public static bool $admin = false;
		public static array $scripts = [];
		public static array $styles = [];
		public static array $blocks = [];
		public static array $actions = [];
		public static int $nocache = 0;
	}

	function __(string $value, string $domain): string { return $value; }
	function _n(string $single, string $plural, int $number, string $domain): string { return $number === 1 ? $single : $plural; }
	function esc_html__(string $value, string $domain): string { return esc_html($value); }
	function esc_attr__(string $value, string $domain): string { return esc_html($value); }
	function esc_html(string $value): string { return htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'); }
	function esc_attr(string $value): string { return esc_html($value); }
	function esc_url(string $value): string { return esc_html($value); }
	function number_format_i18n(int $number): string { return number_format($number, 0, '.', "'"); }
	function wp_json_encode(mixed $value): string|false { return json_encode($value); }
	function wp_unslash(mixed $value): mixed { return $value; }
	function urlencode_deep(mixed $value): mixed { return is_array($value) ? array_map('urlencode_deep', $value) : urlencode((string) $value); }
	function get_block_wrapper_attributes(array $attributes): string { return 'class="wp-block-js-tools-galleries ' . esc_attr($attributes['class']) . '"'; }
	function nocache_headers(): void { ++GalleryTestState::$nocache; }
	function add_action(string $hook, callable $callback, int $priority = 10): void { GalleryTestState::$actions[$hook][] = $callback; }
	function is_admin(): bool { return GalleryTestState::$admin; }
	function get_option(string $key): string { return $key === 'date_format' ? 'j. F Y' : 'H:i'; }
	function wp_date(string $format, int $timestamp, DateTimeZone $zone): string { return (new DateTimeImmutable('@' . $timestamp))->setTimezone($zone)->format($format); }
	function get_queried_object_id(): int { return 5; }
	function get_permalink(int $id): string|false { return $id === 5 ? 'https://test-only.invalid/fotos/' : false; }
	function home_url(string $path = ''): string { return 'https://test-only.invalid' . $path; }
	function admin_url(string $path = ''): string { return 'https://test-only.invalid/wp-admin/' . $path; }
	function wp_unique_id(string $prefix = ''): string { static $id = 0; return $prefix . ++$id; }

	/** Mirrors WordPress: existing query args are re-encoded, new values are used verbatim, false removes. */
	function add_query_arg(array $args, string $url): string {
		[$base, $query] = array_pad(explode('?', $url, 2), 2, '');
		parse_str($query, $existing);
		$merged = array_merge(urlencode_deep($existing), $args);
		$parts = [];
		foreach ($merged as $key => $value) {
			if ($value === false) { continue; }
			$parts[] = $key . '=' . $value;
		}
		return $base . ($parts === [] ? '' : '?' . implode('&', $parts));
	}

	function wp_register_script(string $handle, string $src, array $deps, string $version, bool $footer): void { GalleryTestState::$scripts[$handle] = $src; }
	function wp_set_script_translations(string $handle, string $domain, string $path): void {}
	function wp_register_style(string $handle, string $src, array $deps, string $version): void { GalleryTestState::$styles[$handle] = $src; }
	function register_block_type(string $path, array $args): void { GalleryTestState::$blocks[$path] = $args; }
}
