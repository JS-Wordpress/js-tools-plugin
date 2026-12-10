<?php

declare(strict_types=1);

namespace JSTools\Planning;

/** Bounded, deliberately non-recurring RFC 5545 preview. Never performs I/O. */
final class Import {
	/** @return array{events:list<array<string,mixed>>,warnings:list<string>,skipped:int,total:int} */
	public static function preview(string $content, int $calendarId, int $semesterId, string $timezone): array {
		Definition::positiveId($calendarId);
		Definition::positiveId($semesterId);
		Definition::timezone($timezone);
		$lines = self::lines($content);
		$stack = []; $counts = []; $calendar = []; $entries = []; $zones = []; $warnings = [];
		$entry = null; $closed = false;
		foreach ($lines as $line) {
			try { [$name, $params, $value] = self::property($line); }
			catch (\InvalidArgumentException $error) {
				if (in_array('VEVENT', $stack, true) && preg_match('/\A(?:BEGIN|END)(?:[;:]|\z)/i', $line) !== 1) { $entry['invalid'] = true; continue; }
				throw $error;
			}
			$parent = $stack === [] ? '' : $stack[count($stack) - 1];
			if ($name === 'BEGIN') {
				$component = strtoupper($value);
				$allowed = ($parent === '' && !$closed && $component === 'VCALENDAR')
					|| ($parent === 'VCALENDAR' && !in_array($component, ['VCALENDAR', 'VALARM', 'STANDARD', 'DAYLIGHT'], true))
					|| ($parent === 'VEVENT' && $component === 'VALARM')
					|| ($parent === 'VTIMEZONE' && in_array($component, ['STANDARD', 'DAYLIGHT'], true));
				if ($params !== [] || !$allowed || preg_match('/\A[A-Z0-9-]{1,64}\z/', $component) !== 1) { throw new \InvalidArgumentException(__('Invalid calendar component nesting.', 'js-tools')); }
				$stack[] = $component; $counts[] = 0;
				if ($component === 'VEVENT') {
					if (count($entries) >= 200) { throw new \InvalidArgumentException(__('Import at most 200 events.', 'js-tools')); }
					$entry = ['properties' => [], 'invalid' => false, 'alarm' => false];
				} elseif ($component === 'VALARM') { $entry['alarm'] = true; }
				elseif ($component !== 'VCALENDAR' && $component !== 'STANDARD' && $component !== 'DAYLIGHT') { $warnings[] = __('Unsupported calendar components were ignored; custom timezone definitions are not used.', 'js-tools'); }
				continue;
			}
			if ($name === 'END') {
				if ($params !== [] || $parent === '' || strtoupper($value) !== $parent) { throw new \InvalidArgumentException(__('Invalid calendar component closing.', 'js-tools')); }
				array_pop($stack); array_pop($counts);
				if ($parent === 'VEVENT') { $entries[] = $entry; $entry = null; }
				if ($parent === 'VCALENDAR') { $closed = true; }
				continue;
			}
			if ($parent === '' || ++$counts[count($counts) - 1] > 128) { throw new \InvalidArgumentException(__('Invalid calendar structure or too many component properties.', 'js-tools')); }
			if ($parent === 'VEVENT') { $entry['properties'][] = [$name, $params, $value]; }
			elseif ($parent === 'VCALENDAR') {
				if (isset($calendar[$name]) && in_array($name, ['VERSION', 'PRODID', 'CALSCALE', 'METHOD'], true)) { throw new \InvalidArgumentException(__('Duplicate calendar property.', 'js-tools')); }
				$calendar[$name] = [$params, $value];
			} elseif ($parent === 'VTIMEZONE' && $name === 'TZID') { $zones[] = $value; }
		}
		if (!$closed || $stack !== [] || ($calendar['VERSION'] ?? null) !== [[], '2.0'] || !isset($calendar['PRODID']) || $calendar['PRODID'][0] !== [] || $calendar['PRODID'][1] === '' || (isset($calendar['CALSCALE']) && $calendar['CALSCALE'] !== [[], 'GREGORIAN'])) { throw new \InvalidArgumentException(__('Provide one complete version 2.0 Gregorian VCALENDAR.', 'js-tools')); }
		if (isset($calendar['METHOD'])) { $warnings[] = __('Calendar scheduling method ignored; preview creates new drafts only.', 'js-tools'); }
		$events = [];
		foreach ($entries as $index => $item) {
			$notes = [];
			try {
				if ($item['invalid']) { throw new \InvalidArgumentException(__('Malformed event property.', 'js-tools')); }
				if ($item['alarm']) { $notes[] = __('Alarms ignored.', 'js-tools'); }
				$events[] = self::event($item['properties'], $calendarId, $semesterId, $timezone, $zones, $notes);
			} catch (\InvalidArgumentException $error) {
				/* translators: %s: reason the imported event was skipped. */
				$notes[] = sprintf(__('Skipped: %s', 'js-tools'), $error->getMessage());
			}
			/* translators: 1: event number in the imported file, 2: warning. */
			foreach (array_unique($notes) as $note) { $warnings[] = sprintf(__('Event %1$d: %2$s', 'js-tools'), $index + 1, $note); }
		}
		return ['events' => $events, 'warnings' => array_values(array_unique($warnings)), 'skipped' => count($entries) - count($events), 'total' => count($entries)];
	}

	/** @return list<string> */
	private static function lines(string $content): array {
		if (strlen($content) > 524288) { throw new \InvalidArgumentException(__('Calendar exceeds 512 KiB.', 'js-tools')); }
		$content = str_starts_with($content, "\xEF\xBB\xBF") ? substr($content, 3) : $content;
		$content = str_replace("\r\n", "\n", $content);
		if (preg_match('/[\x00-\x08\x0b-\x1f\x7f]/', $content) === 1) { throw new \InvalidArgumentException(__('Invalid calendar control characters.', 'js-tools')); }
		$physical = explode("\n", $content);
		if (count($physical) > 20000) { throw new \InvalidArgumentException(__('Too many calendar lines.', 'js-tools')); }
		if (end($physical) === '') { array_pop($physical); }
		$lines = [];
		foreach ($physical as $line) {
			if ($line === '') { throw new \InvalidArgumentException(__('Empty calendar content line.', 'js-tools')); }
			if ($line[0] === ' ' || $line[0] === "\t") {
				if ($lines === []) { throw new \InvalidArgumentException(__('Invalid calendar folding.', 'js-tools')); }
				$lines[count($lines) - 1] .= substr($line, 1);
			} else { $lines[] = $line; }
			if (strlen($lines[count($lines) - 1]) > 32768) { throw new \InvalidArgumentException(__('Calendar content line is too long.', 'js-tools')); }
		}
		foreach ($lines as $line) { if (preg_match('//u', $line) !== 1) { throw new \InvalidArgumentException(__('Calendar must use UTF-8.', 'js-tools')); } }
		return $lines;
	}

	/** @return array{string,array<string,string>,string} */
	private static function property(string $line): array {
		$quoted = false; $colon = null;
		for ($i = 0, $length = strlen($line); $i < $length; ++$i) {
			if ($line[$i] === '"') { $quoted = !$quoted; }
			if ($line[$i] === ':' && !$quoted) { $colon = $i; break; }
		}
		if ($colon === null || $colon > 2048) { throw new \InvalidArgumentException(__('Malformed calendar property.', 'js-tools')); }
		$parts = preg_split('/;(?=(?:[^\"]*\"[^\"]*\")*[^\"]*$)/', substr($line, 0, $colon));
		if ($parts === false || count($parts) > 17) { throw new \InvalidArgumentException(__('Too many calendar parameters.', 'js-tools')); }
		$name = strtoupper(array_shift($parts)); $params = [];
		if (preg_match('/\A[A-Z0-9-]{1,64}\z/', $name) !== 1) { throw new \InvalidArgumentException(__('Malformed property name.', 'js-tools')); }
		foreach ($parts as $part) {
			if (preg_match('/\A([A-Za-z0-9-]{1,64})=(?:"([^"\r\n]*)"|([^":;,\s]+))\z/', $part, $match) !== 1) { throw new \InvalidArgumentException(__('Unsupported or malformed property parameter.', 'js-tools')); }
			$key = strtoupper($match[1]);
			if (isset($params[$key])) { throw new \InvalidArgumentException(__('Duplicate property parameter.', 'js-tools')); }
			$params[$key] = $match[3] ?? $match[2];
		}
		return [$name, $params, substr($line, $colon + 1)];
	}

	/** @param list<array{string,array<string,string>,string}> $properties @param list<string> $zones @param list<string> $notes @return array<string,mixed> */
	private static function event(array $properties, int $calendarId, int $semesterId, string $timezone, array $zones, array &$notes): array {
		$fields = []; $singletons = [];
		foreach ($properties as [$name, $params, $value]) {
			if (in_array($name, ['SUMMARY', 'DESCRIPTION', 'LOCATION', 'DTSTART', 'DTEND', 'UID', 'DTSTAMP', 'LAST-MODIFIED', 'CREATED', 'SEQUENCE', 'STATUS', 'CLASS', 'TRANSP', 'ORGANIZER', 'URL', 'GEO', 'PRIORITY'], true)) {
				if (isset($singletons[$name])) { throw new \InvalidArgumentException(__('Duplicate event property.', 'js-tools')); }
				$singletons[$name] = true;
			}
			if (in_array($name, ['RRULE', 'RDATE', 'EXDATE', 'EXRULE', 'RECURRENCE-ID'], true)) { throw new \InvalidArgumentException(__('Recurrence is unsupported and is never expanded.', 'js-tools')); }
			if ($name === 'DURATION') { throw new \InvalidArgumentException(__('DURATION is unsupported; provide DTEND.', 'js-tools')); }
			if (in_array($name, ['SUMMARY', 'DESCRIPTION', 'LOCATION', 'DTSTART', 'DTEND'], true)) {
				$fields[$name] = [$params, $value];
			} elseif (!in_array($name, ['UID', 'DTSTAMP', 'LAST-MODIFIED', 'CREATED', 'SEQUENCE'], true)) {
				$notes[] = $name === 'ATTACH' ? __('Attachments ignored; nothing is fetched or executed.', 'js-tools') : __('Unsupported event metadata ignored; imported status is draft.', 'js-tools');
			}
		}
		if (!isset($fields['DTSTART'], $fields['SUMMARY'])) { throw new \InvalidArgumentException(__('DTSTART and SUMMARY are required.', 'js-tools')); }
		[$start, $zone, $allDay, $floating] = self::dateValue($fields['DTSTART'], $timezone, $zones);
		if ($floating) { $notes[] = __('Floating times interpreted in the destination timezone.', 'js-tools'); }
		if (isset($fields['DTEND'])) {
			[$end, $endZone, $endAllDay, $endFloating] = self::dateValue($fields['DTEND'], $timezone, $zones);
			if ($allDay !== $endAllDay || $floating !== $endFloating) { throw new \InvalidArgumentException(__('DTSTART and DTEND must use compatible value types.', 'js-tools')); }
			if (!$allDay && $zone !== $endZone) {
				$end = Definition::localTime($end, $endZone)->setTimezone(new \DateTimeZone($zone))->format('Y-m-d\TH:i:s');
				if (!str_ends_with($end, ':00')) { throw new \InvalidArgumentException(__('Timezone conversion requires unsupported seconds.', 'js-tools')); }
				$end = substr($end, 0, -3);
			}
		} elseif ($allDay) { $end = (new \DateTimeImmutable($start, new \DateTimeZone('UTC')))->modify('+1 day')->format('Y-m-d'); }
		else { throw new \InvalidArgumentException(__('Timed events without DTEND are unsupported.', 'js-tools')); }
		$text = [];
		foreach (['SUMMARY', 'DESCRIPTION', 'LOCATION'] as $name) {
			[$params, $value] = $fields[$name] ?? [[], ''];
			if (array_diff(array_keys($params), ['VALUE', 'LANGUAGE', 'ALTREP']) !== [] || (isset($params['VALUE']) && strtoupper($params['VALUE']) !== 'TEXT')) { throw new \InvalidArgumentException(__('Unsupported text parameters.', 'js-tools')); }
			if (isset($params['ALTREP'])) { $notes[] = __('Alternate text representation ignored; nothing is fetched.', 'js-tools'); }
			for ($i = 0, $length = strlen($value); $i < $length; ++$i) {
				if ($value[$i] !== '\\') { continue; }
				++$i;
				if ($i === $length || !str_contains('\\nN;,', $value[$i])) { throw new \InvalidArgumentException(__('Invalid TEXT escape.', 'js-tools')); }
			}
			$text[$name] = preg_replace_callback('/\\\\([\\\\nN;,])/', static fn(array $match): string => in_array($match[1], ['n', 'N'], true) ? "\n" : $match[1], $value);
		}
		return Definition::event(['calendarId' => $calendarId, 'semesterId' => $semesterId, 'title' => $text['SUMMARY'], 'description' => $text['DESCRIPTION'], 'location' => $text['LOCATION'], 'allDay' => $allDay, 'startsAt' => $start, 'endsAt' => $end, 'timezone' => $zone, 'status' => 'draft']);
	}

	/** @param array{array<string,string>,string} $property @param list<string> $zones @return array{string,string,bool,bool} */
	private static function dateValue(array $property, string $timezone, array $zones): array {
		[$params, $value] = $property;
		if (array_diff(array_keys($params), ['VALUE', 'TZID']) !== []) { throw new \InvalidArgumentException(__('Unsupported date parameters.', 'js-tools')); }
		$type = strtoupper($params['VALUE'] ?? 'DATE-TIME');
		if ($type === 'DATE') {
			if (isset($params['TZID']) || preg_match('/\A([0-9]{4})([0-9]{2})([0-9]{2})\z/', $value, $m) !== 1) { throw new \InvalidArgumentException(__('Invalid DATE value.', 'js-tools')); }
			return [Definition::date("$m[1]-$m[2]-$m[3]"), $timezone, true, false];
		}
		if ($type !== 'DATE-TIME' || preg_match('/\A([0-9]{4})([0-9]{2})([0-9]{2})T([0-9]{2})([0-9]{2})([0-9]{2})(Z?)\z/', $value, $m) !== 1) { throw new \InvalidArgumentException(__('Invalid DATE-TIME value.', 'js-tools')); }
		if ($m[6] !== '00') { throw new \InvalidArgumentException(__('Nonzero seconds cannot be represented without loss.', 'js-tools')); }
		if ($m[7] === 'Z' && isset($params['TZID'])) { throw new \InvalidArgumentException(__('UTC times must not have TZID.', 'js-tools')); }
		$zone = $m[7] === 'Z' ? 'UTC' : ($params['TZID'] ?? $timezone);
		if (in_array($zone, $zones, true)) { throw new \InvalidArgumentException(__('Custom timezone definitions are unsupported.', 'js-tools')); }
		Definition::timezone($zone);
		$local = "$m[1]-$m[2]-$m[3]T$m[4]:$m[5]";
		Definition::localTime($local, $zone);
		return [$local, $zone, false, $m[7] !== 'Z' && !isset($params['TZID'])];
	}
}
