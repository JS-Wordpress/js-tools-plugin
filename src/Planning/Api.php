<?php

declare(strict_types=1);

namespace JSTools\Planning;

use JSTools\Contact\Failure;
use JSTools\RestApi;

final class Api {
	public function __construct(private readonly Planning $planning, private readonly RestApi $api) {}

	public function register(): void {
		$read = fn(\WP_REST_Request $request): bool|\WP_Error => $this->api->permission($request, 'js_tools_access_workspace');
		$manage = fn(\WP_REST_Request $request): bool|\WP_Error => $this->api->permission($request, 'js_tools_manage_planning');
		register_rest_route(RestApi::NAMESPACE, '/planning', ['methods' => 'GET', 'permission_callback' => $read, 'callback' => fn(): \WP_REST_Response|\WP_Error => $this->run(fn(): array => $this->planning->settings())]);
		foreach (['calendars' => 'saveCalendar', 'semesters' => 'saveSemester', 'events' => 'saveEvent'] as $collection => $method) {
			$routes = [['methods' => 'POST', 'permission_callback' => $manage, 'callback' => fn(\WP_REST_Request $request): \WP_REST_Response|\WP_Error => $this->run(fn(): array => $this->planning->{$method}(null, $this->body($request)))]];
			$item = [['methods' => 'PUT', 'permission_callback' => $manage, 'callback' => fn(\WP_REST_Request $request): \WP_REST_Response|\WP_Error => $this->run(fn(): array => $this->planning->{$method}($this->id($request), $this->body($request)))]];
			if ($collection !== 'calendars') {
				$delete = $collection === 'events' ? 'deleteEvent' : 'deleteSemester';
				$item[] = ['methods' => 'DELETE', 'permission_callback' => $manage, 'callback' => fn(\WP_REST_Request $request): \WP_REST_Response|\WP_Error => $this->run(fn(): array => $this->planning->{$delete}($this->id($request), $this->positiveId($request->get_param('revision'))))];
			}
			if ($collection === 'events') {
				$routes[] = ['methods' => 'GET', 'permission_callback' => $read, 'callback' => fn(\WP_REST_Request $request): \WP_REST_Response|\WP_Error => $this->run(fn(): array => $this->planning->events($this->query($request)))];
				$item[] = ['methods' => 'GET', 'permission_callback' => $read, 'callback' => fn(\WP_REST_Request $request): \WP_REST_Response|\WP_Error => $this->run(fn(): array => $this->planning->event($this->id($request)))];
			}
			register_rest_route(RestApi::NAMESPACE, '/planning/' . $collection, $routes);
			register_rest_route(RestApi::NAMESPACE, '/planning/' . $collection . '/(?P<id>[1-9][0-9]*)', $item);
		}
		$semesterRoute = '/planning/semesters/(?P<id>[1-9][0-9]*)';
		register_rest_route(RestApi::NAMESPACE, $semesterRoute . '/events', ['methods' => 'GET', 'permission_callback' => $manage, 'callback' => fn(\WP_REST_Request $request): \WP_REST_Response|\WP_Error => $this->run(fn(): array => $this->planning->semesterEvents($this->id($request)))]);
		register_rest_route(RestApi::NAMESPACE, $semesterRoute . '/events/batch', ['methods' => 'POST', 'permission_callback' => $manage, 'callback' => fn(\WP_REST_Request $request): \WP_REST_Response|\WP_Error => $this->run(fn(): array => $this->planning->saveEventBatch($this->id($request), $this->body($request, 16777216)))]);
		register_rest_route(RestApi::NAMESPACE, $semesterRoute . '/export', ['methods' => 'GET', 'permission_callback' => $manage, 'callback' => fn(\WP_REST_Request $request): \WP_REST_Response|\WP_Error => $this->run(fn(): array => $this->export($request))]);
		register_rest_route(RestApi::NAMESPACE, '/planning/import/preview', ['methods' => 'POST', 'permission_callback' => $manage, 'callback' => fn(\WP_REST_Request $request): \WP_REST_Response|\WP_Error => $this->run(fn(): array => $this->preview($request))]);
		register_rest_route(RestApi::NAMESPACE, '/public/planning/calendars', ['methods' => 'GET', 'permission_callback' => '__return_true', 'callback' => fn(): \WP_REST_Response|\WP_Error => $this->run(fn(): array => ['calendars' => $this->planning->calendars(true)])]);
		register_rest_route(RestApi::NAMESPACE, '/public/planning/events', ['methods' => 'GET', 'permission_callback' => '__return_true', 'callback' => fn(\WP_REST_Request $request): \WP_REST_Response|\WP_Error => $this->run(fn(): array => $this->planning->events($this->query($request), true))]);
	}

	/** @return array<string,mixed> */
	private function query(\WP_REST_Request $request): array {
		$result = [];
		foreach (['calendarId', 'semesterId', 'from', 'to', 'page', 'perPage'] as $key) { if ($request->has_param($key)) { $result[$key] = $request->get_param($key); } }
		return $result;
	}

	/** @return array<string,mixed> */
	private function export(\WP_REST_Request $request): array {
		$calendarId = $request->has_param('calendarId') ? $this->positiveId($request->get_param('calendarId')) : null;
		if ($request->has_param('includeDrafts') && $request->get_param('includeDrafts') !== '1') { throw new \InvalidArgumentException(__('Use includeDrafts=1 to explicitly export drafts.', 'js-tools')); }
		return $this->planning->exportSemester($this->id($request), $calendarId, $request->has_param('includeDrafts'));
	}

	/** @return array<string,mixed> */
	private function preview(\WP_REST_Request $request): array {
		$body = $this->body($request, 4194304);
		if (count($body) !== 3 || array_diff(['calendarId', 'semesterId', 'content'], array_keys($body)) !== [] || !is_string($body['content'])) { throw new \InvalidArgumentException(__('Provide a calendar, semester and calendar file content.', 'js-tools')); }
		return $this->planning->previewImport(Definition::positiveId($body['calendarId']), Definition::positiveId($body['semesterId']), $body['content']);
	}

	private function id(\WP_REST_Request $request): int {
		// JSON/query parameters must never override the route's destination identity.
		return $this->positiveId($request->get_url_params()['id'] ?? null);
	}

	private function positiveId(mixed $value): int {
		if ((!is_string($value) && !is_int($value)) || preg_match('/\A[1-9][0-9]*\z/', (string) $value) !== 1) { throw new \InvalidArgumentException(__('Invalid planning ID.', 'js-tools')); }
		$number = filter_var($value, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => Definition::MAX_ID]]);
		if ($number === false) { throw new \InvalidArgumentException(__('Invalid planning ID.', 'js-tools')); }
		return $number;
	}

	/** @return array<string,mixed> */
	private function body(\WP_REST_Request $request, int $limit = 32768): array {
		if (strlen($request->get_body()) > $limit) { throw new Failure(413, __('The planning request is too large.', 'js-tools')); }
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
		} catch (Failure $error) { return new \WP_Error('js_tools_planning_' . $error->status, $error->getMessage(), ['status' => $error->status]); }
		catch (\InvalidArgumentException $error) { return new \WP_Error('js_tools_planning_invalid', $error->getMessage(), ['status' => 400]); }
	}
}
