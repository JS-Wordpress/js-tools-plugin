<?php

declare(strict_types=1);

namespace JSTools\Planning;

use JSTools\Contact\Failure;
use JSTools\RestApi;
use JSTools\Team\RolePolicy;

final class Subscriptions {
	public function __construct(private readonly \wpdb $db, private readonly Schema $schema, private readonly Planning $planning, private readonly RestApi $rest) {}

	public function register(): void {
		register_rest_route(RestApi::NAMESPACE, '/planning/calendars/(?P<id>[1-9][0-9]*)/subscription', [
			'methods' => 'GET,POST,DELETE',
			'permission_callback' => fn(\WP_REST_Request $request): bool|\WP_Error => $this->rest->permission($request, 'js_tools_access_workspace'),
			'callback' => [$this, 'subscription'],
		]);
		register_rest_route(RestApi::NAMESPACE, '/calendars/(?P<id>[1-9][0-9]*)/feed\\.ics', ['methods' => 'GET', 'permission_callback' => '__return_true', 'callback' => [$this, 'feed']]);
		add_filter('rest_pre_serve_request', [$this, 'serve'], 10, 4);
		add_filter('rest_post_dispatch', [$this, 'headers'], 20, 3);
	}

	public function headers(\WP_HTTP_Response $response, \WP_REST_Server $server, \WP_REST_Request $request): \WP_HTTP_Response {
		if ($this->isFeed($request) || preg_match('~^/' . preg_quote(RestApi::NAMESPACE, '~') . '/planning/calendars/[1-9][0-9]*/subscription$~D', $request->get_route())) {
			$response->header('Cache-Control', 'private, no-store, max-age=0');
			$response->header('Referrer-Policy', 'no-referrer');
			$response->header('X-Content-Type-Options', 'nosniff');
		}
		return $response;
	}

	private function isFeed(\WP_REST_Request $request): bool {
		return preg_match('~^/' . preg_quote(RestApi::NAMESPACE, '~') . '/calendars/[1-9][0-9]*/feed\.ics$~D', $request->get_route()) === 1;
	}

	/** Only our successful calendar response bypasses WordPress JSON encoding. */
	public function serve(bool $served, \WP_HTTP_Response $response, \WP_REST_Request $request, \WP_REST_Server $server): bool {
		$headers = array_change_key_case($response->get_headers(), CASE_LOWER);
		if ($served || !$this->isFeed($request) || !in_array($request->get_method(), ['GET', 'HEAD'], true) || $response->get_status() !== 200 || ($headers['content-type'] ?? '') !== 'text/calendar; charset=utf-8' || !is_string($response->get_data())) {
			return $served;
		}
		if ($request->get_method() !== 'HEAD') { echo $response->get_data(); }
		return true;
	}

	public function feed(\WP_REST_Request $request): \WP_REST_Response {
		$previous = $this->db->suppress_errors(true);
		try {
			$id = $this->id($request);
			if (!$this->schema->ensure()) { throw Failure::storage(); }
			// Cookies never authorize this endpoint. A public calendar always uses the public projection.
			$calendar = $this->planning->calendar($id, false);
			$public = $calendar['visibility'] === 'public';
			if (!$public) {
				$token = $request->get_param('token');
				if (!is_string($token) || preg_match('/^[a-f0-9]{64}$/D', $token) !== 1) { throw new \InvalidArgumentException(); }
				$table = $this->schema->table('subscriptions');
				$rows = $this->rows($this->db->prepare("SELECT user_id,token_hash FROM {$table} WHERE calendar_id = %d AND token_hash = %s", $id, hash('sha256', $token)));
				if (count($rows) !== 1 || !hash_equals($rows[0]['token_hash'], hash('sha256', $token)) || !$this->ownerAllowed((int) $rows[0]['user_id'])) { throw new \InvalidArgumentException(); }
			}
			$events = $this->planning->feedEvents($id, $public);
			// Re-read visibility after event projection, so a concurrent public-to-internal edit fails closed.
			$calendar = $this->planning->calendar($id, $public);
			if (!$public && (!$this->ownerAllowed((int) $rows[0]['user_id']) || count($this->rows($this->db->prepare("SELECT user_id FROM {$table} WHERE calendar_id = %d AND token_hash = %s", $id, hash('sha256', $token)))) !== 1)) { throw new \InvalidArgumentException(); }
			return $this->response((new ICalendar())->serialize($calendar, $events), 200, ['Content-Type' => 'text/calendar; charset=utf-8']);
		} catch (\Throwable) {
			return $this->response(['code' => 'js_tools_feed_not_found', 'message' => __('Calendar not found.', 'js-tools'), 'data' => ['status' => 404]], 404);
		} finally {
			$this->db->suppress_errors($previous);
		}
	}

	public function subscription(\WP_REST_Request $request): \WP_REST_Response|\WP_Error {
		$permission = $this->rest->permission($request, 'js_tools_access_workspace');
		if ($permission instanceof \WP_Error) { return $permission; }
		$previous = $this->db->suppress_errors(true);
		try {
			$id = $this->id($request);
			$owner = get_current_user_id();
			if (!$this->ownerAllowed($owner)) { throw new Failure(403, __('You do not have permission to access this resource.', 'js-tools')); }
			if (!$this->schema->ensure()) { throw Failure::storage(); }
			$this->planning->calendar($id, false);
			$table = $this->schema->table('subscriptions');
			$select = $this->db->prepare("SELECT token_hash FROM {$table} WHERE user_id = %d AND calendar_id = %d", $owner, $id);
			if ($request->get_method() === 'GET') { return $this->response(['active' => count($this->rows($select)) === 1]); }
			if (!in_array($request->get_method(), ['POST', 'DELETE'], true)) { throw new Failure(405, __('Method not allowed.', 'js-tools')); }
			$lock = 'js_planning_edit_' . substr(hash('sha256', $this->schema->table('calendars')), 0, 40);
			if ((string) $this->db->get_var($this->db->prepare('SELECT GET_LOCK(%s, 5)', $lock)) !== '1' || $this->db->last_error !== '') { throw Failure::storage(); }
			$connection = (int) $this->db->get_var('SELECT CONNECTION_ID()');
			try {
				$this->guard($connection, $lock);
				if (!$this->ownerAllowed($owner)) { throw new Failure(403, __('You do not have permission to access this resource.', 'js-tools')); }
				$this->planning->calendar($id, false);
				if ($request->get_method() === 'DELETE') {
					$sql = $this->db->prepare("DELETE FROM {$table} WHERE user_id = %d AND calendar_id = %d AND CONNECTION_ID() = %d AND IS_USED_LOCK(%s) = CONNECTION_ID()", $owner, $id, $connection, $lock);
					if ($this->db->query($sql) === false) { throw Failure::storage(); }
					$this->guard($connection, $lock);
					if ($this->rows($select) !== []) { throw Failure::storage(); }
					return $this->response(['deleted' => true]);
				}
				$token = bin2hex(random_bytes(32));
				$hash = hash('sha256', $token);
				$exists = $this->rows($select) !== [];
				$sql = $exists
					? $this->db->prepare("UPDATE {$table} SET token_hash = %s,created_at = %s WHERE user_id = %d AND calendar_id = %d AND CONNECTION_ID() = %d AND IS_USED_LOCK(%s) = CONNECTION_ID()", $hash, gmdate('Y-m-d H:i:s'), $owner, $id, $connection, $lock)
					: $this->db->prepare("INSERT INTO {$table} (user_id,calendar_id,token_hash,created_at) SELECT %d,%d,%s,%s WHERE CONNECTION_ID() = %d AND IS_USED_LOCK(%s) = CONNECTION_ID()", $owner, $id, $hash, gmdate('Y-m-d H:i:s'), $connection, $lock);
				if ($this->db->query($sql) !== 1) { throw Failure::storage(); }
				$this->guard($connection, $lock);
				$rows = $this->rows($select);
				if (count($rows) !== 1 || !hash_equals($hash, $rows[0]['token_hash'])) { throw Failure::storage(); }
				$this->guard($connection, $lock);
				if (!$this->ownerAllowed($owner)) { throw new Failure(403, __('You do not have permission to access this resource.', 'js-tools')); }
				return $this->response(['url' => add_query_arg('token', $token, rest_url(RestApi::NAMESPACE . '/calendars/' . $id . '/feed.ics'))]);
			} finally {
				$this->db->get_var($this->db->prepare('SELECT RELEASE_LOCK(%s)', $lock));
			}
		} catch (Failure $error) {
			return $this->response(['code' => 'js_tools_subscription_unavailable', 'message' => __('Calendar subscription is unavailable. Please try again.', 'js-tools'), 'data' => ['status' => $error->status]], $error->status);
		} catch (\Throwable) {
			return $this->response(['code' => 'js_tools_subscription_unavailable', 'message' => __('Calendar subscription is unavailable. Please try again.', 'js-tools'), 'data' => ['status' => 503]], 503);
		} finally {
			$this->db->suppress_errors($previous);
		}
	}

	/** Read the account and site-specific canonical roles from storage, never a primed user cache. */
	private function ownerAllowed(int $owner): bool {
		if ($owner < 1) { return false; }
		$key = $this->db->get_blog_prefix() . 'capabilities';
		$extra = is_multisite() ? ' AND u.spam = 0 AND u.deleted = 0' : '';
		$rows = $this->rows($this->db->prepare("SELECT m.meta_value FROM {$this->db->users} u INNER JOIN {$this->db->usermeta} m ON m.user_id = u.ID WHERE u.ID = %d AND u.user_status = 0 AND m.meta_key = %s{$extra}", $owner, $key));
		if (count($rows) !== 1) { return false; }
		$roles = @unserialize($rows[0]['meta_value'], ['allowed_classes' => false]);
		if (!is_array($roles)) { return false; }
		foreach (array_merge(['administrator'], RolePolicy::ROLES) as $role) {
			if (($roles[$role] ?? false) === true) { return true; }
		}
		return false;
	}

	private function guard(int $connection, string $lock): void {
		if ($connection < 1 || (string) $this->db->get_var($this->db->prepare('SELECT CONNECTION_ID() = %d AND IS_USED_LOCK(%s) = CONNECTION_ID()', $connection, $lock)) !== '1' || $this->db->last_error !== '') { throw Failure::storage(); }
	}

	/** @return list<array<string,mixed>> */
	private function rows(string $sql): array {
		$rows = $this->db->get_results($sql, ARRAY_A);
		if (!is_array($rows) || $this->db->last_error !== '') { throw Failure::storage(); }
		return $rows;
	}

	private function id(\WP_REST_Request $request): int {
		$id = filter_var($request->get_param('id'), FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
		if ($id === false) { throw new Failure(404, __('Calendar not found.', 'js-tools')); }
		return $id;
	}

	/** @param mixed $data @param array<string,string> $headers */
	private function response(mixed $data, int $status = 200, array $headers = []): \WP_REST_Response {
		return new \WP_REST_Response($data, $status, array_merge($headers, ['Cache-Control' => 'private, no-store, max-age=0', 'Referrer-Policy' => 'no-referrer', 'X-Content-Type-Options' => 'nosniff']));
	}
}
