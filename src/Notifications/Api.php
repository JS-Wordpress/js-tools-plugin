<?php

declare(strict_types=1);

namespace JSTools\Notifications;

use JSTools\Contact\Failure;
use JSTools\Contact\Settings;
use JSTools\RestApi;

final class Api {
	public function __construct(private readonly \wpdb $db, private readonly Schema $schema, private readonly RestApi $api) {}

	public function register(): void {
		$permission = function (\WP_REST_Request $request): bool|\WP_Error {
			$allowed = $this->api->permission($request, 'js_tools_access_workspace');
			return $allowed === true && Settings::member(get_current_user_id()) === null
				? new \WP_Error('js_tools_push_forbidden', __('Current team membership is required.', 'js-tools'), ['status' => 403]) : $allowed;
		};
		register_rest_route(RestApi::NAMESPACE, '/notifications/push', [
			['methods' => 'GET', 'permission_callback' => $permission, 'callback' => [$this, 'get']],
			['methods' => 'POST', 'permission_callback' => $permission, 'callback' => [$this, 'subscribe']],
		]);
		register_rest_route(RestApi::NAMESPACE, '/notifications/push/key', ['methods' => 'POST', 'permission_callback' => $permission, 'callback' => [$this, 'key']]);
		register_rest_route(RestApi::NAMESPACE, '/notifications/push/(?P<id>[1-9][0-9]*)', ['methods' => 'DELETE', 'permission_callback' => $permission, 'callback' => [$this, 'delete']]);
	}

	public function get(): \WP_REST_Response|\WP_Error {
		return $this->run(function (int $userId): array {
			$keys = (new Vapid($this->db))->read();
			$rows = [];
			if ($this->schema->isReady()) {
				$table = $this->schema->table('subscriptions');
				$rows = $this->rows($this->db->prepare("SELECT id,endpoint_hash,created_at FROM {$table} WHERE user_id = %d ORDER BY id LIMIT 10", $userId));
			} elseif ((int) get_option('js_tools_notification_schema_version', 0) !== 0) {
				throw Failure::storage();
			}
			return ['publicKey' => $keys['publicKey'] ?? null, 'subscriptions' => array_map([$this, 'metadata'], $rows), 'enabled' => $rows !== []];
		});
	}

	public function key(): \WP_REST_Response|\WP_Error {
		return $this->run(function (): array {
			if (!$this->schema->ensure()) {
				throw Failure::storage();
			}
			return ['publicKey' => (new Vapid($this->db))->generate()];
		});
	}

	public function subscribe(\WP_REST_Request $request): \WP_REST_Response|\WP_Error {
		return $this->run(function (int $userId) use ($request): array {
			$body = $request->get_json_params();
			if (strlen($request->get_body()) > 4096 || !str_starts_with(ltrim($request->get_body()), '{') || !is_array($body) || !isset($body['endpoint'], $body['keys']) || !is_string($body['endpoint']) || !is_array($body['keys'])) {
				throw new \InvalidArgumentException(__('A browser push subscription is required.', 'js-tools'));
			}
			Endpoint::destination($body['endpoint']);
			$keys = Endpoint::keys($body['keys']);
			if (!$this->schema->ensure()) {
				throw Failure::storage();
			}
			(new Vapid($this->db))->generate();
			$table = $this->schema->table('subscriptions');
			$hash = hash('sha256', $body['endpoint']);
			$lock = 'js_push_owner_' . substr(hash('sha256', $table . ':' . $userId), 0, 45);
			if ((string) $this->db->get_var($this->db->prepare('SELECT GET_LOCK(%s, 5)', $lock)) !== '1') {
				throw Failure::storage();
			}
			try {
				$existing = $this->rows($this->db->prepare("SELECT id,user_id,endpoint_hash,created_at FROM {$table} WHERE endpoint_hash = %s LIMIT 1", $hash));
				if ($existing !== [] && (int) $existing[0]['user_id'] !== $userId) {
					throw new Failure(409, __('This device subscription belongs to another account.', 'js-tools'));
				}
				if ($existing !== []) {
					$written = $this->db->query($this->db->prepare("UPDATE {$table} SET p256dh = %s,auth = %s WHERE id = %d AND user_id = %d AND IS_USED_LOCK(%s) = CONNECTION_ID()", $keys['p256dh'], $keys['auth'], (int) $existing[0]['id'], $userId, $lock));
					if ($written === false || (string) $this->db->get_var($this->db->prepare('SELECT IS_USED_LOCK(%s) = CONNECTION_ID()', $lock)) !== '1') {
						throw Failure::storage();
					}
				} else {
					$count = $this->db->get_var($this->db->prepare("SELECT COUNT(*) FROM {$table} WHERE user_id = %d", $userId));
					if ($this->db->last_error !== '') {
						throw Failure::storage();
					}
					if ((int) $count >= 10) {
						throw new Failure(409, __('Remove a saved device before adding another (maximum 10).', 'js-tools'));
					}
					$written = $this->db->query($this->db->prepare("INSERT INTO {$table} (user_id,endpoint_hash,endpoint,p256dh,auth,created_at) SELECT %d,%s,%s,%s,%s,UTC_TIMESTAMP() WHERE IS_USED_LOCK(%s) = CONNECTION_ID()", $userId, $hash, $body['endpoint'], $keys['p256dh'], $keys['auth'], $lock));
					if ($written !== 1) {
						throw Failure::storage();
					}
				}
				$saved = $this->rows($this->db->prepare("SELECT id,endpoint_hash,created_at,p256dh,auth FROM {$table} WHERE endpoint_hash = %s AND user_id = %d LIMIT 1", $hash, $userId));
				if (count($saved) !== 1 || $saved[0]['p256dh'] !== $keys['p256dh'] || $saved[0]['auth'] !== $keys['auth']) {
					throw Failure::storage();
				}
				return $this->metadata($saved[0]);
			} finally {
				$this->db->get_var($this->db->prepare('SELECT RELEASE_LOCK(%s)', $lock));
			}
		});
	}

	public function delete(\WP_REST_Request $request): \WP_REST_Response|\WP_Error {
		return $this->run(function (int $userId) use ($request): array {
			$id = filter_var($request->get_param('id'), FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
			if ($id === false) {
				throw new \InvalidArgumentException(__('Invalid subscription ID.', 'js-tools'));
			}
			if (!$this->schema->ensure()) {
				throw Failure::storage();
			}
			$table = $this->schema->table('subscriptions');
			$written = $this->db->query($this->db->prepare("DELETE FROM {$table} WHERE id = %d AND user_id = %d", $id, $userId));
			if ($written === false) {
				throw Failure::storage();
			}
			if ($written !== 1) {
				throw new Failure(404, __('Device subscription not found.', 'js-tools'));
			}
			if ($this->rows($this->db->prepare("SELECT id FROM {$table} WHERE id = %d AND user_id = %d LIMIT 1", $id, $userId)) !== []) {
				throw Failure::storage();
			}
			return ['deleted' => true];
		});
	}

	/** @param array<string,mixed> $row @return array{id:int,endpointHash:string,createdAt:string} */
	public function metadata(array $row): array {
		return ['id' => (int) $row['id'], 'endpointHash' => $row['endpoint_hash'], 'createdAt' => $row['created_at']];
	}

	/** @return list<array<string,mixed>> */
	private function rows(string $sql): array {
		$rows = $this->db->get_results($sql, ARRAY_A);
		if (!is_array($rows) || $this->db->last_error !== '') {
			throw Failure::storage();
		}
		return $rows;
	}

	/** @param callable(int):array<mixed> $operation */
	private function run(callable $operation): \WP_REST_Response|\WP_Error {
		$previous = $this->db->suppress_errors();
		try {
			$id = get_current_user_id();
			if (Settings::member($id) === null) {
				throw new Failure(403, __('Current team membership is required.', 'js-tools'));
			}
			return new \WP_REST_Response($operation($id));
		} catch (Failure $error) {
			return new \WP_Error('js_tools_push_' . $error->status, $error->getMessage(), ['status' => $error->status]);
		} catch (\InvalidArgumentException $error) {
			return new \WP_Error('js_tools_push_invalid', $error->getMessage(), ['status' => 400]);
		} catch (\Throwable) {
			return new \WP_Error('js_tools_push_unavailable', __('Push subscriptions are temporarily unavailable.', 'js-tools'), ['status' => 503]);
		} finally {
			$this->db->suppress_errors($previous);
		}
	}
}
