<?php

declare(strict_types=1);

namespace JSTools\Gallery;

use JSTools\Contact\Failure;
use JSTools\RestApi;

/** Manager-only gallery routes; public viewing goes through Block/Delivery, never REST. */
final class Api {
	public function __construct(private readonly Galleries $galleries, private readonly RestApi $api) {}

	public function register(): void {
		$route = fn(string $method, callable $handler): array => [
			'methods' => $method,
			'permission_callback' => fn(\WP_REST_Request $request): bool|\WP_Error => $this->api->permission($request, 'js_tools_manage_galleries'),
			'callback' => fn(\WP_REST_Request $request): \WP_REST_Response|\WP_Error => $this->run(fn(): array => $handler($request)),
		];
		$item = '/galleries/(?P<id>[1-9][0-9]*)';
		register_rest_route(RestApi::NAMESPACE, '/galleries', [
			$route('GET', fn(): array => $this->galleries->list()),
			$route('POST', fn(\WP_REST_Request $request): array => $this->galleries->create($this->body($request))),
		]);
		register_rest_route(RestApi::NAMESPACE, '/galleries/storage', [$route('GET', fn(\WP_REST_Request $request): array => $this->galleries->storage($this->flag($request, 'refresh')))]);
		register_rest_route(RestApi::NAMESPACE, $item, [
			$route('GET', fn(\WP_REST_Request $request): array => $this->galleries->get($this->id($request))),
			$route('PUT', fn(\WP_REST_Request $request): array => $this->galleries->update($this->id($request), $this->body($request))),
			$route('DELETE', fn(\WP_REST_Request $request): array => $this->galleries->delete($this->id($request), $this->number($request->get_query_params()['revision'] ?? null, Galleries::MAX_ID))),
		]);
		register_rest_route(RestApi::NAMESPACE, $item . '/password', [$route('PUT', fn(\WP_REST_Request $request): array => $this->galleries->setPassword($this->id($request), $this->body($request)))]);
		register_rest_route(RestApi::NAMESPACE, $item . '/cover', [$route('PUT', fn(\WP_REST_Request $request): array => $this->galleries->setCover($this->id($request), $this->body($request)))]);
		register_rest_route(RestApi::NAMESPACE, $item . '/photos', [
			$route('GET', fn(\WP_REST_Request $request): array => $this->photos($request)),
			$route('POST', fn(\WP_REST_Request $request): array => $this->upload($request)),
		]);
		register_rest_route(RestApi::NAMESPACE, $item . '/photos/delete', [$route('POST', fn(\WP_REST_Request $request): array => $this->galleries->deletePhotos($this->id($request), $this->body($request)))]);
	}

	/** @return array<string,mixed> */
	private function photos(\WP_REST_Request $request): array {
		$query = $request->get_query_params();
		$page = array_key_exists('page', $query) ? $this->number($query['page'], 100000) : 1;
		$perPage = array_key_exists('perPage', $query) ? $this->number($query['perPage'], 200) : 100;
		return $this->galleries->photos($this->id($request), $page, $perPage);
	}

	/** @return array<string,mixed> */
	private function upload(\WP_REST_Request $request): array {
		$id = $this->id($request);
		$file = $request->get_file_params()['file'] ?? null;
		if (!is_array($file)) { throw new \InvalidArgumentException(__('Upload one photo in the multipart field "file".', 'js-tools')); }
		$fields = $request->get_body_params();
		$text = static function (string $name) use ($fields): ?string {
			if (!array_key_exists($name, $fields)) { return null; }
			if (!is_string($fields[$name])) { throw new \InvalidArgumentException(__('Upload fields must be plain text.', 'js-tools')); }
			return $fields[$name];
		};
		return $this->galleries->upload($id, $file, $text('sourceHash'), $text('takenAt'));
	}

	private function flag(\WP_REST_Request $request, string $name): bool {
		$query = $request->get_query_params();
		if (!array_key_exists($name, $query)) { return false; }
		if ($query[$name] !== '1') { throw new \InvalidArgumentException(__('Use 1 to request a fresh check.', 'js-tools')); }
		return true;
	}

	private function id(\WP_REST_Request $request): int {
		// JSON/query parameters must never override the route's destination identity.
		return $this->number($request->get_url_params()['id'] ?? null, Galleries::MAX_ID);
	}

	private function number(mixed $value, int $maximum): int {
		if ((!is_string($value) && !is_int($value)) || preg_match('/\A[1-9][0-9]*\z/', (string) $value) !== 1) { throw new \InvalidArgumentException(__('Invalid gallery number.', 'js-tools')); }
		$number = filter_var($value, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => $maximum]]);
		if ($number === false) { throw new \InvalidArgumentException(__('Invalid gallery number.', 'js-tools')); }
		return $number;
	}

	/** @return array<string,mixed> */
	private function body(\WP_REST_Request $request): array {
		if (strlen($request->get_body()) > 32768) { throw new Failure(413, __('The gallery request is too large.', 'js-tools')); }
		$body = $request->get_json_params();
		if (!is_array($body) || !str_starts_with(ltrim($request->get_body()), '{')) { throw new \InvalidArgumentException(__('A JSON object is required.', 'js-tools')); }
		return $body;
	}

	/** @param callable():array<mixed> $operation */
	private function run(callable $operation): \WP_REST_Response|\WP_Error {
		try {
			$response = new \WP_REST_Response($operation());
			$response->header('Cache-Control', 'no-store');
			return $response;
		} catch (Failure $error) { return new \WP_Error('js_tools_gallery_' . $error->status, $error->getMessage(), ['status' => $error->status]); }
		catch (\InvalidArgumentException $error) { return new \WP_Error('js_tools_gallery_invalid', $error->getMessage(), ['status' => 400]); }
	}
}
