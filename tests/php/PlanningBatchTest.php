<?php

declare(strict_types=1);

use JSTools\Contact\Failure;
use JSTools\Planning\Api;
use JSTools\Planning\Planning;
use JSTools\Planning\PlanningDatabase;
use JSTools\Planning\Schema;
use JSTools\RestApi;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/WordPressDoubles.php';
require_once __DIR__ . '/ContactTestSupport.php';
require_once __DIR__ . '/PlanningTestSupport.php';

/** Synthetic SQL/API boundary tests; not native database concurrency evidence. */
final class PlanningBatchTest extends TestCase {
	private PlanningDatabase $db;
	private Planning $planning;
	private array $previousState;
	private array $calendar;
	private array $semester;

	protected function setUp(): void {
		$this->previousState = [TestState::$options, TestState::$currentUser, TestState::$users, TestState::$restRoutes];
		TestState::$options = [];
		TestState::$currentUser = 12;
		TestState::$users = [12 => new WP_User(12, ['administrator'])];
		TestState::$restRoutes = [];
		$this->db = new PlanningDatabase();
		$this->planning = new Planning($this->db, new Schema($this->db));
		$this->calendar = $this->planning->saveCalendar(null, ['title' => 'Calendar', 'color' => '#112233', 'visibility' => 'internal']);
		$this->semester = $this->planning->saveSemester(null, ['title' => 'Semester', 'startDate' => '2026-03-01', 'endDate' => '2026-03-31']);
		$this->db->sql = [];
	}

	protected function tearDown(): void {
		[TestState::$options, TestState::$currentUser, TestState::$users, TestState::$restRoutes] = $this->previousState;
	}

	private function draft(array $replace = []): array {
		return array_replace(['calendarId' => $this->calendar['id'], 'semesterId' => $this->semester['id'], 'title' => 'Event', 'description' => '', 'location' => '', 'allDay' => true, 'startsAt' => '2026-03-01', 'endsAt' => '2026-03-03', 'timezone' => 'Europe/Zurich', 'status' => 'draft'], $replace);
	}

	private function failure(int $status, callable $operation): void {
		try { $operation(); self::fail('Expected failure.'); }
		catch (Failure $error) { self::assertSame($status, $error->status); }
	}

	private function invalid(callable $operation): void {
		try { $operation(); self::fail('Expected invalid input.'); }
		catch (InvalidArgumentException) { self::assertTrue(true); }
	}

	public function testMixedBatchCreatesUpdatesAndReadsBackWithOneTransactionAndStableIdentity(): void {
		$old = $this->planning->saveEvent(null, $this->draft());
		$this->db->sql = [];
		$result = $this->planning->saveEventBatch($this->semester['id'], ['events' => [
			$this->draft(['clientId' => 'row-1', 'id' => $old['id'], 'revision' => 1, 'title' => 'Updated']),
			$this->draft(['clientId' => 'row-2', 'title' => 'Created']),
		]]);
		self::assertSame(['row-1', 'row-2'], array_column($result['events'], 'clientId'));
		self::assertSame(2, $result['events'][0]['event']['revision']);
		self::assertSame($old['uid'], $result['events'][0]['event']['uid']);
		self::assertSame($old['createdAt'], $result['events'][0]['event']['createdAt']);
		self::assertSame(1, $result['events'][1]['event']['revision']);
		self::assertNotSame($old['id'], $result['events'][1]['event']['id']);
		self::assertSame(1, count(array_filter($this->db->sql, static fn(string $sql): bool => $sql === 'START TRANSACTION')));
		self::assertSame(1, count(array_filter($this->db->sql, static fn(string $sql): bool => str_contains($sql, 'SELECT GET_LOCK'))));
		self::assertSame(['semester' => $this->semester, 'events' => array_column($result['events'], 'event'), 'limit' => 200], $this->planning->semesterEvents($this->semester['id']));
	}

	public function testLaterValidationAndRevisionFailuresDoNotWriteAnyRows(): void {
		$old = $this->planning->saveEvent(null, $this->draft());
		$before = $this->db->data;
		foreach ([['revision' => 2], ['semesterId' => null], ['calendarId' => 999], ['endsAt' => '2026-04-02']] as $replace) {
			$this->db->sql = [];
			$operation = fn() => $this->planning->saveEventBatch($this->semester['id'], ['events' => [
				$this->draft(['clientId' => 'new']),
				$this->draft(array_replace(['clientId' => 'old', 'id' => $old['id'], 'revision' => 1], $replace)),
			]]);
			if (isset($replace['revision'])) { $this->failure(409, $operation); }
			elseif (isset($replace['calendarId'])) { $this->failure(404, $operation); }
			else { $this->invalid($operation); }
			self::assertSame($before, $this->db->data);
			self::assertSame([], array_values(array_filter($this->db->sql, static fn(string $sql): bool => str_starts_with($sql, 'INSERT INTO') || str_starts_with($sql, 'UPDATE'))));
		}
	}

	public function testBatchRejectsMismatchedExistingSemesterDuplicateIdsAndClientMetadata(): void {
		$old = $this->planning->saveEvent(null, $this->draft(['semesterId' => null]));
		$this->invalid(fn() => $this->planning->saveEventBatch($this->semester['id'], ['events' => [$this->draft(['clientId' => 'other', 'id' => $old['id'], 'revision' => 1])]]));
		foreach ([['revision' => 1], ['id' => $old['id']], ['uid' => 'external'], ['createdAt' => 'now'], ['clientId' => ''], ['clientId' => str_repeat('x', 65)], ['clientId' => 'é']] as $replace) {
			$this->invalid(fn() => $this->planning->saveEventBatch($this->semester['id'], ['events' => [$this->draft(array_replace(['clientId' => 'row'], $replace))]]));
		}
		$old = $this->planning->saveEvent(null, $this->draft());
		$row = $this->draft(['clientId' => 'same', 'id' => $old['id'], 'revision' => 1]);
		$this->invalid(fn() => $this->planning->saveEventBatch($this->semester['id'], ['events' => [$row, $row]]));
		$this->invalid(fn() => $this->planning->saveEventBatch($this->semester['id'], ['events' => [$row, array_replace($row, ['clientId' => 'different'])]]));
	}

	public function testMutationFailureAuthorityLossAndLockLossRollbackWholeBatch(): void {
		$old = $this->planning->saveEvent(null, $this->draft());
		$before = $this->db->data;
		$rows = ['events' => [$this->draft(['clientId' => 'one', 'id' => $old['id'], 'revision' => 1, 'title' => 'Must roll back']), $this->draft(['clientId' => 'two'])]];
		foreach (['failure', 'authority', 'lock', 'connection'] as $mode) {
			TestState::$users[12] = new WP_User(12, ['administrator']);
			$this->db->afterWrite = function () use ($mode): void {
				if ($mode === 'failure') { $this->db->failOn = 'INSERT INTO'; }
				if ($mode === 'authority') { TestState::$users[12] = new WP_User(12, ['subscriber']); }
				if ($mode === 'lock') { $this->db->locks = []; }
				if ($mode === 'connection') { $this->db->reconnectOn = 'SELECT CONNECTION_ID'; }
			};
			$this->failure($mode === 'authority' ? 403 : 503, fn() => $this->planning->saveEventBatch($this->semester['id'], $rows));
			self::assertSame($before, $this->db->data);
			self::assertSame([], $this->db->locks);
			self::assertFalse($this->db->suppressed);
			$this->db->failOn = null;
		}
	}

	public function testLostCommitAndPostLockDemotionFailClosed(): void {
		$rows = ['events' => [$this->draft(['clientId' => 'one'])]];
		$this->db->loseCommit = true;
		$this->failure(503, fn() => $this->planning->saveEventBatch($this->semester['id'], $rows));
		self::assertSame([], $this->db->data['events']);
		$this->db->loseCommit = false;
		$this->db->afterLock = static function (): void { TestState::$users[12] = new WP_User(12, ['js_tools_leiter']); };
		$this->failure(403, fn() => $this->planning->saveEventBatch($this->semester['id'], $rows));
		self::assertSame([], $this->db->data['events']);
	}

	public function testDemotionAfterCommitReportsUncertainOutcomeInsteadOfRetryableDenial(): void {
		$rows = ['events' => [$this->draft(['clientId' => 'one'])]];
		$this->db->afterCommit = static function (): void { TestState::$users[12] = new WP_User(12, ['js_tools_leiter']); };
		// A committed row cannot be rolled back; 403 would invite a duplicating retry.
		$this->failure(503, fn() => $this->planning->saveEventBatch($this->semester['id'], $rows));
		self::assertCount(1, $this->db->data['events']);
		TestState::$users[12] = new WP_User(12, ['administrator']);
		$this->db->afterCommit = static function (): void { TestState::$users[12] = new WP_User(12, ['js_tools_leiter']); };
		$this->failure(503, fn() => $this->planning->saveCalendar(null, ['title' => 'Committed', 'color' => '#112233', 'visibility' => 'internal']));
		self::assertCount(2, $this->db->data['calendars']);
	}

	public function testMalformedBatchShapesUnsafeIdentitiesAndUnavailableLockFailClosed(): void {
		foreach ([[], ['events' => null], ['events' => ['key' => $this->draft(['clientId' => 'row'])]], ['events' => [null]], ['events' => [], 'extra' => true]] as $body) {
			$this->invalid(fn() => $this->planning->saveEventBatch(1, $body));
		}
		foreach ([['id' => null], ['id' => '1', 'revision' => 1], ['id' => 9007199254740992, 'revision' => 1], ['id' => 1, 'revision' => 9007199254740991], ['clientId' => "row\n"]] as $replace) {
			$this->invalid(fn() => $this->planning->saveEventBatch(1, ['events' => [$this->draft(array_replace(['clientId' => 'row'], $replace))]]));
		}
		$this->db->lockAvailable = false;
		$this->failure(503, fn() => $this->planning->saveEventBatch(1, ['events' => [$this->draft(['clientId' => 'row'])]]));
		self::assertSame([], $this->db->data['events']);
		self::assertSame([], $this->db->locks);
		self::assertFalse($this->db->suppressed);
	}

	public function testBoundedLoadBatchAndExportDraftOptIn(): void {
		$draft = $this->planning->saveEvent(null, $this->draft(['title' => 'Draft only']));
		$published = $this->planning->saveEvent(null, $this->draft(['status' => 'published']));
		$this->planning->saveEvent(null, $this->draft(['status' => 'cancelled']));
		$this->planning->saveEvent(null, $this->draft(['semesterId' => null, 'title' => 'Unassigned']));
		$export = $this->planning->exportSemester($this->semester['id']);
		self::assertSame('semester-1.ics', $export['filename']);
		self::assertSame(2, substr_count($export['content'], 'BEGIN:VEVENT'));
		self::assertStringContainsString('UID:' . $published['uid'], $export['content']);
		self::assertStringNotContainsString('Draft only', $export['content']);
		self::assertStringContainsString('STATUS:CANCELLED', $export['content']);
		$export = $this->planning->exportSemester($this->semester['id'], $this->calendar['id'], true);
		self::assertSame(3, substr_count($export['content'], 'BEGIN:VEVENT'));
		self::assertStringContainsString('UID:' . $draft['uid'], $export['content']);
		self::assertStringContainsString('STATUS:TENTATIVE', $export['content']);
		self::assertSame('draft', $this->planning->event($draft['id'])['status']);
		$this->invalid(fn() => $this->planning->saveEventBatch($this->semester['id'], ['events' => array_fill(0, 201, $this->draft(['clientId' => 'row']))]));
		$row = $this->db->data['events'][$published['id']];
		for ($id = 5; $id <= 5005; ++$id) { $this->db->data['events'][$id] = array_replace($row, ['id' => $id]); }
		$this->failure(503, fn() => $this->planning->semesterEvents($this->semester['id']));
		$this->failure(503, fn() => $this->planning->exportSemester($this->semester['id']));
		TestState::$users[12] = new WP_User(12, ['js_tools_leiter']);
		foreach ([fn() => $this->planning->semesterEvents(1), fn() => $this->planning->exportSemester(1), fn() => $this->planning->previewImport(1, 1, 'invalid')] as $operation) { $this->failure(403, $operation); }
	}

	private function routes(): array {
		$base = new wpdb();
		$rest = new RestApi(new JSTools\Team\Profiles($base, new JSTools\Schema($base)), new JSTools\Workspace(new JSTools\Assets()));
		(new Api($this->planning, $rest))->register();
		return TestState::$restRoutes;
	}

	private function request(array $body = [], array $params = []): WP_REST_Request {
		$request = new class extends WP_REST_Request {
			public function get_body(): string { return json_encode($this->body, JSON_THROW_ON_ERROR); }
		};
		$request->body = $body;
		$request->params = $params;
		return $request;
	}

	public function testApiManagerRoutesStrictBodyLimitsAndNoStore(): void {
		$routes = $this->routes();
		$prefix = 'js-tools/v1/planning/semesters/(?P<id>[1-9][0-9]*)';
		$batch = $routes[$prefix . '/events/batch'];
		self::assertSame('POST', $batch['methods']);
		self::assertSame('GET', $routes[$prefix . '/events']['methods']);
		self::assertSame('GET', $routes[$prefix . '/export']['methods']);
		self::assertSame('POST', $routes['js-tools/v1/planning/import/preview']['methods']);
		$result = $batch['callback']($this->request(['events' => [$this->draft(['clientId' => 'one'])]], ['id' => '1']));
		self::assertInstanceOf(WP_REST_Response::class, $result);
		self::assertSame('no-store', $result->headers['Cache-Control']);
		self::assertSame(400, $batch['callback']($this->request(['events' => [], 'unexpected' => true], ['id' => '1']))->data['status']);
		self::assertSame(413, $batch['callback']($this->request(['events' => [], 'padding' => str_repeat('x', 16777216)], ['id' => '1']))->data['status']);
		$export = $routes[$prefix . '/export']['callback'];
		self::assertSame(400, $export($this->request([], ['id' => '1', 'includeDrafts' => 'true']))->data['status']);
		self::assertSame(400, $export($this->request([], ['id' => '1', 'calendarId' => '01']))->data['status']);
		self::assertSame(400, $export($this->request([], ['id' => '9007199254740992']))->data['status']);
		self::assertSame(200, $export($this->request([], ['id' => '1', 'includeDrafts' => '1']))->status);
	}

	public function testExactlyTwoHundredRowsAndEmptyBatchAreSupported(): void {
		$batch = $this->routes()['js-tools/v1/planning/semesters/(?P<id>[1-9][0-9]*)/events/batch']['callback'];
		$rows = [];
		for ($index = 0; $index < 200; ++$index) { $rows[] = $this->draft(['clientId' => 'row-' . $index, 'description' => str_repeat('a', 200)]); }
		$result = $batch($this->request(['events' => $rows], ['id' => '1']));
		self::assertInstanceOf(WP_REST_Response::class, $result);
		self::assertCount(200, $result->data['events']);
		self::assertCount(200, $this->planning->semesterEvents(1)['events']);
		self::assertSame(['events' => [], 'deleted' => []], $batch($this->request(['events' => []], ['id' => '1']))->data);
		self::assertCount(200, $this->db->data['events']);
		$this->failure(404, fn() => $this->planning->saveEventBatch(999, ['events' => []]));
	}

	public function testApiUsesRouteIdentityAndAllNewPermissionsRequireCookieNonceManager(): void {
		$routes = $this->routes();
		$prefix = 'js-tools/v1/planning/semesters/(?P<id>[1-9][0-9]*)';
		$request = $this->request([], ['id' => '999']);
		$request->urlParams = ['id' => '1'];
		self::assertSame($this->semester, $routes[$prefix . '/events']['callback']($request)->data['semester']);
		$cookie = $_COOKIE;
		try {
			$_COOKIE[LOGGED_IN_COOKIE] = 'test-only-cookie';
			$request->headers['X-WP-Nonce'] = 'test-only-nonce';
			$previousCookieUser = TestState::$cookieUser;
			TestState::$cookieUser = 12;
			foreach ([$prefix . '/events', $prefix . '/events/batch', $prefix . '/export', 'js-tools/v1/planning/import/preview'] as $path) {
				$permission = $routes[$path]['permission_callback'];
				TestState::$users[12] = new WP_User(12, ['js_tools_gruppenleiter']);
				self::assertTrue($permission($request));
				TestState::$users[12] = new WP_User(12, ['js_tools_leiter']);
				self::assertSame(403, $permission($request)->data['status']);
				$request->headers = [];
				self::assertSame(401, $permission($request)->data['status']);
				$request->headers['X-WP-Nonce'] = 'test-only-nonce';
			}
		} finally { $_COOKIE = $cookie; TestState::$cookieUser = $previousCookieUser; }
	}

	public function testPreviewAuthorizesContextAndNeverPersists(): void {
		$content = "BEGIN:VCALENDAR\r\nVERSION:2.0\r\nPRODID:-//Synthetic test//EN\r\nBEGIN:VEVENT\r\nSUMMARY:Imported\r\nDTSTART;VALUE=DATE:20260304\r\nDTEND;VALUE=DATE:20260305\r\nEND:VEVENT\r\nEND:VCALENDAR\r\n";
		$before = $this->db->data;
		$preview = $this->routes()['js-tools/v1/planning/import/preview']['callback'];
		$result = $preview($this->request(['calendarId' => 1, 'semesterId' => 1, 'content' => $content]));
		self::assertInstanceOf(WP_REST_Response::class, $result);
		self::assertSame('no-store', $result->headers['Cache-Control']);
		self::assertSame(1, $result->data['total']);
		self::assertSame('draft', $result->data['events'][0]['status']);
		self::assertSame($before, $this->db->data);
		self::assertSame(404, $preview($this->request(['calendarId' => 999, 'semesterId' => 1, 'content' => $content]))->data['status']);
		self::assertSame(404, $preview($this->request(['calendarId' => 1, 'semesterId' => 999, 'content' => $content]))->data['status']);
		self::assertSame(400, $preview($this->request(['calendarId' => '1', 'semesterId' => 1, 'content' => $content]))->data['status']);
		self::assertSame(413, $preview($this->request(['calendarId' => 1, 'semesterId' => 1, 'content' => str_repeat('x', 524289)]))->data['status']);
		self::assertSame(400, $preview($this->request(['calendarId' => 1, 'semesterId' => 1, 'content' => $content, 'extra' => true]))->data['status']);
		$result = $preview($this->request(['calendarId' => 1, 'semesterId' => 1, 'content' => str_replace('202603', '202604', $content)]));
		self::assertSame([], $result->data['events']);
		self::assertSame(1, $result->data['skipped']);
		self::assertSame(1, $result->data['total']);
		self::assertNotEmpty($result->data['warnings']);
		self::assertSame($before, $this->db->data);
	}

	public function testDeleteEventRequiresCurrentRevisionAndManagerAuthority(): void {
		$event = $this->planning->saveEvent(null, $this->draft());
		$before = $this->db->data;
		$this->failure(409, fn() => $this->planning->deleteEvent($event['id'], 2));
		self::assertSame($before, $this->db->data);
		TestState::$users[12] = new WP_User(12, ['js_tools_leiter']);
		$this->failure(403, fn() => $this->planning->deleteEvent($event['id'], 1));
		TestState::$users[12] = new WP_User(12, ['administrator']);
		$delete = $this->routes()['js-tools/v1/planning/events/(?P<id>[1-9][0-9]*)'];
		$route = array_values(array_filter($delete, static fn(array $item): bool => $item['methods'] === 'DELETE'))[0]['callback'];
		self::assertSame(400, $route($this->request([], ['id' => (string) $event['id']]))->data['status']);
		self::assertSame(['deleted' => true], $route($this->request([], ['id' => (string) $event['id'], 'revision' => '1']))->data);
		self::assertSame([], $this->db->data['events']);
		self::assertSame(404, $route($this->request([], ['id' => (string) $event['id'], 'revision' => '1']))->data['status']);
	}

	public function testDeleteSemesterRemovesOnlyItsEventsAndReportsUncertainCommit(): void {
		$other = $this->planning->saveSemester(null, ['title' => 'Other', 'startDate' => '2026-04-01', 'endDate' => '2026-04-30']);
		$this->planning->saveEvent(null, $this->draft());
		$this->planning->saveEvent(null, $this->draft(['title' => 'Second']));
		$kept = [$this->planning->saveEvent(null, $this->draft(['semesterId' => $other['id'], 'startsAt' => '2026-04-01', 'endsAt' => '2026-04-02'])), $this->planning->saveEvent(null, $this->draft(['semesterId' => null]))];
		self::assertSame([2, 1], array_column($this->planning->semesters(), 'eventCount'));
		$before = $this->db->data;
		$this->failure(409, fn() => $this->planning->deleteSemester($this->semester['id'], 2));
		self::assertSame($before, $this->db->data);
		self::assertSame(['deleted' => true, 'events' => 2], $this->planning->deleteSemester($this->semester['id'], 1));
		self::assertSame([$other['id']], array_keys($this->db->data['semesters']));
		self::assertSame(array_column($kept, 'id'), array_keys($this->db->data['events']));
		$this->db->afterCommit = static function (): void { TestState::$users[12] = new WP_User(12, ['js_tools_leiter']); };
		$this->failure(503, fn() => $this->planning->deleteSemester($other['id'], 1));
		self::assertSame([], $this->db->data['semesters']);
	}

	public function testBatchDeletionsApplyAtomicallyWithUpsertsAndStayInsideTheSemester(): void {
		$other = $this->planning->saveSemester(null, ['title' => 'Other', 'startDate' => '2026-04-01', 'endDate' => '2026-04-30']);
		$keep = $this->planning->saveEvent(null, $this->draft());
		$remove = $this->planning->saveEvent(null, $this->draft(['title' => 'Remove']));
		$foreign = $this->planning->saveEvent(null, $this->draft(['semesterId' => $other['id'], 'startsAt' => '2026-04-01', 'endsAt' => '2026-04-02']));
		$upserts = [$this->draft(['clientId' => 'keep', 'id' => $keep['id'], 'revision' => 1, 'title' => 'Kept']), $this->draft(['clientId' => 'new'])];
		$before = $this->db->data;
		foreach ([409 => [['id' => $remove['id'], 'revision' => 2]], 400 => [['id' => $foreign['id'], 'revision' => 1]], 0 => [['id' => $keep['id'], 'revision' => 1]], 404 => [['id' => 999, 'revision' => 1]]] as $status => $deletions) {
			$operation = fn() => $this->planning->saveEventBatch($this->semester['id'], ['events' => $upserts, 'deletions' => $deletions]);
			if ($status === 409 || $status === 404) { $this->failure($status, $operation); } else { $this->invalid($operation); }
			self::assertSame($before, $this->db->data);
		}
		$this->invalid(fn() => $this->planning->saveEventBatch($this->semester['id'], ['events' => [], 'deletions' => [['id' => $remove['id'], 'revision' => 1], ['id' => $remove['id'], 'revision' => 1]]]));
		$this->db->afterWrite = function (): void { $this->db->failOn = 'INSERT INTO'; };
		$this->failure(503, fn() => $this->planning->saveEventBatch($this->semester['id'], ['events' => $upserts, 'deletions' => [['id' => $remove['id'], 'revision' => 1]]]));
		self::assertSame($before, $this->db->data);
		$this->db->failOn = null;
		$result = $this->planning->saveEventBatch($this->semester['id'], ['deletions' => [['id' => $remove['id'], 'revision' => 1]], 'events' => $upserts]);
		self::assertSame([$remove['id']], $result['deleted']);
		self::assertSame(['Kept', 'Event'], array_column(array_column($result['events'], 'event'), 'title'));
		self::assertArrayNotHasKey($remove['id'], $this->db->data['events']);
		self::assertArrayHasKey($foreign['id'], $this->db->data['events']);
	}
}
