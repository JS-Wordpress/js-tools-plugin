<?php

declare(strict_types=1);

namespace JSTools\Forms;

use JSTools\Contact\Failure;
use JSTools\Contact\Settings;
use JSTools\RestApi;

final class Api {
	public function __construct(private readonly Forms $forms, private readonly Settings $settings, private readonly RestApi $api) {}

	public function register(): void {
		$manage = fn(\WP_REST_Request $request): bool|\WP_Error => $this->api->permission($request, 'js_tools_manage_settings');
		register_rest_route(RestApi::NAMESPACE, '/forms', [
			['methods' => 'GET', 'permission_callback' => $manage, 'callback' => [$this, 'page']],
			['methods' => 'POST', 'permission_callback' => $manage, 'callback' => [$this, 'create']],
		]);
		register_rest_route(RestApi::NAMESPACE, '/forms/recipients', ['methods' => 'GET', 'permission_callback' => $manage, 'callback' => [$this, 'recipients']]);
		register_rest_route(RestApi::NAMESPACE, '/forms/(?P<id>[1-9][0-9]*)', [
			['methods' => 'GET', 'permission_callback' => $manage, 'callback' => [$this, 'get']],
			['methods' => 'PUT', 'permission_callback' => $manage, 'callback' => [$this, 'save']],
		]);
		register_rest_route(RestApi::NAMESPACE, '/public/forms/(?P<id>[1-9][0-9]*)', ['methods' => 'POST', 'permission_callback' => '__return_true', 'callback' => [$this, 'submit']]);
	}

	public function page(\WP_REST_Request $request): \WP_REST_Response|\WP_Error {
		return $this->run(fn(): array => $this->forms->page($this->integer($request, 'page', 1, 100000), $this->integer($request, 'perPage', 20, 100)));
	}

	public function get(\WP_REST_Request $request): \WP_REST_Response|\WP_Error {
		return $this->run(fn(): array => $this->forms->get($this->integer($request, 'id', 0, Definition::MAX_ID)));
	}

	public function create(\WP_REST_Request $request): \WP_REST_Response|\WP_Error {
		return $this->run(fn(): array => $this->forms->create($this->body($request, 524288)));
	}

	public function save(\WP_REST_Request $request): \WP_REST_Response|\WP_Error {
		return $this->run(fn(): array => $this->forms->save($this->integer($request, 'id', 0, Definition::MAX_ID), $this->body($request, 524288)));
	}

	public function recipients(\WP_REST_Request $request): \WP_REST_Response|\WP_Error {
		return $this->run(function () use ($request): array {
			$search = $request->get_param('search') ?? '';
			if (!is_string($search)) { throw new \InvalidArgumentException(__('Invalid recipient search.', 'js-tools')); }
			return $this->settings->recipients($this->integer($request, 'page', 1, 100000), $this->integer($request, 'perPage', 20, 100), $search);
		});
	}

	public function submit(\WP_REST_Request $request): \WP_REST_Response|\WP_Error {
		return $this->run(function () use ($request): array {
			$remote = $_SERVER['REMOTE_ADDR'] ?? '';
			return $this->forms->submit($this->integer($request, 'id', 0, Definition::MAX_ID), $this->body($request, 32768), is_string($remote) ? $remote : '');
		});
	}

	/** @return array<string,mixed> */
	private function body(\WP_REST_Request $request, int $maximum): array {
		if (strlen($request->get_body()) > $maximum) { throw new Failure(413, __('The form request is too large.', 'js-tools')); }
		$body = $request->get_json_params();
		if (!is_array($body) || !str_starts_with(ltrim($request->get_body()), '{')) { throw new \InvalidArgumentException(__('A JSON object is required.', 'js-tools')); }
		return $body;
	}

	private function integer(\WP_REST_Request $request, string $key, int $default, int $maximum): int {
		$value = $request->get_param($key) ?? $default;
		if ((!is_string($value) && !is_int($value)) || preg_match('/\A[1-9][0-9]*\z/', (string) $value) !== 1) { throw new \InvalidArgumentException(__('Invalid forms pagination or ID.', 'js-tools')); }
		$integer = filter_var($value, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => $maximum]]);
		if ($integer === false) { throw new \InvalidArgumentException(__('Invalid forms pagination or ID.', 'js-tools')); }
		return $integer;
	}

	/** @param callable():array<mixed> $operation */
	private function run(callable $operation): \WP_REST_Response|\WP_Error {
		try { return new \WP_REST_Response($operation()); }
		catch (Failure $error) {
			if ($error->status === 429) {
				$response = new \WP_REST_Response(['code' => 'js_tools_forms_throttled', 'message' => $error->getMessage(), 'data' => ['status' => 429]], 429);
				$response->header('Retry-After', (string) $error->retryAfter);
				return $response;
			}
			return new \WP_Error('js_tools_forms_' . $error->status, $error->getMessage(), ['status' => $error->status]);
		} catch (\InvalidArgumentException $error) { return new \WP_Error('js_tools_forms_invalid', $error->getMessage(), ['status' => 400]); }
	}
}
