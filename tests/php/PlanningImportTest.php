<?php

declare(strict_types=1);

use JSTools\Planning\Import;
use JSTools\Planning\ICalendar;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/WordPressDoubles.php';
require_once __DIR__ . '/PlanningTestSupport.php';

final class PlanningImportTest extends TestCase {
	private function calendar(string $events): string {
		return "BEGIN:VCALENDAR\r\nVERSION:2.0\r\nPRODID:-//Synthetic//EN\r\n" . $events . "END:VCALENDAR\r\n";
	}

	private function event(string $extra = '', string $start = 'DTSTART:20260328T120000Z', string $end = 'DTEND:20260328T130000Z'): string {
		return "BEGIN:VEVENT\r\nSUMMARY:Synthetic\r\n$start\r\n" . ($end === '' ? '' : "$end\r\n") . $extra . "END:VEVENT\r\n";
	}

	private function preview(string $content): array { return Import::preview($content, 7, 9, 'Europe/Zurich'); }

	public function testImportsOnlyNewLocalDraftFields(): void {
		$result = $this->preview($this->calendar($this->event("UID:private-identity\r\nORGANIZER:mailto:private@example.test\r\nX-PRIVATE:secret\r\n")));
		self::assertSame(1, $result['total']);
		self::assertSame(0, $result['skipped']);
		self::assertSame(['calendarId' => 7, 'semesterId' => 9, 'title' => 'Synthetic', 'description' => '', 'location' => '', 'allDay' => false, 'startsAt' => '2026-03-28T12:00', 'endsAt' => '2026-03-28T13:00', 'timezone' => 'UTC', 'status' => 'draft'], $result['events'][0]);
		self::assertStringNotContainsString('private', json_encode($result, JSON_THROW_ON_ERROR));
	}

	public function testBomFoldingUnicodeQuotedTimezoneAndEscapedText(): void {
		$content = $this->calendar($this->event("DESCRIPTION:Line 1\\nLine 2\\, yes\\; path\\\\end\r\nLOCATION;ALTREP=\"https://invalid.test/a:b\":Hall\r\n", 'DTSTART;TZID="Europe/Zurich":20260328T140000', 'DTEND;TZID="Europe/Zurich":20260328T160000'));
		$content = str_replace('SUMMARY:Synthetic', "SUMMARY:Grüe\r\n tzi", $content);
		$result = $this->preview("\xEF\xBB\xBF" . str_replace("\r\n", "\n", $content));
		self::assertSame('Grüetzi', $result['events'][0]['title']);
		self::assertSame("Line 1\nLine 2, yes; path\\end", $result['events'][0]['description']);
		self::assertSame('Europe/Zurich', $result['events'][0]['timezone']);
		self::assertNotEmpty($result['warnings']);
		$split = str_replace('SUMMARY:Synthetic', "SUMMARY:Gr\xC3\r\n \xBCezi", $this->calendar($this->event()));
		self::assertSame('Grüezi', $this->preview($split)['events'][0]['title']);
	}

	public function testAllDayEndIsExclusiveAndMissingEndDefaultsToOneDay(): void {
		$result = $this->preview($this->calendar($this->event('', 'DTSTART;VALUE=DATE:20260228', '') . $this->event('', 'DTSTART;VALUE=DATE:20260301', 'DTEND;VALUE=DATE:20260304')));
		self::assertSame('2026-03-01', $result['events'][0]['endsAt']);
		self::assertSame('2026-03-04', $result['events'][1]['endsAt']);
		self::assertTrue($result['events'][0]['allDay']);
	}

	public function testFloatingRequiresWarningAndDifferentExplicitZonesPreserveInstants(): void {
		$result = $this->preview($this->calendar($this->event('', 'DTSTART:20260328T140000', 'DTEND:20260328T150000') . $this->event('', 'DTSTART;TZID=Europe/Zurich:20260328T140000', 'DTEND:20260328T150000Z')));
		self::assertSame('2026-03-28T14:00', $result['events'][0]['startsAt']);
		self::assertStringContainsString('Floating', implode(' ', $result['warnings']));
		self::assertSame('2026-03-28T16:00', $result['events'][1]['endsAt']);
	}

	public function testGeneratedSerializerRoundtripPreservesValuesAndInstants(): void {
		$original = ['uid' => 'not-authoritative', 'revision' => 4, 'updatedAt' => '2026-01-01T12:00', 'createdAt' => '2026-01-01T12:00', 'title' => str_repeat('Ü', 50), 'description' => "One\nTwo, three; \\four", 'location' => 'Hall', 'allDay' => false, 'startsAt' => '2026-03-28T14:00', 'endsAt' => '2026-03-29T16:00', 'timezone' => 'Europe/Zurich', 'status' => 'published'];
		$content = (new ICalendar())->serialize(['title' => 'Synthetic'], [$original, array_replace($original, ['allDay' => true, 'startsAt' => '2026-03-28', 'endsAt' => '2026-03-31'])]);
		$result = $this->preview($content);
		self::assertSame(2, count($result['events']));
		self::assertSame($original['title'], $result['events'][0]['title']);
		self::assertSame($original['description'], $result['events'][0]['description']);
		self::assertSame('2026-03-28T13:00', $result['events'][0]['startsAt']);
		self::assertSame('2026-03-29T14:00', $result['events'][0]['endsAt']);
		self::assertSame('2026-03-31', $result['events'][1]['endsAt']);
	}

	public function testInvalidEventValuesAreSkippedWithoutTimeNormalization(): void {
		$cases = [
			$this->event('', 'DTSTART;TZID=Europe/Zurich:20260329T023000', 'DTEND;TZID=Europe/Zurich:20260329T040000'),
			$this->event('', 'DTSTART;TZID=Europe/Zurich:20261025T023000', 'DTEND;TZID=Europe/Zurich:20261025T040000'),
			$this->event('', 'DTSTART:20260230T120000Z'),
			$this->event('', 'DTSTART:20260328T240000Z'),
			$this->event('', 'DTSTART:20260328T120001Z'),
			$this->event('', 'DTSTART:20260328T120060Z'),
			$this->event('', 'DTSTART:20260328T1200Z'),
			$this->event('', 'DTSTART;TZID=UTC:20260328T120000Z'),
			$this->event('', 'DTSTART;VALUE=DATE:20260328'),
			$this->event('', 'DTSTART:20260328T120000Z', ''),
			$this->event('SUMMARY:Duplicate' . "\r\n"),
			$this->event("UID:first\r\nUID:second\r\n"),
			$this->event('SUMMARY' . str_repeat(';X-PARAM=x', 17) . ":Too many\r\n"),
			$this->event("DESCRIPTION:Trailing\\\r\n"),
			$this->event('', 'DTSTART;TZID=UTC;TZID=UTC:20260328T120000'),
			$this->event("DESCRIPTION:Bad\\xescape\r\n"),
			$this->event("DURATION:PT1H\r\n"),
			$this->event('', 'DTSTART;TZID=Custom/Zone:20260328T120000'),
			$this->event('', 'DTSTART:20260328T120000Z', 'DTEND:20260328T110000Z'),
			$this->event('', 'DTSTART;VALUE=DATE:20260230', 'DTEND;VALUE=DATE:20260301'),
		];
		foreach ($cases as $index => $case) {
			$result = $this->preview($this->calendar($case . $this->event()));
			self::assertSame(2, $result['total'], (string) $index);
			self::assertSame(1, $result['skipped'], (string) $index);
			self::assertCount(1, $result['events'], (string) $index);
			self::assertStringContainsString('Event 1: Skipped:', implode(' ', $result['warnings']), (string) $index);
		}
	}

	public function testRecurrenceIsNeverExpandedAndCustomDefinitionsNeverOverrideIana(): void {
		foreach (['RRULE:FREQ=DAILY;COUNT=99999999', 'RDATE:20260329T120000Z', 'EXDATE:20260329T120000Z', 'RECURRENCE-ID:20260329T120000Z'] as $property) {
			$result = $this->preview($this->calendar($this->event($property . "\r\n")));
			self::assertSame(1, $result['skipped']); self::assertCount(0, $result['events']);
		}
		$result = $this->preview($this->calendar($this->event('', 'DTSTART;TZID=Europe/Zurich:20260328T120000', 'DTEND;TZID=Europe/Zurich:20260328T130000') . "BEGIN:VTIMEZONE\r\nTZID:Europe/Zurich\r\nBEGIN:STANDARD\r\nTZOFFSETTO:+0900\r\nEND:STANDARD\r\nEND:VTIMEZONE\r\n"));
		self::assertSame(1, $result['skipped']);
	}

	public function testAlarmsAttachmentsAndUntrustedPrivateMetadataNeverEnterDraftsOrWarnings(): void {
		$result = $this->preview($this->calendar($this->event("ATTACH:https://invalid.test/secret\r\nBEGIN:VALARM\r\nACTION:PROCEDURE\r\nATTACH:file:///secret\r\nDESCRIPTION:private alarm\r\nEND:VALARM\r\nCOMMENT:private comment\r\nATTENDEE;CN=\"private\":mailto:private@example.test\r\n")));
		self::assertSame(0, $result['skipped']);
		$json = json_encode($result, JSON_THROW_ON_ERROR);
		self::assertStringNotContainsString('private', $json); self::assertStringNotContainsString('secret', $json);
		self::assertStringContainsString('Alarms ignored', $json); self::assertStringContainsString('Attachments ignored', $json);
		$result = $this->preview($this->calendar(str_replace('SUMMARY:Synthetic', 'SUMMARY:<script>alert(1)</script>', $this->event())));
		self::assertSame(1, $result['skipped']);
		self::assertStringNotContainsString('<script>', json_encode($result, JSON_THROW_ON_ERROR));
	}

	public function testMalformedDocumentsAndComplexityLimitsFailClosed(): void {
		$valid = $this->calendar($this->event());
		$cases = [
			'', $this->event(), $valid . $valid, str_replace('END:VEVENT', 'END:VTODO', $valid),
			str_replace('END:VCALENDAR', '', $valid), str_replace('BEGIN:VEVENT', "BEGIN:VEVENT\r\nBEGIN:VEVENT", $valid),
			str_replace('VERSION:2.0', 'VERSION:1.0', $valid), str_replace('VERSION:2.0', "VERSION:2.0\r\nVERSION:2.0", $valid),
			str_replace('PRODID:-//Synthetic//EN' . "\r\n", '', $valid),
			" " . $valid, $valid . 'TRAILING', str_replace('SUMMARY:Synthetic', "SUMMARY:\xFF", $valid),
			str_replace('SUMMARY:Synthetic', "SUMMARY:bad\x00text", $valid),
			str_repeat('a', 524289), $this->calendar(str_repeat($this->event(), 201)),
			$this->calendar($this->event('DESCRIPTION:' . str_repeat('x', 32769) . "\r\n")),
			$this->calendar($this->event(str_repeat("X-PROP:value\r\n", 129))),
			$this->calendar(str_repeat("X-PROP:value\r\n", 20001)),
		];
		foreach ($cases as $index => $case) {
			try { $this->preview($case); self::fail('Accepted invalid document ' . $index); }
			catch (InvalidArgumentException $error) { self::assertNotSame('', $error->getMessage()); }
		}
		self::assertSame(200, $this->preview($this->calendar(str_repeat($this->event(), 200)))['total']);
	}
}
