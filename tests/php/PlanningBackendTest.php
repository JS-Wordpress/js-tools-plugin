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

/** Synthetic SQL-boundary regressions; no native database/WordPress claims. */
final class PlanningBackendTest extends TestCase {
	private PlanningDatabase $db;
	private Planning $planning;
	private array $previousState;

	protected function setUp(): void {
		$this->previousState = [TestState::$options, TestState::$currentUser, TestState::$users, TestState::$restRoutes, TestState::$cookieUser];
		TestState::$options = [];
		TestState::$currentUser = 12;
		TestState::$users = [12 => new WP_User(12, ['administrator'])];
		TestState::$restRoutes = [];
		$this->db = new PlanningDatabase();
		$this->planning = new Planning($this->db, new Schema($this->db));
	}

	protected function tearDown(): void {
		[TestState::$options, TestState::$currentUser, TestState::$users, TestState::$restRoutes, TestState::$cookieUser] = $this->previousState;
	}

	private function calendar(string $visibility = 'public'): array {
		return $this->planning->saveCalendar(null, ['title' => 'Synthetic calendar', 'color' => '#112233', 'visibility' => $visibility]);
	}

	private function body(int $calendar, array $replace = []): array {
		return array_replace(['calendarId' => $calendar, 'semesterId' => null, 'title' => 'Synthetic event', 'description' => "Plain\ntext", 'location' => '', 'allDay' => true, 'startsAt' => '2026-03-01', 'endsAt' => '2026-03-03', 'timezone' => 'Europe/Zurich', 'status' => 'published'], $replace);
	}

	private function failure(int $status, callable $operation): void {
		try { $operation(); self::fail('Expected planning failure.'); }
		catch (Failure $error) { self::assertSame($status, $error->status); self::assertStringNotContainsString('SELECT', $error->getMessage()); }
	}

	public function testSchemaCreatesExactSubscriptionConstraintsAndRejectsIncompatibleStorage(): void {
		self::assertTrue((new Schema($this->db))->ensure());
		$ddl = implode("\n", $this->db->sql);
		self::assertStringContainsString('js_tools_calendar_subscriptions` (id bigint unsigned NOT NULL AUTO_INCREMENT, user_id bigint unsigned NOT NULL, calendar_id bigint unsigned NOT NULL, token_hash char(64) NOT NULL, created_at datetime NOT NULL', $ddl);
		self::assertStringContainsString('UNIQUE KEY owner_calendar (user_id,calendar_id)', $ddl);
		self::assertStringContainsString('UNIQUE KEY token_hash (token_hash)', $ddl);
		self::assertStringContainsString('UNIQUE KEY uid (uid)', $ddl);
		$this->db->validSchema = false;
		self::assertFalse((new Schema($this->db))->ensure());
	}

	public function testDefaultWordPressUtcOffsetAndConfiguredIanaTimezone(): void {
		TestState::$options['timezone_string'] = '+00:00';
		self::assertSame('UTC', $this->planning->settings()['timezone']);
		TestState::$options['timezone_string'] = '+01:00';
		$this->failure(503, fn() => $this->planning->settings());
		TestState::$options['timezone_string'] = 'Europe/Zurich';
		self::assertSame('Europe/Zurich', $this->planning->settings()['timezone']);
	}

	public function testCreationCasAndStableUidCommittedReadback(): void {
		$calendar = $this->calendar();
		$event = $this->planning->saveEvent(null, $this->body($calendar['id']));
		self::assertSame(1, $event['revision']);
		self::assertMatchesRegularExpression('/^[a-f0-9-]{36}$/', $event['uid']);
		$updated = $this->planning->saveEvent($event['id'], $this->body($calendar['id'], ['revision' => 1, 'status' => 'cancelled']));
		self::assertSame(2, $updated['revision']); self::assertSame($event['uid'], $updated['uid']);
		self::assertSame($event['createdAt'], $updated['createdAt']);
		$this->failure(409, fn() => $this->planning->saveEvent($event['id'], $this->body($calendar['id'], ['revision' => 1])));
		self::assertSame('cancelled', $this->planning->event($event['id'])['status']);
		$this->db->loseCommit = true;
		$this->failure(503, fn() => $this->planning->saveCalendar($calendar['id'], ['title' => 'Lost commit', 'color' => '#ffffff', 'visibility' => 'internal', 'revision' => 1]));
		self::assertSame($calendar, $this->planning->calendar($calendar['id']));
	}

	public function testLostCreateCommitIsStorageFailureNotMissingItem(): void {
		$this->db->loseCommit = true;
		$this->failure(503, fn() => $this->calendar());
		self::assertSame([], $this->db->data['calendars']);
	}

	public function testPublicQueriesNeverExposeInternalOrDraftEvenForAdministrator(): void {
		$public = $this->calendar(); $internal = $this->calendar('internal');
		$published = $this->planning->saveEvent(null, $this->body($public['id']));
		$this->planning->saveEvent(null, $this->body($public['id'], ['status' => 'draft']));
		$this->planning->saveEvent(null, $this->body($internal['id']));
		$query = ['from' => '2026-03-02', 'to' => '2026-03-02'];
		self::assertSame(3, $this->planning->events($query)['total']);
		self::assertSame([$published], $this->planning->events($query, true)['events']);
		self::assertSame([$public], $this->planning->calendars(true));
		self::assertSame([], $this->planning->events($query + ['calendarId' => $internal['id']], true)['events']);
		$this->failure(404, fn() => $this->planning->calendar($internal['id'], true));
		$this->db->data['calendars'][$public['id']]['visibility'] = 'internal';
		self::assertSame([], $this->planning->events($query, true)['events']);
	}

	public function testReadersCannotReadDraftsOrMutateAndAnonymousOnlyUsesPublicOrTrustedFeed(): void {
		$calendar = $this->calendar('internal');
		$published = $this->planning->saveEvent(null, $this->body($calendar['id']));
		$draft = $this->planning->saveEvent(null, $this->body($calendar['id'], ['status' => 'draft']));
		foreach (['js_tools_leiter', 'js_tools_minileiter', 'js_tools_schnupperleiter'] as $role) {
			TestState::$users[12] = new WP_User(12, [$role]);
			self::assertFalse($this->planning->settings()['canManage']);
			self::assertSame($published, $this->planning->event($published['id']));
			$this->failure(404, fn() => $this->planning->event($draft['id']));
			$this->failure(403, fn() => $this->calendar());
		}
		TestState::$users = []; TestState::$currentUser = 0;
		foreach ([fn() => $this->planning->settings(), fn() => $this->planning->semesters(), fn() => $this->planning->calendars(), fn() => $this->planning->events(), fn() => $this->planning->event($published['id'])] as $operation) { $this->failure(403, $operation); }
		self::assertSame($calendar, $this->planning->calendar($calendar['id'], false));
		self::assertSame([$published], $this->planning->feedEvents($calendar['id'], false));
		$this->failure(404, fn() => $this->planning->feedEvents($calendar['id'], true));
		self::assertSame([], $this->planning->calendars(true));
	}

	public function testCanonicalManagerRolesAndFreshDemotionCheckInsideLock(): void {
		foreach (['administrator', 'js_tools_hauptleiter', 'js_tools_gruppenleiter'] as $role) {
			TestState::$users[12] = new WP_User(12, [$role]);
			self::assertSame(1, $this->calendar()['revision']);
		}
		$this->db->afterLock = static function (): void { TestState::$users[12] = new WP_User(12, ['subscriber']); };
		$this->failure(403, fn() => $this->calendar());
		self::assertCount(3, $this->db->data['calendars']);
		self::assertSame([], $this->db->locks);
	}

	public function testSharedLockProtectsSemesterShorteningAndEventAssignment(): void {
		$calendar = $this->calendar();
		$semester = $this->planning->saveSemester(null, ['title' => 'Synthetic semester', 'startDate' => '2026-03-01', 'endDate' => '2026-03-31']);
		$this->planning->saveEvent(null, $this->body($calendar['id'], ['semesterId' => $semester['id'], 'endsAt' => '2026-04-01']));
		try { $this->planning->saveSemester($semester['id'], ['title' => 'Shorter', 'startDate' => '2026-03-01', 'endDate' => '2026-03-30', 'revision' => 1]); self::fail('Allowed semester to exclude existing event.'); }
		catch (InvalidArgumentException) { self::assertSame($semester + ['eventCount' => 1], $this->planning->semesters()[0]); }
		try { $this->planning->saveEvent(null, $this->body($calendar['id'], ['semesterId' => $semester['id'], 'endsAt' => '2026-04-02'])); self::fail('Allowed event beyond semester.'); }
		catch (InvalidArgumentException) { self::assertCount(1, $this->db->data['events']); }
		$this->failure(404, fn() => $this->planning->saveEvent(null, $this->body(999)));
		$lockQueries = array_values(array_filter($this->db->sql, static fn(string $sql): bool => str_contains($sql, 'GET_LOCK') && str_contains($sql, '_edit_')));
		self::assertCount(1, array_unique($lockQueries));
	}

	public function testReconnectOnWriteFailsClosedAndReleasesLock(): void {
		$this->db->reconnectOn = 'INSERT INTO';
		$this->failure(503, fn() => $this->calendar());
		self::assertSame([], $this->db->data['calendars']); self::assertSame([], $this->db->locks);
		self::assertFalse($this->db->suppressed);
	}

	public function testInclusiveOverlapAndPaginationWithoutSilentTruncation(): void {
		$calendar = $this->calendar();
		for ($i = 0; $i < 3; $i++) { $this->planning->saveEvent(null, $this->body($calendar['id'])); }
		$this->planning->saveEvent(null, $this->body($calendar['id'], ['endsAt' => '2026-03-02']));
		$this->planning->saveEvent(null, $this->body($calendar['id'], ['allDay' => false, 'startsAt' => '2026-03-01T12:00', 'endsAt' => '2026-03-02T00:00']));
		$page = $this->planning->events(['from' => '2026-03-02', 'to' => '2026-03-02', 'page' => 2, 'perPage' => 2], true);
		self::assertSame(3, $page['total']); self::assertCount(1, $page['events']); self::assertSame(3, $page['events'][0]['id']);
		self::assertSame(2, $page['page']); self::assertSame(2, $page['perPage']);
	}

	public function testCollectionAndFeedCapsFailExplicitlyInsteadOfTruncating(): void {
		$calendar = $this->calendar();
		$event = $this->planning->saveEvent(null, $this->body($calendar['id']));
		$row = $this->db->data['events'][$event['id']];
		for ($i = 2; $i <= 5001; $i++) { $this->db->data['events'][$i] = array_replace($row, ['id' => $i]); }
		$this->failure(503, fn() => $this->planning->feedEvents($calendar['id'], true));
		$row = $this->db->data['calendars'][$calendar['id']];
		for ($i = 2; $i <= 100; $i++) { $this->db->data['calendars'][$i] = array_replace($row, ['id' => $i]); }
		try { $this->calendar(); self::fail('Allowed calendar beyond cap.'); } catch (InvalidArgumentException) { self::assertCount(100, $this->planning->calendars()); }
		$this->db->data['calendars'][101] = array_replace($row, ['id' => 101]);
		$this->failure(503, fn() => $this->planning->calendars());
	}

	public function testRoutesUseExpectedNamespacesMethodsAndCanonicalPermissions(): void {
		$base = new wpdb();
		$rest = new RestApi(new JSTools\Team\Profiles($base, new JSTools\Schema($base)), new JSTools\Workspace(new JSTools\Assets()));
		$api = new Api($this->planning, $rest);
		$api->register();
		$routes = TestState::$restRoutes;
		self::assertCount(13, $routes);
		self::assertSame('GET', $routes['js-tools/v1/planning']['methods']);
		foreach (['calendars', 'semesters', 'events'] as $collection) {
			self::assertSame('POST', $routes['js-tools/v1/planning/' . $collection][0]['methods']);
			self::assertSame('PUT', $routes['js-tools/v1/planning/' . $collection . '/(?P<id>[1-9][0-9]*)'][0]['methods']);
		}
		self::assertSame('__return_true', $routes['js-tools/v1/public/planning/events']['permission_callback']);
		$cookie = $_COOKIE;
		try {
			$_COOKIE[LOGGED_IN_COOKIE] = 'test-only-cookie';
			TestState::$cookieUser = 12;
			$request = new WP_REST_Request();
			$request->headers['X-WP-Nonce'] = 'test-only-nonce';
			foreach (['administrator', 'js_tools_hauptleiter', 'js_tools_gruppenleiter'] as $role) {
				TestState::$users[12] = new WP_User(12, [$role]);
				self::assertTrue($routes['js-tools/v1/planning/calendars'][0]['permission_callback']($request));
			}
			TestState::$users[12] = new WP_User(12, ['js_tools_leiter']);
			self::assertSame(403, $routes['js-tools/v1/planning/calendars'][0]['permission_callback']($request)->data['status']);
			self::assertTrue($routes['js-tools/v1/planning']['permission_callback']($request));
			$request->headers = [];
			self::assertSame(401, $routes['js-tools/v1/planning']['permission_callback']($request)->data['status']);
		} finally { $_COOKIE = $cookie; }
	}

	public function testApiMapsInvalidMissingConflictAndStorageErrors(): void {
		$calendar = $this->calendar();
		$base = new wpdb();
		$rest = new RestApi(new JSTools\Team\Profiles($base, new JSTools\Schema($base)), new JSTools\Workspace(new JSTools\Assets()));
		(new Api($this->planning, $rest))->register();
		$request = new class extends WP_REST_Request {
			public function get_body(): string { return json_encode($this->body, JSON_THROW_ON_ERROR); }
		};
		$save = TestState::$restRoutes['js-tools/v1/planning/calendars/(?P<id>[1-9][0-9]*)'][0]['callback'];
		$request->params['id'] = $calendar['id'];
		$request->body = ['title' => 'Bad', 'color' => 'red', 'visibility' => 'public', 'revision' => 1];
		self::assertSame(400, $save($request)->data['status']);
		$request->body['color'] = '#ffffff'; $request->params['id'] = 999;
		self::assertSame(404, $save($request)->data['status']);
		$request->params['id'] = $calendar['id']; $request->body['revision'] = 2;
		self::assertSame(409, $save($request)->data['status']);
		$request->body['revision'] = 1; $this->db->failOn = 'UPDATE';
		$result = $save($request);
		self::assertSame(503, $result->data['status']);
		self::assertStringNotContainsString('synthetic private SQL', $result->message);
	}
}
