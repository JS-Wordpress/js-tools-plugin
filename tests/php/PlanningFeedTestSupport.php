<?php

declare(strict_types=1);

/** Standalone SQL/WordPress boundary doubles, loaded only in isolated PHPUnit processes.
 * Schema verification is bypassed explicitly; this is not native WordPress/MySQL integration.
 */
define('ARRAY_A', 'ARRAY_A');
define('LOGGED_IN_COOKIE', 'test_cookie');

final class FeedTestState {
	public static int $actor = 12;
	public static array $roles = [12 => ['administrator'], 13 => ['subscriber']];
	public static array $hooks = [];
	public static array $routes = [];
}
class WP_User {
	public function __construct(public int $ID = 0, public array $roles = []) {}
}
class WP_Error {
	public function __construct(public string $code, public string $message, public array $data) {}
}
class WP_REST_Request {
	public function __construct(public string $method = 'GET', public string $route = '/js-tools/v1/calendars/1/feed.ics', public array $params = ['id' => 1]) {}
	public function get_param(string $key): mixed { return $this->params[$key] ?? null; }
	public function get_method(): string { return $this->method; }
	public function get_route(): string { return $this->route; }
	public function get_header(string $name): string { return 'test_nonce'; }
}
class WP_HTTP_Response {
	public function __construct(public mixed $data = null, public int $status = 200, public array $headers = []) {}
	public function get_data(): mixed { return $this->data; }
	public function get_status(): int { return $this->status; }
	public function get_headers(): array { return $this->headers; }
	public function header(string $key, string $value): void { $this->headers[$key] = $value; }
}
class WP_REST_Response extends WP_HTTP_Response {}
class WP_REST_Server {}

function __(string $value, string $domain): string { return $value; }
function esc_html__(string $value, string $domain): string { return esc_html($value); }
function esc_attr__(string $value, string $domain): string { return esc_html($value); }
function esc_html(string $value): string { return htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'); }
function esc_attr(string $value): string { return esc_html($value); }
function esc_url(string $value): string { return esc_html($value); }
function get_block_wrapper_attributes(array $attributes): string { return 'class="' . esc_attr($attributes['class']) . '" style="padding:2rem' . (isset($attributes['style']) ? ';' . esc_attr($attributes['style']) : '') . '"'; }
function nocache_headers(): void {}
function get_option(string $key): string { return $key === 'date_format' ? 'Y-m-d' : 'H:i'; }
function wp_date(string $format, int $timestamp, DateTimeZone $zone): string { return (new DateTimeImmutable('@' . $timestamp))->setTimezone($zone)->format($format); }
function wp_timezone_string(): string { return 'Europe/Zurich'; }
function is_multisite(): bool { return false; }
function get_current_user_id(): int { return FeedTestState::$actor; }
function get_userdata(int $id): WP_User|false { return isset(FeedTestState::$roles[$id]) ? new WP_User($id, FeedTestState::$roles[$id]) : false; }
function is_user_logged_in(): bool { return FeedTestState::$actor > 0; }
function wp_validate_auth_cookie(string $cookie, string $type): int { return FeedTestState::$actor; }
function wp_unslash(string $value): string { return $value; }
function wp_verify_nonce(string $nonce, string $action): int { return 1; }
function rest_url(string $path): string { return 'https://calendar.invalid/?rest_route=/' . $path; }
function add_query_arg(string $key, string $value, string $url): string { return $url . '&' . $key . '=' . rawurlencode($value); }
function register_rest_route(string $namespace, string $route, array $args): void { FeedTestState::$routes[$namespace . $route] = $args; }
function add_filter(string $hook, callable $callback, int $priority = 10, int $args = 1): void { FeedTestState::$hooks[$hook] = [$callback, $priority, $args]; }

/** Bounded read/write model for the exact production SQL shapes, not a SQL engine. */
class wpdb {
	public string $prefix = 'synthetic_';
	public string $users = 'synthetic_users';
	public string $usermeta = 'synthetic_usermeta';
	public string $last_error = '';
	public bool $suppressed = false;
	public bool $lock = true;
	public bool $reconnectWrite = false;
	public bool $failReadback = false;
	public int $connection = 8;
	public int $writes = 0;
	public array $sql = [];
	public array $calendars = [];
	public array $events = [];
	public array $subscriptions = [];
	public ?Closure $afterEvents = null;
	public function suppress_errors(bool $value = true): bool { $old = $this->suppressed; $this->suppressed = $value; return $old; }
	public function get_blog_prefix(): string { return $this->prefix; }
	public function prepare(string $sql, mixed ...$args): string {
		foreach ($args as $arg) { $sql = preg_replace('/%[ds]/', is_int($arg) ? (string) $arg : "'" . str_replace("'", "''", $arg) . "'", $sql, 1); }
		return $sql;
	}
	public function get_var(string $sql): mixed {
		$this->sql[] = $sql;
		if ($sql === 'SELECT CONNECTION_ID()') { return $this->connection; }
		if (str_contains($sql, 'RELEASE_LOCK')) { return 1; }
		if (str_contains($sql, 'GET_LOCK')) { return (int) $this->lock; }
		if (preg_match('/CONNECTION_ID\(\) = (\d+)/', $sql, $m)) { return (int) ($this->connection === (int) $m[1] && $this->lock); }
		if (str_contains($sql, 'COUNT(*)')) { return count($this->visibleEvents($sql)); }
		throw new LogicException('Unexpected scalar query.');
	}
	public function get_row(string $sql, mixed $output): ?array {
		$this->sql[] = $sql;
		if (preg_match('/calendars WHERE id = (\d+)/', $sql, $m)) { return $this->calendars[(int) $m[1]] ?? null; }
		throw new LogicException('Unexpected row query.');
	}
	private function visibleEvents(string $sql): array {
		$events = array_filter($this->events, function (array $e) use ($sql): bool {
			if (str_contains($sql, "e.status IN ('published','cancelled')") && $e['status'] === 'draft') { return false; }
			if (str_contains($sql, "c.visibility = 'public'") && $this->calendars[$e['calendar_id']]['visibility'] !== 'public') { return false; }
			if (preg_match('/e.calendar_id = (\d+)/', $sql, $m) && $e['calendar_id'] !== (int) $m[1]) { return false; }
			return true;
		});
		usort($events, static fn(array $a, array $b): int => [$a['starts_at'], $a['id']] <=> [$b['starts_at'], $b['id']]);
		return array_values($events);
	}
	public function get_results(string $sql, mixed $output): array {
		$this->sql[] = $sql;
		if (str_contains($sql, 'SELECT m.meta_value')) {
			preg_match('/u.ID = (\d+)/', $sql, $m);
			$roles = FeedTestState::$roles[(int) $m[1]] ?? null;
			return $roles === null ? [] : [['meta_value' => serialize(array_fill_keys($roles, true))]];
		}
		if (str_contains($sql, 'calendar_subscriptions')) {
			if ($this->failReadback && $this->writes > 0) { return []; }
			return array_values(array_filter($this->subscriptions, static function (array $row) use ($sql): bool {
				foreach (['user_id', 'calendar_id', 'token_hash'] as $field) {
					if (preg_match('/' . $field . " = ('[^']*'|[0-9]+)/", $sql, $m) && (string) $row[$field] !== trim($m[1], "'")) { return false; }
				}
				return true;
			}));
		}
		if (str_contains($sql, 'SELECT e.*')) {
			$events = $this->visibleEvents($sql);
			if ($this->afterEvents) { ($this->afterEvents)($this); $this->afterEvents = null; }
			return $events;
		}
		if (str_contains($sql, 'SELECT * FROM synthetic_js_tools_calendars')) {
			return array_values(array_filter($this->calendars, static fn(array $c): bool => !str_contains($sql, "visibility = 'public'") || $c['visibility'] === 'public'));
		}
		throw new LogicException('Unexpected list query.');
	}
	public function query(string $sql): int|false {
		$this->sql[] = $sql;
		if (!$this->suppressed) { throw new LogicException('Secret-derived SQL errors must be suppressed.'); }
		if ($this->reconnectWrite) { ++$this->connection; $this->reconnectWrite = false; }
		preg_match('/CONNECTION_ID\(\) = (\d+)/', $sql, $guard);
		if (!$this->lock || !isset($guard[1]) || $this->connection !== (int) $guard[1]) { return 0; }
		++$this->writes;
		if (preg_match('/INSERT INTO .* SELECT (\d+),(\d+),\'([a-f0-9]{64})\'/s', $sql, $m)) {
			$this->subscriptions[$m[1] . ':' . $m[2]] = ['user_id' => (int) $m[1], 'calendar_id' => (int) $m[2], 'token_hash' => $m[3]];
			return 1;
		}
		if (preg_match('/WHERE user_id = (\d+) AND calendar_id = (\d+)/', $sql, $m)) {
			$key = $m[1] . ':' . $m[2];
			if (str_starts_with($sql, 'DELETE')) { $exists = isset($this->subscriptions[$key]); unset($this->subscriptions[$key]); return (int) $exists; }
			preg_match('/token_hash = \'([a-f0-9]{64})\'/', $sql, $hash);
			$this->subscriptions[$key]['token_hash'] = $hash[1];
			return 1;
		}
		throw new LogicException('Unexpected mutation.');
	}
}
