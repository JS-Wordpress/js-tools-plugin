<?php

declare(strict_types=1);

use JSTools\Planning\Definition;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/WordPressDoubles.php';
require_once __DIR__ . '/PlanningTestSupport.php';

final class PlanningDomainTest extends TestCase {
	private function event(array $replace = []): array {
		return array_replace(['calendarId' => 1, 'semesterId' => null, 'title' => 'Synthetic event', 'description' => '', 'location' => '', 'allDay' => false, 'startsAt' => '2026-03-28T14:00', 'endsAt' => '2026-03-28T16:00', 'timezone' => 'Europe/Zurich', 'status' => 'published'], $replace);
	}

	public function testAcceptedFixedZoneAliasesResolveOrdinaryWallTimes(): void {
		foreach (['GMT' => '+00:00', 'CET' => '+01:00'] as $zone => $offset) {
			self::assertSame($zone, Definition::timezone($zone));
			self::assertSame('2026-01-15T12:00:00' . $offset, Definition::localTime('2026-01-15T12:00', $zone)->format(DATE_ATOM));
		}
	}

	public function testLocalTimesRejectDstGapsAndBothAmbiguousOccurrences(): void {
		foreach (['2026-03-29T02:30', '2026-10-25T02:30'] as $time) {
			try { Definition::event($this->event(['startsAt' => $time, 'endsAt' => substr($time, 0, 10) . 'T04:00'])); self::fail('Accepted nonexistent or ambiguous local time.'); }
			catch (InvalidArgumentException) { self::assertTrue(true); }
		}
		self::assertSame('2026-03-28T14:00', Definition::event($this->event())['startsAt']);
	}

	public function testAllDayEndIsExclusiveAndTimedMidnightDoesNotOccupyNextDay(): void {
		$semester = ['startDate' => '2026-03-28', 'endDate' => '2026-03-28'];
		$event = Definition::event($this->event(['allDay' => true, 'startsAt' => '2026-03-28', 'endsAt' => '2026-03-29']));
		Definition::withinSemester($event, $semester);
		Definition::withinSemester(Definition::event($this->event(['endsAt' => '2026-03-29T00:00'])), $semester);
		self::assertSame(['2026-03-28', '2026-03-28'], Definition::occupiedDates($event));
		$this->expectException(InvalidArgumentException::class);
		Definition::withinSemester(Definition::event($this->event(['endsAt' => '2026-03-29T00:01'])), $semester);
	}

	public function testFullPayloadsRejectUnsafeOrUnknownValues(): void {
		foreach ([['timezone' => '+02:00'], ['timezone' => 'Not/AZone'], ['startsAt' => '2026-02-30T12:00'], ['startsAt' => '1999-03-28T14:00'], ['endsAt' => '2026-03-28T14:00'], ['title' => str_repeat('ä', 161)], ['title' => "\u{00a0}\u{2003}"], ['description' => '<script>'], ['uid' => 'client'], ['semesterId' => 0], ['allDay' => 'false'], ['status' => 'deleted']] as $replace) {
			try { Definition::event($this->event($replace)); self::fail('Accepted invalid event.'); }
			catch (InvalidArgumentException) { self::assertTrue(true); }
		}
		$body = $this->event(); unset($body['description']);
		$this->expectException(InvalidArgumentException::class); Definition::event($body);
	}

	public function testCalendarAndSemesterRequireExplicitBoundedValues(): void {
		self::assertSame(['title' => 'Calendar', 'color' => '#aa00FF', 'visibility' => 'internal'], Definition::calendar(['title' => 'Calendar', 'color' => '#aa00FF', 'visibility' => 'internal']));
		foreach ([['title' => 'Calendar', 'color' => '#ffffff'], ['title' => 'Calendar', 'color' => 'red', 'visibility' => 'public']] as $body) {
			try { Definition::calendar($body); self::fail('Accepted invalid calendar.'); } catch (InvalidArgumentException) { self::assertTrue(true); }
		}
		$this->expectException(InvalidArgumentException::class);
		Definition::semester(['title' => 'Semester', 'startDate' => '2026-03-01', 'endDate' => '2026-02-28']);
	}

	public function testQueryBoundsAreInclusiveBoundedAndStrict(): void {
		$q = Definition::query(['from' => '2024-01-01', 'to' => '2024-12-31', 'page' => '2', 'perPage' => '100'], 'UTC');
		self::assertSame(2, $q['page']); self::assertSame(100, $q['perPage']);
		foreach ([['from' => '2024-01-01', 'to' => '2025-01-01'], ['perPage' => 101], ['page' => '1.5'], ['calendarId' => -1]] as $query) {
			try { Definition::query($query, 'UTC'); self::fail('Accepted invalid query.'); } catch (InvalidArgumentException) { self::assertTrue(true); }
		}
	}
}
