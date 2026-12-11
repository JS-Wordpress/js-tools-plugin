<?php

declare(strict_types=1);

namespace JSTools\Planning;

use JSTools\RestApi;

/** Native server-rendered public agenda, including in authenticated editor previews. */
final class Block {
	private const CLOCK_ICON = '<svg class="js-tools-agenda__icon" viewBox="0 0 24 24" width="16" height="16" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true" focusable="false"><circle cx="12" cy="12" r="9"/><path d="M12 7v5l3 2"/></svg>';
	private const PIN_ICON = '<svg class="js-tools-agenda__icon" viewBox="0 0 24 24" width="16" height="16" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true" focusable="false"><path d="M12 21s-7-6.1-7-11a7 7 0 0 1 14 0c0 4.9-7 11-7 11z"/><circle cx="12" cy="10" r="2.5"/></svg>';

	public function __construct(private readonly Planning $planning) {}

	public function register(): void {
		$path = JS_TOOLS_PATH . 'assets/agenda/';
		$url = JS_TOOLS_URL . 'assets/agenda/';
		wp_register_script('js-tools-agenda-editor', $url . 'editor.js', ['wp-blocks', 'wp-element', 'wp-i18n', 'wp-components', 'wp-block-editor', 'wp-server-side-render', 'wp-api-fetch'], (string) filemtime($path . 'editor.js'), true);
		wp_set_script_translations('js-tools-agenda-editor', 'js-tools', JS_TOOLS_PATH . 'languages');
		wp_register_style('js-tools-agenda', $url . 'style.css', [], (string) filemtime($path . 'style.css'));
		register_block_type($path . 'block.json', ['render_callback' => [$this, 'render']]);
	}

	/** @param array<string,mixed> $attributes */
	public function render(array $attributes = []): string {
		// Page caches must not retain events after publication/visibility is revoked.
		if (!defined('DONOTCACHEPAGE')) { define('DONOTCACHEPAGE', true); }
		if (!headers_sent()) { nocache_headers(); }
		$wrapper = '<section ' . get_block_wrapper_attributes(['class' => 'js-tools-agenda'] + self::colorStyle($attributes)) . '>';
		try {
			$calendarId = $this->attribute($attributes, 'calendarId', 0, 0, PHP_INT_MAX);
			$semesterId = $this->attribute($attributes, 'semesterId', 0, 0, PHP_INT_MAX);
			$limit = $this->attribute($attributes, 'limit', 20, 1, 100);
			if ($calendarId > 0) { $this->planning->calendar($calendarId, true); }
			$query = ['page' => 1, 'perPage' => $limit];
			if ($calendarId > 0) { $query['calendarId'] = $calendarId; }
			if ($semesterId > 0) { $query['semesterId'] = $semesterId; }
			$result = $this->planning->events($query, true);
			$calendars = [];
			foreach ($this->planning->calendars(true) as $calendar) {
				if ($calendar['visibility'] === 'public' && ($calendarId === 0 || $calendarId === $calendar['id'])) { $calendars[$calendar['id']] = $calendar; }
			}
			$groups = [];
			foreach ($result['events'] as $event) {
				if (!isset($calendars[$event['calendarId']]) || !in_array($event['status'], ['published', 'cancelled'], true)) { continue; }
				$groups[substr($event['startsAt'], 0, 7)][] = $event;
			}
			ksort($groups);
			$showCalendar = count($calendars) > 1;
			$html = '';
			foreach ($groups as $month => $events) {
				$monthLabel = wp_date('F Y', $this->timestamp($month . '-01'), new \DateTimeZone('UTC'));
				$html .= '<div class="js-tools-agenda__month"><h3 class="js-tools-agenda__month-title"><time datetime="' . esc_attr($month) . '">' . esc_html($monthLabel) . '</time></h3><ul class="js-tools-agenda__events">';
				foreach ($events as $event) { $html .= $this->event($event, $calendars[$event['calendarId']], $showCalendar); }
				$html .= '</ul></div>';
			}
			if ($groups === []) { $html = '<p>' . esc_html__('No upcoming events.', 'js-tools') . '</p>'; }
			$subscriptions = '';
			if ($calendars !== []) {
				$subscriptions .= '<ul class="js-tools-agenda__subscriptions" aria-label="' . esc_attr__('Calendar subscriptions', 'js-tools') . '">';
				foreach ($calendars as $calendar) {
					$subscriptions .= '<li><a rel="noreferrer" href="' . esc_url(rest_url(RestApi::NAMESPACE . '/calendars/' . $calendar['id'] . '/feed.ics')) . '">' . esc_html(sprintf(__('Subscribe to %s', 'js-tools'), $calendar['title'])) . '</a></li>';
				}
				$subscriptions .= '</ul>';
			}
			return $wrapper . $subscriptions . $html . '</section>';
		} catch (\Throwable) {
			return $wrapper . '<p>' . esc_html__('The agenda is currently unavailable.', 'js-tools') . '</p></section>';
		}
	}

	/**
	 * Optional card colours as custom properties. Only plain hex colours reach the style attribute;
	 * anything else falls back to the colours derived from the theme's text colour.
	 *
	 * @param array<string,mixed> $attributes
	 * @return array{style?:string}
	 */
	private static function colorStyle(array $attributes): array {
		$properties = [];
		foreach (['cardColor' => 'card', 'cardTextColor' => 'card-text', 'cardMutedColor' => 'card-muted', 'badgeColor' => 'badge'] as $attribute => $name) {
			$color = $attributes[$attribute] ?? '';
			if (is_string($color) && preg_match('/^#(?:[0-9a-f]{3}|[0-9a-f]{6})$/iD', $color) === 1) {
				$properties[] = '--js-tools-agenda-' . $name . ':' . strtolower($color);
			}
		}
		return $properties === [] ? [] : ['style' => implode(';', $properties)];
	}

	/** @param array<string,mixed> $attributes */
	private function attribute(array $attributes, string $key, int $default, int $min, int $max): int {
		$value = $attributes[$key] ?? $default;
		if (!is_int($value) || $value < $min || $value > $max) { throw new \InvalidArgumentException('Invalid agenda attribute.'); }
		return $value;
	}

	private function timestamp(string $date): int {
		return (new \DateTimeImmutable($date, new \DateTimeZone('UTC')))->getTimestamp();
	}

	private function date(string $date): string {
		return wp_date(get_option('date_format'), $this->timestamp($date), new \DateTimeZone('UTC'));
	}

	/**
	 * @param array<string,mixed> $event
	 * @param array<string,mixed> $calendar
	 */
	private function event(array $event, array $calendar, bool $showCalendar): string {
		$cancelled = $event['status'] === 'cancelled';
		$labels = '';
		if ($showCalendar) { $labels .= '<span class="js-tools-agenda__calendar">' . esc_html($calendar['title']) . '</span>'; }
		if ($cancelled) { $labels .= '<span class="js-tools-agenda__status">' . esc_html__('Cancelled', 'js-tools') . '</span>'; }
		$html = '<li class="js-tools-agenda__event' . ($cancelled ? ' is-cancelled' : '') . '"><article class="js-tools-agenda__card">' . $this->badge($event) . '<div class="js-tools-agenda__body">';
		if ($labels !== '') { $html .= '<p class="js-tools-agenda__labels">' . $labels . '</p>'; }
		$html .= '<h4 class="js-tools-agenda__title">' . esc_html($event['title']) . '</h4><p class="js-tools-agenda__meta"><span class="js-tools-agenda__time">' . self::CLOCK_ICON . '<span>' . $this->interval($event) . '</span></span>';
		if ($event['location'] !== '') { $html .= '<span class="js-tools-agenda__location">' . self::PIN_ICON . '<span>' . esc_html($event['location']) . '</span></span>'; }
		$html .= '</p>';
		if ($event['description'] !== '') { $html .= '<p class="js-tools-agenda__description">' . nl2br(esc_html($event['description'])) . '</p>'; }
		return $html . '</div></article></li>';
	}

	/** Compact visual date column; screen readers get the full localized date instead. @param array<string,mixed> $event */
	private function badge(array $event): string {
		$utc = new \DateTimeZone('UTC');
		$first = substr($event['startsAt'], 0, 10);
		$last = $event['allDay'] ? $this->lastDay($event) : $first;
		$start = $this->timestamp($first);
		$end = $this->timestamp($last);
		$day = wp_date('j', $start, $utc);
		$month = wp_date('M', $start, $utc);
		$weekday = wp_date('D', $start, $utc);
		$label = $this->date($first);
		if ($last !== $first) {
			$day .= '–' . wp_date('j', $end, $utc);
			$endMonth = wp_date('M', $end, $utc);
			if ($endMonth !== $month) { $month .= '–' . $endMonth; }
			$weekday .= '–' . wp_date('D', $end, $utc);
			$label .= ' – ' . $this->date($last);
		}
		return '<time class="js-tools-agenda__date' . ($last !== $first ? ' is-range' : '') . '" datetime="' . esc_attr($first) . '"><span class="js-tools-agenda__sr">' . esc_html($label) . '</span><span class="js-tools-agenda__day" aria-hidden="true">' . esc_html($day) . '</span><span class="js-tools-agenda__month-short" aria-hidden="true">' . esc_html($month) . '</span><span class="js-tools-agenda__weekday" aria-hidden="true">' . esc_html($weekday) . '</span></time>';
	}

	/** All-day ends are exclusive; the last occupied day is one day earlier. @param array<string,mixed> $event */
	private function lastDay(array $event): string {
		return (new \DateTimeImmutable($event['endsAt'], new \DateTimeZone('UTC')))->modify('-1 day')->format('Y-m-d');
	}

	/** @param array<string,mixed> $event */
	private function interval(array $event): string {
		// The date column already shows all-day ranges.
		if ($event['allDay']) { return esc_html__('All day', 'js-tools'); }
		$zone = new \DateTimeZone($event['timezone']);
		$start = new \DateTimeImmutable($event['startsAt'], $zone);
		$end = new \DateTimeImmutable($event['endsAt'], $zone);
		$format = get_option('time_format');
		$endLabel = (substr($event['startsAt'], 0, 10) !== substr($event['endsAt'], 0, 10) ? $this->date(substr($event['endsAt'], 0, 10)) . ' ' : '') . wp_date($format, $end->getTimestamp(), $zone);
		$html = '<time datetime="' . esc_attr($start->format(DATE_ATOM)) . '">' . esc_html(wp_date($format, $start->getTimestamp(), $zone)) . '</time> – <time datetime="' . esc_attr($end->format(DATE_ATOM)) . '">' . esc_html($endLabel) . '</time>';
		if ($event['timezone'] !== wp_timezone_string()) { $html .= ' <span class="js-tools-agenda__timezone">' . esc_html($event['timezone']) . '</span>'; }
		return $html;
	}
}
