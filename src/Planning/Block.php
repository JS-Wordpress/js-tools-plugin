<?php

declare(strict_types=1);

namespace JSTools\Planning;

use JSTools\RestApi;

/** Native server-rendered public agenda, including in authenticated editor previews. */
final class Block {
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
		$wrapper = '<section ' . get_block_wrapper_attributes(['class' => 'js-tools-agenda']) . '>';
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
				$groups[substr($event['startsAt'], 0, 10)][] = $event;
			}
			ksort($groups);
			$html = '';
			foreach ($groups as $date => $events) {
				$html .= '<div class="js-tools-agenda__day"><h3><time datetime="' . esc_attr($date) . '">' . esc_html($this->date($date)) . '</time></h3><ul class="js-tools-agenda__events">';
				foreach ($events as $event) {
					$calendar = $calendars[$event['calendarId']];
					$cancelled = $event['status'] === 'cancelled';
					$html .= '<li class="js-tools-agenda__event' . ($cancelled ? ' is-cancelled' : '') . '"><article><p class="js-tools-agenda__meta">' . esc_html($calendar['title']) . '</p><h4>' . esc_html($event['title']) . '</h4>';
					if ($cancelled) { $html .= '<p class="js-tools-agenda__status">' . esc_html__('Cancelled', 'js-tools') . '</p>'; }
					$html .= '<p class="js-tools-agenda__time">' . $this->interval($event) . '</p>';
					if ($event['location'] !== '') { $html .= '<p class="js-tools-agenda__location">' . esc_html($event['location']) . '</p>'; }
					if ($event['description'] !== '') { $html .= '<p class="js-tools-agenda__description">' . nl2br(esc_html($event['description'])) . '</p>'; }
					$html .= '</article></li>';
				}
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

	/** @param array<string,mixed> $attributes */
	private function attribute(array $attributes, string $key, int $default, int $min, int $max): int {
		$value = $attributes[$key] ?? $default;
		if (!is_int($value) || $value < $min || $value > $max) { throw new \InvalidArgumentException('Invalid agenda attribute.'); }
		return $value;
	}

	private function date(string $date): string {
		return wp_date(get_option('date_format'), (new \DateTimeImmutable($date, new \DateTimeZone('UTC')))->getTimestamp(), new \DateTimeZone('UTC'));
	}

	/** @param array<string,mixed> $event */
	private function interval(array $event): string {
		if ($event['allDay']) {
			$last = (new \DateTimeImmutable($event['endsAt'], new \DateTimeZone('UTC')))->modify('-1 day')->format('Y-m-d');
			return esc_html__('All day', 'js-tools') . ($last !== $event['startsAt'] ? ' · ' . esc_html($this->date($event['startsAt']) . ' – ' . $this->date($last)) : '');
		}
		$zone = new \DateTimeZone($event['timezone']);
		$start = new \DateTimeImmutable($event['startsAt'], $zone);
		$end = new \DateTimeImmutable($event['endsAt'], $zone);
		$format = get_option('time_format');
		$endLabel = (substr($event['startsAt'], 0, 10) !== substr($event['endsAt'], 0, 10) ? $this->date(substr($event['endsAt'], 0, 10)) . ' ' : '') . wp_date($format, $end->getTimestamp(), $zone);
		return '<time datetime="' . esc_attr($start->format(DATE_ATOM)) . '">' . esc_html(wp_date($format, $start->getTimestamp(), $zone)) . '</time> – <time datetime="' . esc_attr($end->format(DATE_ATOM)) . '">' . esc_html($endLabel) . '</time> <span class="js-tools-agenda__timezone">' . esc_html($event['timezone']) . '</span>';
	}
}
