<?php

declare(strict_types=1);

namespace JSTools\Planning;

/** RFC 5545, sections 3.1, 3.3.11 and 3.8. No transport or authentication state. */
final class ICalendar {
	/** @param array<string,mixed> $calendar @param list<array<string,mixed>> $events */
	public function serialize(array $calendar, array $events, bool $includeDrafts = false): string {
		$lines = ['BEGIN:VCALENDAR', 'VERSION:2.0', 'PRODID:-//JS Tools//Agenda//EN', 'CALSCALE:GREGORIAN', 'X-WR-CALNAME:' . $this->text($calendar['title'])];
		foreach ($events as $event) {
			if (!in_array($event['status'], ['published', 'cancelled'], true) && !($includeDrafts && $event['status'] === 'draft')) { continue; }
			$lines[] = 'BEGIN:VEVENT';
			$lines[] = 'UID:' . $this->text($event['uid']);
			$lines[] = 'SEQUENCE:' . max(0, (int) $event['revision']);
			$stamp = $this->utc($event['updatedAt'], 'UTC');
			$lines[] = 'DTSTAMP:' . $stamp;
			$lines[] = 'LAST-MODIFIED:' . $stamp;
			$lines[] = 'CREATED:' . $this->utc($event['createdAt'], 'UTC');
			foreach (['DTSTART' => 'startsAt', 'DTEND' => 'endsAt'] as $property => $key) {
				$lines[] = $event['allDay'] ? $property . ';VALUE=DATE:' . str_replace('-', '', $event[$key]) : $property . ':' . $this->utc($event[$key], $event['timezone']);
			}
			foreach (['SUMMARY' => 'title', 'DESCRIPTION' => 'description', 'LOCATION' => 'location'] as $property => $key) {
				$lines[] = $property . ':' . $this->text($event[$key]);
			}
			$lines[] = 'STATUS:' . match ($event['status']) { 'cancelled' => 'CANCELLED', 'draft' => 'TENTATIVE', default => 'CONFIRMED' };
			$lines[] = 'END:VEVENT';
		}
		$lines[] = 'END:VCALENDAR';
		return implode("\r\n", array_map([$this, 'fold'], $lines)) . "\r\n";
	}

	private function utc(string $value, string $timezone): string {
		return (new \DateTimeImmutable($value, new \DateTimeZone($timezone)))->setTimezone(new \DateTimeZone('UTC'))->format('Ymd\THis\Z');
	}

	private function text(string $value): string {
		$value = str_replace(["\r\n", "\r"], "\n", $value);
		$value = preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/u', '', $value);
		if ($value === null) { throw new \InvalidArgumentException('Invalid calendar text.'); }
		return str_replace(['\\', ';', ',', "\n"], ['\\\\', '\\;', '\\,', '\\n'], $value);
	}

	private function fold(string $line): string {
		$parts = [];
		while (strlen($line) > 75) {
			$length = 75;
			while ((ord($line[$length]) & 0xC0) === 0x80) { --$length; }
			$parts[] = substr($line, 0, $length);
			$line = ' ' . substr($line, $length);
		}
		$parts[] = $line;
		return implode("\r\n", $parts);
	}
}
