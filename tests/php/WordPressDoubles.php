<?php

/** Synthetic in-memory WordPress/database doubles. No real WordPress or database is loaded. */
namespace {
	require_once __DIR__ . '/constants.php';

	final class TestState {
		public static array $access = [12 => true, 13 => false];
		public static array $options = ['js_tools_schema_version' => 4];
		public static string $home = 'https://test-only.invalid/subdirectory';
		public static string $workspacePath = 'intern';
		public static bool $pageConflict = false;
		public static int $currentUser = 12;
		public static int|false $cookieUser = 12;
		public static array $capabilities = ['js_tools_access_workspace' => true];
		public static string $locale = 'de_DE';
		public static array $userQueries = [];
		public static array $imageUrlSizes = [];
		public static array $globalColors = [];
		public static array $scheduled = [];
		public static array $hooks = [];
		public static array $restRoutes = [];
		public static array $users = [];
		public static ?array $userMetaCache = null;
		public static ?\Closure $afterUserRead = null;
		public static array $roles = [];
		public static ?wpdb $installationDb = null;
		public static string $installationError = '';
	}

	function __return_false(): bool { return false; }

	function dbDelta(string $sql): array {
		TestState::$installationDb->last_error = TestState::$installationError;
		if (TestState::$installationError === '' && str_contains($sql, 'team_role varchar(32) DEFAULT NULL')) {
			TestState::$installationDb->teamRoleColumn = true;
			foreach (TestState::$installationDb->rows as &$row) {
				$row += ['team_role' => null, 'picture_id' => 0];
			}
		}
		if (TestState::$installationError === '' && str_contains($sql, "picture_style varchar(12) NOT NULL DEFAULT 'circle'")) {
			TestState::$installationDb->pictureStyleColumn = true;
			foreach (TestState::$installationDb->rows as &$row) {
				$row += ['picture_style' => 'circle'];
			}
		}
		if (TestState::$installationError === '' && str_contains($sql, "card_color varchar(64) NOT NULL DEFAULT ''")) {
			TestState::$installationDb->cardColorColumn = true;
			foreach (TestState::$installationDb->rows as &$row) {
				$row += ['card_color' => ''];
			}
		}
		return [];
	}

	class WP_User {
		public string $display_name = 'Test-only Member';
		public array $caps;
		public function __construct(public int $ID = 0, public array $roles = []) {
			$this->caps = array_fill_keys($roles, true);
		}
		public function add_role(string $role): void {
			$this->roles[] = $role;
			$this->caps[$role] = true;
		}
		public function remove_cap(string $cap): void {
			unset($this->caps[$cap]);
			$this->roles = array_values(array_diff($this->roles, [$cap]));
		}
	}

	class WP_Role {
		public array $capabilities = [];
		public function add_cap(string $cap, bool $grant = true): void { $this->capabilities[$cap] = $grant; }
		public function remove_cap(string $cap): void { unset($this->capabilities[$cap]); }
	}

	class WP_User_Query {
		private array $ids;
		private int $total;
		public function __construct(array $args) {
			TestState::$userQueries[] = $args;
			$ids = array_keys(TestState::$users ?: TestState::$access);
			if (isset($args['role__in'])) {
				$ids = array_values(array_filter($ids, static function (int $id) use ($args): bool {
					$user = TestState::$users[$id] ?? new WP_User($id, (TestState::$access[$id] ?? false) ? ['js_tools_leiter'] : ['subscriber']);
					return array_intersect($user->roles, $args['role__in']) !== [] && array_intersect($user->roles, $args['role__not_in'] ?? []) === [];
				}));
			}
			$this->total = count($ids);
			$this->ids = array_slice($ids, $args['offset'] ?? 0, $args['number']);
		}
		public function get_results(): array {
			return $this->ids;
		}
		public function get_total(): int { return $this->total; }
	}

	class WP_REST_Request {
		public array $headers = [];
		public array $body = [];
		public array $params = [];
		public ?array $urlParams = null;
		public string $method = 'GET';
		public function get_param(string $key): mixed { return $this->params[$key] ?? null; }
		public function get_url_params(): array { return $this->urlParams ?? $this->params; }
		public function get_method(): string { return $this->method; }
		public function has_param(string $key): bool { return array_key_exists($key, $this->params); }
		public function get_file_params(): array { throw new \LogicException('File processing was reached unexpectedly.'); }
		public function get_json_params(): array {
			return $this->body;
		}
		public function get_header(string $name): ?string {
			return $this->headers[$name] ?? null;
		}
	}

	class WP_REST_Response {
		public array $headers = [];
		public function __construct(public array $data, public int $status = 200) {}
		public function header(string $key, string $value): void { $this->headers[$key] = $value; }
	}

	class WP_Error {
		public function __construct(public string $code, public string $message, public array $data) {}
	}

	class wpdb {
		public string $prefix = 'test_only_';
		public string $last_error = '';
		public array $rows = [];
		public bool $lockAvailable = true;
		public bool $validSchema = true;
		public bool $statusIndex = true;
		public bool $teamRoleColumn = true;
		public bool $pictureStyleColumn = true;
		public bool $cardColorColumn = true;
		public bool $roleSyncConflict = false;
		public bool $failWrite = false;
		public bool $failRead = false;
		public bool $race = false;
		public int $writes = 0;
		public int $releases = 0;
		public array $profileBatchSizes = [];
		public int $profileReads = 0;
		public ?\Closure $beforeProfileRead = null;
		public ?\Closure $beforeProfileInsert = null;

		public function get_charset_collate(): string {
			return 'test-only collation';
		}

		public function prepare(string $query, mixed ...$args): string {
			foreach ($args as $arg) {
				$query = preg_replace('/%[ds]/', is_int($arg) ? (string) $arg : "'" . str_replace("'", "''", $arg) . "'", $query, 1);
			}
			return $query;
		}

		public function get_var(string $sql): mixed {
			if (str_contains($sql, 'RELEASE_LOCK')) {
				++$this->releases;
				return 1;
			}
			return $this->lockAvailable ? 1 : 0;
		}

		public function get_results(string $sql, mixed $output): array {
			$this->last_error = '';
			if (str_starts_with($sql, 'SHOW COLUMNS')) {
				$fields = ['user_id' => 'bigint unsigned', 'display_name' => 'varchar(200)', 'bio' => 'text', 'status' => 'varchar(20)', 'revision' => 'bigint unsigned', 'picture_id' => 'bigint unsigned'];
				if ($this->teamRoleColumn) { $fields['team_role'] = 'varchar(32)'; }
				if ($this->pictureStyleColumn) { $fields['picture_style'] = 'varchar(12)'; }
				if ($this->cardColorColumn) { $fields['card_color'] = 'varchar(64)'; }
				return $this->validSchema ? array_map(static fn(string $name, string $type): array => ['Field' => $name, 'Type' => $type, 'Null' => $name === 'team_role' ? 'YES' : 'NO'], array_keys($fields), $fields) : [];
			}
			if (str_starts_with($sql, 'SHOW INDEX')) {
				return array_merge([['Key_name' => 'PRIMARY', 'Column_name' => 'user_id', 'Non_unique' => 0, 'Seq_in_index' => 1, 'Sub_part' => null]], $this->statusIndex ? [['Key_name' => 'status', 'Column_name' => 'status', 'Non_unique' => 1, 'Seq_in_index' => 1, 'Sub_part' => null]] : []);
			}
			if ($this->failRead) {
				$this->last_error = 'test-only read failure';
				return [];
			}
			$rows = array_values(array_filter($this->rows, static fn(array $row): bool => !str_contains($sql, "status = 'approved'") || $row['status'] === 'approved'));
			usort($rows, static fn(array $a, array $b): int => [$a['display_name'], $a['user_id']] <=> [$b['display_name'], $b['user_id']]);
			if (preg_match('/LIMIT ([0-9]+) OFFSET ([0-9]+)/', $sql, $matches)) {
				$rows = array_slice($rows, (int) $matches[2], (int) $matches[1]);
			}
			$this->profileBatchSizes[] = count($rows);
			return $rows;
		}

		public function query(string $sql): int|false {
			++$this->writes;
			if ($this->failWrite) {
				return false;
			}
			if (preg_match("/^UPDATE \\w+ SET team_role = '([^']*)', status = 'pending', revision = revision \\+ 1 WHERE user_id = ([0-9]+) AND revision = ([0-9]+) AND NOT \\(team_role <=> '([^']*)'\\)$/", $sql, $matches)) {
				$id = (int) $matches[2];
				if ($matches[1] !== $matches[4]) { throw new LogicException('Mismatched role predicate.'); }
				if ($this->roleSyncConflict || !isset($this->rows[$id]) || $this->rows[$id]['revision'] !== (int) $matches[3] || ($this->rows[$id]['team_role'] ?? null) === $matches[4]) { return 0; }
				$this->rows[$id]['team_role'] = $matches[1];
				$this->rows[$id]['status'] = 'pending';
				++$this->rows[$id]['revision'];
				return 1;
			}
			if (preg_match("/^INSERT INTO \\w+ \\(user_id, display_name, bio, status, revision, team_role\\) VALUES \\(([0-9]+), '((?:[^']|'')*)', '', 'pending', 1, '([^']*)'\\) ON DUPLICATE KEY UPDATE user_id = user_id$/", $sql, $matches)) {
				$id = (int) $matches[1];
				if ($this->beforeProfileInsert !== null) {
					$interleave = $this->beforeProfileInsert;
					$this->beforeProfileInsert = null;
					$interleave();
				}
				if (isset($this->rows[$id])) { return 0; }
				$this->rows[$id] = ['user_id' => $id, 'display_name' => str_replace("''", "'", $matches[2]), 'bio' => '', 'status' => 'pending', 'revision' => 1, 'picture_id' => 0, 'picture_style' => 'circle', 'card_color' => '', 'team_role' => $matches[3]];
				return 1;
			}
			throw new LogicException('Unsupported synthetic SQL: ' . $sql);
		}

		public function get_row(string $sql, mixed $output): ?array {
			if ($this->beforeProfileRead !== null) {
				$interleave = $this->beforeProfileRead;
				$this->beforeProfileRead = null;
				$interleave();
			}
			++$this->profileReads;
			$this->last_error = $this->failRead ? 'test-only read failure' : '';
			if ($this->failRead) { return null; }
			preg_match('/user_id = ([0-9]+)/', $sql, $matches);
			return $this->rows[(int) $matches[1]] ?? null;
		}

		public function update(string $table, array $data, array $where, array $formats, array $whereFormats): int|false {
			++$this->writes;
			if ($this->failWrite) {
				return false;
			}
			if ($this->race) {
				++$this->rows[$where['user_id']]['revision'];
			}
			foreach ($where as $key => $value) {
				if (($this->rows[$where['user_id']][$key] ?? null) !== $value) { return 0; }
			}
			$this->rows[$where['user_id']] = array_merge($this->rows[$where['user_id']], $data);
			return 1;
		}
	}
}

namespace JSTools {
	function register_rest_route(string $namespace, string $route, array $args): bool {
		\TestState::$restRoutes[$namespace . $route] = $args;
		return true;
	}
	function add_filter(string $hook, callable $callback, int $priority = 10, int $arguments = 1): void { \TestState::$hooks[$hook] = [$callback, $arguments]; }
	function wp_get_current_user(): \WP_User { return \JSTools\Team\wp_get_current_user(); }
	function get_bloginfo(string $key): string { return 'Test-only site'; }
	function admin_url(): string { return 'https://test-only.invalid/wp-admin/'; }
	function wp_logout_url(string $url): string { return 'https://test-only.invalid/logout'; }
	function get_userdata(int $id): \WP_User|false { return \JSTools\Team\get_userdata($id); }
	function user_can(\WP_User $user, string $cap): bool { return in_array('administrator', $user->roles, true); }
	function sanitize_text_field(string $value): string { return trim(strip_tags($value)); }
	function sanitize_textarea_field(string $value): string { return trim(strip_tags($value)); }
	function update_option(string $name, mixed $value, bool $autoload = false): bool {
		\TestState::$options[$name] = $value;
		return true;
	}
	function __(string $text, string $domain): string {
		return $text;
	}
	function get_user_locale(): string {
		return \TestState::$locale;
	}
	function is_user_logged_in(): bool {
		return \TestState::$currentUser > 0;
	}
	function wp_unslash(string $value): string {
		return stripslashes($value);
	}
	function wp_validate_auth_cookie(string $cookie, string $scheme): int|false {
		return \TestState::$cookieUser;
	}
	function get_current_user_id(): int {
		return \TestState::$currentUser;
	}
	function wp_verify_nonce(string $nonce, string $action): int|false {
		return $nonce === 'test-only-nonce' ? 1 : false;
	}
	function current_user_can(string $capability): bool {
		return \TestState::$capabilities[$capability] ?? false;
	}
	function apply_filters(string $name, mixed $value): mixed {
		return $name === 'js_tools_workspace_path' ? \TestState::$workspacePath : $value;
	}
	function home_url(string $path = ''): string {
		return \TestState::$home . $path;
	}
	function wp_parse_url(string $url, int $component): mixed {
		return parse_url($url, $component);
	}
	function trailingslashit(string $path): string {
		return rtrim($path, '/') . '/';
	}
	function get_page_by_path(string $path, string $output, string $type): ?object {
		return \TestState::$pageConflict ? (object) ['ID' => 42] : null;
	}
	function rest_url(string $path): string {
		return \TestState::$home . '/?rest_route=/' . $path;
	}
	function wp_create_nonce(string $action): string {
		return 'test-only-nonce';
	}
	function wp_json_encode(mixed $value, int $flags = 0): string|false {
		return json_encode($value, $flags);
	}
	function get_option(string $name, mixed $default = false): mixed {
		return \TestState::$options[$name] ?? $default;
	}
}

namespace JSTools\Team {
	function wp_get_global_settings(array $path): array {
		if ($path !== ['color']) { throw new \LogicException('Only global color settings are expected.'); }
		return \TestState::$globalColors;
	}
	function wp_get_attachment_image_url(int $id, string $size): string|false {
		\TestState::$imageUrlSizes[$id] = $size;
		return $id > 0 ? 'https://test-only.invalid/portraits/' . $id . '.jpg' : false;
	}
	function wp_get_current_user(): \WP_User { return get_userdata(\TestState::$currentUser) ?: new \WP_User(); }
	function add_filter(string $hook, callable $callback, int $priority = 10, int $arguments = 1): void { \TestState::$hooks[$hook] = [$callback, $arguments]; }
	function get_role(string $slug): ?\WP_Role { return \TestState::$roles[$slug] ?? null; }
	function add_role(string $slug, string $name, array $caps): \WP_Role {
		$role = new \WP_Role();
		$role->capabilities = $caps;
		return \TestState::$roles[$slug] = $role;
	}
	function remove_role(string $slug): void { unset(\TestState::$roles[$slug]); }
	function add_action(string $hook, callable $callback, int $priority = 10, int $arguments = 1): void {
		\TestState::$hooks[$hook] = [$callback, $arguments];
	}
	function get_option(string $name, mixed $default = false): mixed {
		return \TestState::$options[$name] ?? $default;
	}
	function update_option(string $name, mixed $value, bool $autoload = false): bool {
		\TestState::$options[$name] = $value;
		return true;
	}
	function wp_next_scheduled(string $hook): int|false {
		return \TestState::$scheduled[$hook] ?? false;
	}
	function wp_schedule_single_event(int $time, string $hook): bool {
		\TestState::$scheduled[$hook] = $time;
		return true;
	}
	function __(string $text, string $domain): string {
		return $text;
	}
	function sanitize_text_field(string $value): string {
		return trim(strip_tags($value));
	}
	function wp_cache_delete(int $id, string $group): bool {
		if ($group !== 'user_meta') { throw new \LogicException('Only targeted role metadata eviction is expected.'); }
		if (\TestState::$userMetaCache !== null) { unset(\TestState::$userMetaCache[$id]); }
		return true;
	}
	function get_userdata(int $id): object|false {
		$user = \TestState::$users[$id] ?? (isset(\TestState::$access[$id]) ? new \WP_User($id, \TestState::$access[$id] ? ['js_tools_leiter'] : ['subscriber']) : false);
		if ($user instanceof \WP_User && (\TestState::$userMetaCache !== null || \TestState::$afterUserRead !== null)) {
			$user = clone $user;
			if (\TestState::$userMetaCache !== null) {
				$user->roles = \TestState::$userMetaCache[$id] ??= $user->roles;
				$user->caps = array_fill_keys($user->roles, true);
			}
		}
		if (\TestState::$afterUserRead !== null) {
			(\TestState::$afterUserRead)($id);
		}
		return $user;
	}
	function user_can(int $id, string $capability): bool {
		return \TestState::$access[$id] ?? false;
	}
}
