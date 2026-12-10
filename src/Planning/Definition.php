<?php

declare(strict_types=1);

namespace JSTools\Planning;

/** Strict local-time domain values. No client-controlled identities or partial updates. */
final class Definition {
	public const MAX_ID = 9007199254740991;

	public static function positiveId(mixed $value): int {
		if (!is_int($value) || $value < 1 || $value > self::MAX_ID) { throw new \InvalidArgumentException(__('A safe positive integer is required.', 'js-tools')); }
		return $value;
	}

	/** @param array<string,mixed> $body @param list<string> $fields */
	private static function fields(array $body, array $fields): void {
		if (array_diff(array_keys($body), [...$fields, 'revision']) !== [] || array_diff($fields, array_keys($body)) !== []) { throw new \InvalidArgumentException(__('Provide exactly the editable planning fields.', 'js-tools')); }
	}

	private static function text(mixed $value, int $maximum, bool $required = false): string {
		if (!is_string($value) || preg_match('//u', $value) !== 1 || preg_match_all('/./us', $value) > $maximum || preg_match('/[<>\x00-\x08\x0b\x0c\x0e-\x1f\x7f]/u', $value) === 1 || ($required && preg_match('/[^\s\p{Z}]/u', $value) !== 1) || ($required && preg_match('/[\r\n\t]/', $value) === 1)) { throw new \InvalidArgumentException(__('Use bounded plain text.', 'js-tools')); }
		return trim(str_replace(["\r\n", "\r"], "\n", $value));
	}

	public static function date(mixed $value): string {
		if (!is_string($value) || preg_match('/\A(20[0-9]{2}|2100)-([0-9]{2})-([0-9]{2})\z/', $value, $m) !== 1 || !checkdate((int) $m[2], (int) $m[3], (int) $m[1])) { throw new \InvalidArgumentException(__('Use a valid date from 2000 through 2100.', 'js-tools')); }
		return $value;
	}

	public static function timezone(mixed $value): string {
		if (!is_string($value) || !in_array($value, \DateTimeZone::listIdentifiers(\DateTimeZone::ALL_WITH_BC), true)) { throw new \InvalidArgumentException(__('Choose an IANA timezone.', 'js-tools')); }
		return $value;
	}

	public static function localTime(mixed $value, string $timezone): \DateTimeImmutable {
		if (!is_string($value) || preg_match('/\A(.{10})T([0-9]{2}):([0-9]{2})\z/', $value, $m) !== 1 || (int) $m[2] > 23 || (int) $m[3] > 59) { throw new \InvalidArgumentException(__('Use a local date and time.', 'js-tools')); }
		self::date($m[1]);
		$zone = new \DateTimeZone(self::timezone($timezone));
		$wall = new \DateTimeImmutable($value, new \DateTimeZone('UTC'));
		$seconds = $wall->getTimestamp();
		$offsets = [];
		$transitions = $zone->getTransitions($seconds - 172800, $seconds + 172800);
		if ($transitions === false) { $offsets[$zone->getOffset($wall)] = true; }
		else { foreach ($transitions as $transition) { $offsets[$transition['offset']] = true; } }
		$matches = [];
		foreach (array_keys($offsets) as $offset) {
			$candidate = (new \DateTimeImmutable('@' . ($seconds - $offset)))->setTimezone($zone);
			if ($candidate->format('Y-m-d\TH:i') === $value) { $matches[] = $candidate; }
		}
		if (count($matches) !== 1) { throw new \InvalidArgumentException(__('This local time does not exist or is ambiguous because of daylight saving time.', 'js-tools')); }
		return $matches[0];
	}

	/** @param array<string,mixed> $body @return array<string,mixed> */
	public static function calendar(array $body): array {
		self::fields($body, ['title', 'color', 'visibility']);
		if (!is_string($body['color']) || preg_match('/\A#[a-fA-F0-9]{6}\z/', $body['color']) !== 1 || !in_array($body['visibility'], ['public', 'internal'], true)) { throw new \InvalidArgumentException(__('Choose a calendar color and explicit visibility.', 'js-tools')); }
		return ['title' => self::text($body['title'], 100, true), 'color' => $body['color'], 'visibility' => $body['visibility']];
	}

	/** @param array<string,mixed> $body @return array<string,mixed> */
	public static function semester(array $body): array {
		self::fields($body, ['title', 'startDate', 'endDate']);
		$start = self::date($body['startDate']); $end = self::date($body['endDate']);
		if ($end < $start) { throw new \InvalidArgumentException(__('Semester ends must not precede their start.', 'js-tools')); }
		return ['title' => self::text($body['title'], 100, true), 'startDate' => $start, 'endDate' => $end];
	}

	/** @param array<string,mixed> $body @return array<string,mixed> */
	public static function event(array $body): array {
		self::fields($body, ['calendarId', 'semesterId', 'title', 'description', 'location', 'allDay', 'startsAt', 'endsAt', 'timezone', 'status']);
		$calendar = self::positiveId($body['calendarId']);
		$semester = $body['semesterId'] === null ? null : self::positiveId($body['semesterId']);
		$zone = self::timezone($body['timezone']);
		if (!is_bool($body['allDay']) || !in_array($body['status'], ['draft', 'published', 'cancelled'], true)) { throw new \InvalidArgumentException(__('Choose an event status and all-day flag.', 'js-tools')); }
		if ($body['allDay']) { $start = self::date($body['startsAt']); $end = self::date($body['endsAt']); }
		else { $start = self::localTime($body['startsAt'], $zone); $end = self::localTime($body['endsAt'], $zone); }
		if ($end <= $start) { throw new \InvalidArgumentException(__('Event ends must be later than their start.', 'js-tools')); }
		return ['calendarId' => $calendar, 'semesterId' => $semester, 'title' => self::text($body['title'], 160, true), 'description' => self::text($body['description'], 5000), 'location' => self::text($body['location'], 300), 'allDay' => $body['allDay'], 'startsAt' => $body['startsAt'], 'endsAt' => $body['endsAt'], 'timezone' => $zone, 'status' => $body['status']];
	}

	/** @param array<string,mixed> $event @return array{string,string} */
	public static function occupiedDates(array $event): array {
		$end = new \DateTimeImmutable($event['endsAt'], new \DateTimeZone('UTC'));
		if ($event['allDay'] || str_ends_with($event['endsAt'], 'T00:00')) { $end = $end->modify('-1 day'); }
		return [substr($event['startsAt'], 0, 10), $end->format('Y-m-d')];
	}

	/** @param array<string,mixed> $event @param array<string,mixed> $semester */
	public static function withinSemester(array $event, array $semester): void {
		[$first, $last] = self::occupiedDates($event);
		if ($first < $semester['startDate'] || $last > $semester['endDate']) { throw new \InvalidArgumentException(__('The event must fit inside its semester.', 'js-tools')); }
	}

	/** @param array<string,mixed> $query @return array<string,mixed> */
	public static function query(array $query, string $timezone): array {
		$now = new \DateTimeImmutable('now', new \DateTimeZone(self::timezone($timezone)));
		$from = self::date($query['from'] ?? $now->format('Y-m-01'));
		$to = self::date($query['to'] ?? (new \DateTimeImmutable($from, new \DateTimeZone('UTC')))->modify('+6 months')->format('Y-m-d'));
		$days = (new \DateTimeImmutable($from))->diff(new \DateTimeImmutable($to))->days;
		if ($to < $from || $days === false || $days > 365) { throw new \InvalidArgumentException(__('Query at most 366 inclusive days.', 'js-tools')); }
		$result = ['from' => $from, 'to' => $to];
		foreach (['calendarId' => null, 'semesterId' => null, 'page' => 1, 'perPage' => 50] as $key => $default) {
			$value = $query[$key] ?? $default;
			if ($value === null) { $result[$key] = null; continue; }
			if ((!is_int($value) && !is_string($value)) || preg_match('/\A[1-9][0-9]*\z/', (string) $value) !== 1) { throw new \InvalidArgumentException(__('Invalid planning pagination or filter.', 'js-tools')); }
			$number = filter_var($value, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => $key === 'perPage' ? 100 : ($key === 'page' ? 100000 : self::MAX_ID)]]);
			if ($number === false) { throw new \InvalidArgumentException(__('Invalid planning pagination or filter.', 'js-tools')); }
			$result[$key] = $number;
		}
		return $result;
	}
}
