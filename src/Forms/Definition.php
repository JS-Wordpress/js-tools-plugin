<?php

declare(strict_types=1);

namespace JSTools\Forms;

/** Bounded immutable form definitions, with output-specific rules owned by their handlers. */
final class Definition {
	public const MAX_ID = 9007199254740991;

	public static function positiveId(mixed $value): int {
		if (!is_int($value) || $value < 1 || $value > self::MAX_ID) {
			throw new \InvalidArgumentException(__('A safe positive integer is required.', 'js-tools'));
		}
		return $value;
	}

	public static function identifier(mixed $value): string {
		if (!is_string($value) || preg_match('/\A[a-z][a-z0-9_]{0,39}\z/', $value) !== 1) {
			throw new \InvalidArgumentException(__('Choose a stable ASCII field or output ID.', 'js-tools'));
		}
		return $value;
	}

	/** @param array<mixed> $value @param list<string> $allowed */
	public static function keys(array $value, array $allowed): void {
		if (array_diff(array_keys($value), $allowed) !== []) {
			throw new \InvalidArgumentException(__('Unknown form properties are not allowed.', 'js-tools'));
		}
	}

	public static function text(mixed $value, int $maximum): string {
		if (!is_string($value) || preg_match('//u', $value) !== 1 || preg_match_all('/./us', $value) > $maximum || preg_match('/[\x00-\x1f\x7f<>]/u', $value) === 1 || preg_match('/[^\s\p{Z}]/u', $value) !== 1) {
			throw new \InvalidArgumentException(__('Use bounded plain text for titles, labels and options.', 'js-tools'));
		}
		return trim($value);
	}

	/** @param array<string,mixed> $body @param array<string,Output> $handlers @return array<string,mixed> */
	public static function from(array $body, array $handlers): array {
		self::keys($body, ['title', 'enabled', 'fields', 'outputs', 'revision']);
		$title = self::text($body['title'] ?? null, 100);
		if (!isset($body['enabled'], $body['fields'], $body['outputs']) || !is_bool($body['enabled']) || !is_array($body['fields']) || !array_is_list($body['fields']) || count($body['fields']) > 20 || !is_array($body['outputs']) || !array_is_list($body['outputs']) || count($body['outputs']) > 5) {
			throw new \InvalidArgumentException(__('A form needs an enabled flag, up to 20 fields and up to 5 outputs.', 'js-tools'));
		}
		$fields = [];
		$ids = [];
		foreach ($body['fields'] as $field) {
			if (!is_array($field)) {
				throw new \InvalidArgumentException(__('Invalid field definition.', 'js-tools'));
			}
			self::keys($field, ['id', 'type', 'label', 'required', 'options']);
			$id = self::identifier($field['id'] ?? null);
			$type = $field['type'] ?? null;
			if (isset($ids[$id]) || !in_array($type, ['text', 'textarea', 'email', 'number', 'date', 'checkbox', 'select'], true) || !isset($field['required']) || !is_bool($field['required'])) {
				throw new \InvalidArgumentException(__('Use unique IDs, supported types and boolean required flags.', 'js-tools'));
			}
			$ids[$id] = true;
			$clean = ['id' => $id, 'type' => $type, 'label' => self::text($field['label'] ?? null, 100), 'required' => $field['required']];
			if ($type === 'select') {
				$options = $field['options'] ?? null;
				if (!is_array($options) || !array_is_list($options) || count($options) < 1 || count($options) > 30) {
					throw new \InvalidArgumentException(__('Select fields need between 1 and 30 unique options.', 'js-tools'));
				}
				$options = array_map(static fn(mixed $option): string => self::text($option, 100), $options);
				if (count(array_unique($options, SORT_STRING)) !== count($options)) {
					throw new \InvalidArgumentException(__('Select options must be unique.', 'js-tools'));
				}
				$clean['options'] = $options;
			} elseif (array_key_exists('options', $field)) {
				throw new \InvalidArgumentException(__('Only select fields have options.', 'js-tools'));
			}
			$fields[] = $clean;
		}
		$outputs = [];
		$ids = [];
		foreach ($body['outputs'] as $output) {
			if (!is_array($output)) {
				throw new \InvalidArgumentException(__('Invalid output definition.', 'js-tools'));
			}
			$id = self::identifier($output['id'] ?? null);
			$type = $output['type'] ?? null;
			if (isset($ids[$id]) || !is_string($type) || !isset($handlers[$type])) {
				throw new \InvalidArgumentException(__('Choose a supported output with a unique ID.', 'js-tools'));
			}
			$ids[$id] = true;
			$outputs[] = $handlers[$type]->validate($output);
		}
		return ['title' => $title, 'enabled' => $body['enabled'], 'fields' => $fields, 'outputs' => $outputs];
	}
}
