<?php

declare(strict_types=1);

namespace JSTools\Contact;

use JSTools\RestApi;

final class Api {
	public function __construct(private readonly Inbox $inbox, private readonly Settings $settings, private readonly RestApi $api) {}

	public function register(): void {
		$access = fn(\WP_REST_Request $request): bool|\WP_Error => $this->api->permission($request, 'js_tools_access_workspace');

		register_rest_route(RestApi::NAMESPACE, '/inbox', ['methods' => 'GET', 'permission_callback' => $access, 'callback' => [$this, 'messages']]);
		register_rest_route(RestApi::NAMESPACE, '/inbox/(?P<id>[1-9][0-9]*)', ['methods' => 'GET', 'permission_callback' => $access, 'callback' => [$this, 'detail']]);
		register_rest_route(RestApi::NAMESPACE, '/inbox/(?P<id>[1-9][0-9]*)/state', ['methods' => 'POST', 'permission_callback' => $access, 'callback' => [$this, 'state']]);
	}

	public function getSettings(): \WP_REST_Response|\WP_Error {
		return $this->run(fn(): array => $this->settings->get());
	}

	public function saveSettings(\WP_REST_Request $request): \WP_REST_Response|\WP_Error {
		return $this->run(fn(): array => $this->settings->save($this->body($request)));
	}

	public function recipients(\WP_REST_Request $request): \WP_REST_Response|\WP_Error {
		return $this->run(function () use ($request): array {
			$search = $request->get_param('search') ?? '';
			if (!is_string($search)) {
				throw new \InvalidArgumentException(__('Invalid contact recipient search or pagination.', 'js-tools'));
			}
			return $this->settings->recipients($this->integer($request, 'page', 1, 100000), $this->integer($request, 'perPage', 20, 100), $search);
		});
	}

	public function submit(\WP_REST_Request $request): \WP_REST_Response|\WP_Error {
		return $this->run(function () use ($request): array {
			$submission = Submission::from($this->body($request));
			$remoteAddress = $_SERVER['REMOTE_ADDR'] ?? '';
			return $this->inbox->submit($submission, $this->settings, is_string($remoteAddress) ? $remoteAddress : '');
		});
	}

	public function messages(\WP_REST_Request $request): \WP_REST_Response|\WP_Error {
		return $this->run(function () use ($request): array {
			$status = $request->get_param('status') ?? 'all';
			if (!is_string($status)) {
				throw new \InvalidArgumentException(__('Invalid inbox filter or pagination.', 'js-tools'));
			}
			return $this->inbox->page(get_current_user_id(), $status, $this->integer($request, 'page', 1, 100000), $this->integer($request, 'perPage', 20, 100));
		});
	}

	public function detail(\WP_REST_Request $request): \WP_REST_Response|\WP_Error {
		return $this->run(fn(): array => $this->inbox->detail(get_current_user_id(), $this->integer($request, 'id', 0, PHP_INT_MAX)));
	}

	public function state(\WP_REST_Request $request): \WP_REST_Response|\WP_Error {
		return $this->run(function () use ($request): array {
			$body = $this->body($request);
			if (!isset($body['revision'], $body['status']) || !is_int($body['revision']) || !is_string($body['status'])) {
				throw new \InvalidArgumentException(__('Choose a valid inbox status and positive revision.', 'js-tools'));
			}
			return $this->inbox->state(get_current_user_id(), $this->integer($request, 'id', 0, PHP_INT_MAX), $body['revision'], $body['status']);
		});
	}

	/** @return array<string,mixed> */
	private function body(\WP_REST_Request $request): array {
		if (strlen($request->get_body()) > 32768) {
			throw new Failure(413, __('The contact request is too large.', 'js-tools'));
		}
		$body = $request->get_json_params();
		if (!is_array($body) || !str_starts_with(ltrim($request->get_body()), '{')) {
			throw new \InvalidArgumentException(__('A JSON object is required.', 'js-tools'));
		}
		return $body;
	}

	private function integer(\WP_REST_Request $request, string $key, int $default, int $maximum): int {
		$value = $request->get_param($key) ?? $default;
		if ((!is_string($value) && !is_int($value)) || preg_match('/\A[1-9][0-9]*\z/', (string) $value) !== 1) {
			throw new \InvalidArgumentException(__('Invalid contact pagination or message ID.', 'js-tools'));
		}
		$integer = filter_var($value, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => $maximum]]);
		if ($integer === false) {
			throw new \InvalidArgumentException(__('Invalid contact pagination or message ID.', 'js-tools'));
		}
		return $integer;
	}

	/** @param callable():array<mixed> $operation */
	private function run(callable $operation): \WP_REST_Response|\WP_Error {
		try {
			return new \WP_REST_Response($operation());
		} catch (Failure $error) {
			if ($error->status === 429) {
				$response = new \WP_REST_Response(['code' => 'js_tools_contact_throttled', 'message' => $error->getMessage(), 'data' => ['status' => 429]], 429);
				$response->header('Retry-After', (string) $error->retryAfter);
				return $response;
			}
			return new \WP_Error('js_tools_contact_' . $error->status, $error->getMessage(), ['status' => $error->status]);
		} catch (\InvalidArgumentException $error) {
			return new \WP_Error('js_tools_contact_invalid', $error->getMessage(), ['status' => 400]);
		}
	}
}
