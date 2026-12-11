<?php

declare(strict_types=1);

use JSTools\Planning\ICalendar;
use JSTools\Planning\Subscriptions;
use JSTools\Planning\Block;
use JSTools\Planning\Schema;
use JSTools\Planning\Planning;
use JSTools\RestApi;
use PHPUnit\Framework\TestCase;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\Attributes\PreserveGlobalState;

#[RunTestsInSeparateProcesses]
#[PreserveGlobalState(false)]
final class PlanningFeedTest extends TestCase {
	private wpdb $db;
	private Subscriptions $subscriptions;
	private Planning $planning;

	protected function setUp(): void {
		require_once __DIR__ . '/PlanningFeedTestSupport.php';
		$this->db = new wpdb();
		$schema = new Schema($this->db);
		// Focus on public/feed policy against the real service, not schema installation.
		(new ReflectionProperty(Schema::class, 'ready'))->setValue($schema, true);
		$this->planning = new Planning($this->db, $schema);
		$rest = (new ReflectionClass(RestApi::class))->newInstanceWithoutConstructor();
		$this->subscriptions = new Subscriptions($this->db, $schema, $this->planning, $rest);
		$this->db->calendars = [1 => ['id' => 1, 'title' => 'Public calendar', 'color' => '#123456', 'visibility' => 'public', 'revision' => 1], 2 => ['id' => 2, 'title' => 'Internal calendar', 'color' => '#123456', 'visibility' => 'internal', 'revision' => 1]];
		$this->db->events = [$this->row(1, 1, 'published', 'Public event'), $this->row(2, 1, 'draft', 'Secret draft'), $this->row(3, 2, 'published', 'Internal event'), $this->row(4, 2, 'draft', 'Internal draft')];
		$_COOKIE[LOGGED_IN_COOKIE] = 'synthetic';
	}

	private function row(int $id, int $calendarId, string $status, string $title): array {
		return ['id' => $id, 'calendar_id' => $calendarId, 'semester_id' => 0, 'title' => $title, 'description' => '<script>never execute</script>', 'location' => '<img src=x>', 'all_day' => 0, 'starts_at' => '2026-12-15T18:00', 'ends_at' => '2026-12-15T19:00', 'timezone' => 'Europe/Zurich', 'status' => $status, 'revision' => 4, 'uid' => '12345678-1234-4123-8123-' . str_pad((string) $id, 12, '0', STR_PAD_LEFT), 'created_at' => '2026-01-01 12:00:00', 'updated_at' => '2026-06-01 12:00:00'];
	}

	private function request(string $method = 'GET', int $id = 2): WP_REST_Request {
		return new WP_REST_Request($method, '/js-tools/v1/planning/calendars/' . $id . '/subscription', ['id' => $id]);
	}

	private function token(string $url): string {
		parse_str(parse_url($url, PHP_URL_QUERY), $query);
		self::assertSame('/js-tools/v1/calendars/2/feed.ics', $query['rest_route']);
		self::assertMatchesRegularExpression('/^[a-f0-9]{64}$/D', $query['token']);
		return $query['token'];
	}

	private function event(): array {
		return ['id' => 1, 'calendarId' => 1, 'uid' => '12345678-1234-4123-8123-123456789abc', 'revision' => 4, 'title' => 'Meeting', 'description' => '', 'location' => '', 'allDay' => false, 'startsAt' => '2026-07-01T18:00', 'endsAt' => '2026-07-01T19:00', 'timezone' => 'Europe/Zurich', 'status' => 'published', 'createdAt' => '2026-01-01T12:00:00Z', 'updatedAt' => '2026-06-01T12:00:00Z'];
	}

	public function testUtcIdentityRevisionAndStableTimestamps(): void {
		$serializer = new ICalendar();
		$ical = $serializer->serialize(['title' => 'Calendar'], [$this->event()]);
		foreach (['UID:12345678-1234-4123-8123-123456789abc', 'SEQUENCE:4', 'DTSTART:20260701T160000Z', 'DTEND:20260701T170000Z', 'DTSTAMP:20260601T120000Z', 'LAST-MODIFIED:20260601T120000Z'] as $line) {
			self::assertStringContainsString($line . "\r\n", $ical);
		}
		self::assertSame($ical, $serializer->serialize(['title' => 'Calendar'], [$this->event()]));
	}

	public function testAllDayExclusiveEndCancellationAndDraftOmission(): void {
		$event = array_replace($this->event(), ['allDay' => true, 'startsAt' => '2026-07-01', 'endsAt' => '2026-07-03', 'status' => 'cancelled']);
		$ical = (new ICalendar())->serialize(['title' => 'Calendar'], [$event, array_replace($event, ['status' => 'draft', 'title' => 'Secret draft'])]);
		self::assertStringContainsString("DTSTART;VALUE=DATE:20260701\r\nDTEND;VALUE=DATE:20260703\r\n", $ical);
		self::assertStringContainsString("STATUS:CANCELLED\r\n", $ical);
		self::assertStringNotContainsString('Secret draft', $ical);
	}

	public function testDraftExportRequiresExplicitOptInAndUsesTentativeStatus(): void {
		$draft = array_replace($this->event(), ['status' => 'draft', 'title' => 'Unpublished plan']);
		$serializer = new ICalendar();
		self::assertStringNotContainsString('Unpublished plan', $serializer->serialize(['title' => 'Calendar'], [$draft]));
		$export = $serializer->serialize(['title' => 'Calendar'], [$draft], true);
		self::assertStringContainsString('Unpublished plan', $export);
		self::assertStringContainsString("STATUS:TENTATIVE\r\n", $export);
		self::assertStringNotContainsString('STATUS:CONFIRMED', $export);
	}

	public function testGetDoesNotGenerateAndRotationRevocationPersistOnlyHash(): void {
		self::assertSame(['active' => false], $this->subscriptions->subscription($this->request())->get_data());
		self::assertSame(0, $this->db->writes);
		$first = $this->subscriptions->subscription($this->request('POST'));
		self::assertSame(200, $first->get_status());
		$token = $this->token($first->get_data()['url']);
		self::assertSame(hash('sha256', $token), $this->db->subscriptions['12:2']['token_hash']);
		self::assertStringNotContainsString($token, serialize($this->db->subscriptions));
		self::assertStringNotContainsString($token, implode("\n", $this->db->sql));
		self::assertSame(['active' => true], $this->subscriptions->subscription($this->request())->get_data());
		$feed = new WP_REST_Request('GET', '/js-tools/v1/calendars/2/feed.ics', ['id' => 2, 'token' => $token]);
		FeedTestState::$actor = 0;
		self::assertSame(200, $this->subscriptions->feed($feed)->get_status());
		self::assertStringNotContainsString('Internal draft', $this->subscriptions->feed($feed)->get_data());
		FeedTestState::$actor = 12;
		$second = $this->subscriptions->subscription($this->request('POST'));
		self::assertNotSame($token, $this->token($second->get_data()['url']));
		self::assertSame(404, $this->subscriptions->feed($feed)->get_status());
		self::assertSame(['deleted' => true], $this->subscriptions->subscription($this->request('DELETE'))->get_data());
		self::assertSame([], $this->db->subscriptions);
		self::assertSame(['active' => false], $this->subscriptions->subscription($this->request())->get_data());
		self::assertSame('no-referrer', $first->get_headers()['Referrer-Policy']);
		self::assertStringContainsString('no-store', $first->get_headers()['Cache-Control']);
	}

	public function testInternalFeedIgnoresAdminCookieAndRechecksOwnerNotCurrentActor(): void {
		$missing = new WP_REST_Request('GET', '/js-tools/v1/calendars/2/feed.ics', ['id' => 2]);
		self::assertSame(404, $this->subscriptions->feed($missing)->get_status());
		$url = $this->subscriptions->subscription($this->request('POST'))->get_data()['url'];
		$request = new WP_REST_Request('GET', '/js-tools/v1/calendars/2/feed.ics', ['id' => 2, 'token' => $this->token($url)]);
		FeedTestState::$actor = 13;
		self::assertSame(200, $this->subscriptions->feed($request)->get_status());
		foreach (['subscriber', 'custom_role'] as $role) {
			FeedTestState::$roles[12] = [$role];
			self::assertSame($this->subscriptions->feed($missing)->get_data(), $this->subscriptions->feed($request)->get_data());
		}
		unset(FeedTestState::$roles[12]);
		self::assertSame(404, $this->subscriptions->feed($request)->get_status());
	}

	public function testSubscriptionOwnershipCannotBeSuppliedByRequestAndLostConnectionFailsClosed(): void {
		$this->subscriptions->subscription($this->request('POST'));
		FeedTestState::$actor = 14;
		FeedTestState::$roles[14] = ['js_tools_leiter'];
		$request = $this->request('DELETE');
		$request->params['userId'] = 12;
		self::assertSame(['deleted' => true], $this->subscriptions->subscription($request)->get_data());
		self::assertArrayHasKey('12:2', $this->db->subscriptions);
		$this->db->reconnectWrite = true;
		self::assertSame(503, $this->subscriptions->subscription($this->request('POST'))->get_status());
		self::assertArrayNotHasKey('14:2', $this->db->subscriptions);
		self::assertFalse($this->db->suppressed);
	}

	public function testCanonicalWriteReadbackAndLockFailureDoNotRevealToken(): void {
		$this->db->lock = false;
		$response = $this->subscriptions->subscription($this->request('POST'));
		self::assertSame(503, $response->get_status());
		self::assertArrayNotHasKey('url', $response->get_data());
		$this->db->lock = true;
		$this->db->failReadback = true;
		$response = $this->subscriptions->subscription($this->request('POST'));
		self::assertSame(503, $response->get_status());
		self::assertArrayNotHasKey('url', $response->get_data());
	}

	public function testPublicFeedNeverLeaksInternalOrDraftAndVisibilityChangeFailsClosed(): void {
		$request = new WP_REST_Request();
		$response = $this->subscriptions->feed($request);
		self::assertSame(200, $response->get_status());
		self::assertStringContainsString('Public event', $response->get_data());
		self::assertStringNotContainsString('Internal event', $response->get_data());
		self::assertStringNotContainsString('Secret draft', $response->get_data());
		$this->db->afterEvents = static function (wpdb $db): void { $db->calendars[1]['visibility'] = 'internal'; };
		self::assertSame(404, $this->subscriptions->feed($request)->get_status());
	}

	public function testRawServingIsLimitedToExactSuccessfulCalendarRouteIncludingHead(): void {
		$response = $this->subscriptions->feed(new WP_REST_Request());
		$server = new WP_REST_Server();
		ob_start();
		self::assertTrue($this->subscriptions->serve(false, $response, new WP_REST_Request(), $server));
		self::assertSame($response->get_data(), ob_get_clean());
		foreach (['/other', '/js-tools/v1/calendars/1/feedXics', '/js-tools/v1/calendars/1/feed.ics/extra'] as $route) {
			self::assertFalse($this->subscriptions->serve(false, $response, new WP_REST_Request('GET', $route), $server));
		}
		ob_start();
		self::assertTrue($this->subscriptions->serve(false, $response, new WP_REST_Request('HEAD'), $server));
		self::assertSame('', ob_get_clean());
		self::assertTrue($this->subscriptions->serve(true, $response, new WP_REST_Request(), $server));
		self::assertFalse($this->subscriptions->serve(false, new WP_REST_Response('error', 404, $response->get_headers()), new WP_REST_Request(), $server));
		self::assertFalse($this->subscriptions->serve(false, new WP_REST_Response('json', 200), new WP_REST_Request(), $server));
	}

	public function testBlockIsPublicEvenForAdminEscapesTextAndValidatesAttributes(): void {
		$block = new Block($this->planning);
		$html = $block->render();
		self::assertStringContainsString('Public event', $html);
		self::assertStringNotContainsString('Secret draft', $html);
		self::assertStringNotContainsString('Internal event', $html);
		self::assertStringNotContainsString('<script>', $html);
		self::assertStringContainsString('&lt;script&gt;', $html);
		self::assertStringContainsString('style="padding:2rem"', $html);
		self::assertStringContainsString('rest_route=/js-tools/v1/calendars/1/feed.ics', $html);
		self::assertStringNotContainsString('calendars/2/feed.ics', $html);
		// Month group, date column, site-timezone label hidden, single-calendar pill hidden.
		self::assertStringContainsString('<time datetime="2026-12">December 2026</time>', $html);
		self::assertStringContainsString('<span class="js-tools-agenda__day" aria-hidden="true">15</span>', $html);
		self::assertStringNotContainsString('js-tools-agenda__timezone', $html);
		self::assertStringNotContainsString('js-tools-agenda__calendar', $html);
		foreach ([['calendarId' => 2], ['calendarId' => '1'], ['calendarId' => -1], ['semesterId' => 1.5], ['limit' => 101], ['limit' => 0]] as $attributes) {
			self::assertStringContainsString('currently unavailable', $block->render($attributes));
		}
	}

	public function testCardColorIsAHexCustomPropertyAndInvalidValuesAreIgnored(): void {
		$block = new Block($this->planning);
		self::assertStringContainsString('style="padding:2rem;--js-tools-agenda-card:#1e40af"', $block->render(['cardColor' => '#1E40AF']));
		self::assertStringContainsString('--js-tools-agenda-card:#fed', $block->render(['cardColor' => '#fed']));
		self::assertStringContainsString('style="padding:2rem;--js-tools-agenda-card:#ffffff;--js-tools-agenda-card-text:#111111;--js-tools-agenda-card-muted:#555555;--js-tools-agenda-badge:#ffcc00"', $block->render(['cardColor' => '#ffffff', 'cardTextColor' => '#111111', 'cardMutedColor' => '#555555', 'badgeColor' => '#FFCC00']));
		self::assertStringContainsString('style="padding:2rem;--js-tools-agenda-badge:#0a0"', $block->render(['cardTextColor' => 'red', 'badgeColor' => '#0a0']));
		foreach (['red;background:url(x)', 'var(--x)', '#12345', 42, ''] as $value) {
			$html = $block->render(['cardColor' => $value]);
			self::assertStringContainsString('style="padding:2rem"', $html);
			self::assertStringContainsString('Public event', $html, 'An invalid colour never hides the agenda.');
		}
	}

	public function testBlockSubscriptionsAppearBeforeEventsAndEmptyState(): void {
		$block = new Block($this->planning);
		foreach ([false, true] as $empty) {
			if ($empty) { $this->db->events = []; }
			$html = $block->render();
			self::assertMatchesRegularExpression('/^<section\b[^>]*><ul class="js-tools-agenda__subscriptions"/', $html);
			self::assertSame(1, substr_count($html, 'js-tools-agenda__subscriptions'));
			self::assertStringContainsString($empty ? 'No upcoming events.' : 'Public event', $html);
			self::assertStringNotContainsString('calendars/2/feed.ics', $html);
		}
	}

	public function testRouteRegistrationHeadersAndCanonicalRoleMatrix(): void {
		$this->subscriptions->register();
		self::assertArrayHasKey('rest_pre_serve_request', FeedTestState::$hooks);
		$routes = array_keys(FeedTestState::$routes);
		$feedRoute = $routes[1];
		self::assertSame(1, preg_match('~^/' . $feedRoute . '$~D', '/js-tools/v1/calendars/1/feed.ics'));
		self::assertSame(0, preg_match('~^/' . $feedRoute . '$~D', '/js-tools/v1/calendars/1/feedXics'));
		$response = $this->subscriptions->headers(new WP_REST_Response([], 404), new WP_REST_Server(), $this->request());
		self::assertStringContainsString('no-store', $response->get_headers()['Cache-Control']);
		self::assertSame('no-referrer', $response->get_headers()['Referrer-Policy']);
		$response = $this->subscriptions->headers(new WP_REST_Response(), new WP_REST_Server(), new WP_REST_Request('GET', '/unrelated'));
		self::assertSame([], $response->get_headers());
		foreach (array_merge(['administrator'], JSTools\Team\RolePolicy::ROLES) as $role) {
			FeedTestState::$roles[12] = [$role];
			self::assertSame(200, $this->subscriptions->subscription($this->request())->get_status());
		}
	}

	public function testTextInjectionAndUtf8OctetFolding(): void {
		$title = str_repeat('😀ä', 40) . ",;\\\r\nBEGIN:VALARM\rEND:VEVENT";
		$ical = (new ICalendar())->serialize(['title' => 'Calendar'], [array_replace($this->event(), ['title' => $title])]);
		foreach (explode("\r\n", $ical) as $line) {
			self::assertLessThanOrEqual(75, strlen($line));
			self::assertSame(1, preg_match('//u', $line));
		}
		$unfolded = str_replace("\r\n ", '', $ical);
		self::assertStringContainsString('\\,\\;\\\\\\nBEGIN:VALARM\\nEND:VEVENT', $unfolded);
		self::assertSame(1, substr_count($ical, "\r\nEND:VEVENT\r\n"));
		self::assertSame(0, preg_match('/(?<!\r)\n|\r(?!\n)/', $ical));
	}
}
