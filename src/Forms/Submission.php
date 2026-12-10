<?php

declare(strict_types=1);

namespace JSTools\Forms;

/** Canonical answer order follows immutable field order. Optional empty answers are omitted. */
final class Submission {
	/** @param array<string,string|bool> $answers */
	private function __construct(public readonly string $key, public readonly int $versionId, public readonly array $answers, public readonly string $hash) {}

	/** @param array<string,mixed> $body @return array{string,int} */
	public static function identity(array $body): array {
		Definition::keys($body, ['versionId', 'submissionId', 'answers', 'website']);
		$key = $body['submissionId'] ?? null;
		if (!is_string($key) || preg_match('/\A[0-9a-f]{8}-[0-9a-f]{4}-4[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}\z/i', $key) !== 1 || ($body['website'] ?? null) !== '' || !isset($body['answers']) || !is_array($body['answers'])) {
			throw new \InvalidArgumentException(__('The form submission is invalid.', 'js-tools'));
		}
		return [strtolower($key), Definition::positiveId($body['versionId'] ?? null)];
	}

	/** @param array<string,mixed> $body @param list<array<string,mixed>> $fields */
	public static function from(int $formId, array $body, array $fields): self {
		Definition::positiveId($formId);
		[$key, $versionId] = self::identity($body);
		$input = $body['answers'];
		if (array_diff(array_keys($input), array_column($fields, 'id')) !== []) {
			throw new \InvalidArgumentException(__('Unknown answer fields are not allowed.', 'js-tools'));
		}
		$answers = [];
		foreach ($fields as $field) {
			$id = $field['id'];
			$value = $input[$id] ?? null;
			if (!array_key_exists($id, $input)) {
				if ($field['required']) {
					throw new \InvalidArgumentException(__('Complete every required field.', 'js-tools'));
				}
				continue;
			}
			if ($field['type'] === 'checkbox') {
				if (!is_bool($value) || ($field['required'] && !$value)) {
					throw new \InvalidArgumentException(__('Check the required checkboxes.', 'js-tools'));
				}
				if ($value) { $answers[$id] = true; }
				continue;
			}
			$limit = match ($field['type']) { 'textarea' => 5000, 'email' => 254, default => 1000 };
			if (!is_string($value) || preg_match('//u', $value) !== 1 || preg_match_all('/./us', $value) > $limit || str_contains($value, "\0")) {
				throw new \InvalidArgumentException(__('Check answer types and lengths.', 'js-tools'));
			}
			$rawValue = $value;
			$value = trim(str_replace(["\r\n", "\r"], "\n", $value));
			if (preg_match('/[^\s\p{Z}]/u', $value) !== 1) {
				if ($field['required']) {
					throw new \InvalidArgumentException(__('Complete every required field.', 'js-tools'));
				}
				continue;
			}
			if ($field['type'] === 'text' || $field['type'] === 'textarea') {
				$value = trim($field['type'] === 'textarea' ? sanitize_textarea_field($value) : sanitize_text_field($value));
				if (preg_match('/[^\s\p{Z}]/u', $value) !== 1) {
					if ($field['required']) { throw new \InvalidArgumentException(__('Complete every required field.', 'js-tools')); }
					continue;
				}
			} elseif ($field['type'] === 'email') {
				if (strlen($value) > 254 || !is_email($value)) {
					throw new \InvalidArgumentException(__('Enter a valid email address.', 'js-tools'));
				}
			} elseif ($field['type'] === 'number') {
				$value = self::number($value);
			} elseif ($field['type'] === 'date') {
				if ($rawValue !== $value || preg_match('/\A([0-9]{4})-([0-9]{2})-([0-9]{2})\z/', $value, $parts) !== 1 || !checkdate((int) $parts[2], (int) $parts[3], (int) $parts[1])) {
					throw new \InvalidArgumentException(__('Enter a valid calendar date.', 'js-tools'));
				}
			} elseif ($field['type'] === 'select' && ($rawValue !== $value || !in_array($value, $field['options'], true))) {
				throw new \InvalidArgumentException(__('Choose a configured option.', 'js-tools'));
			}
			$answers[$id] = $value;
		}
		return new self($key, $versionId, $answers, hash('sha256', json_encode([$formId, $versionId, (object) $answers], JSON_THROW_ON_ERROR)));
	}

	/** Fixed decimal notation, at most 12 fractional places and absolute value at most 10^12. */
	private static function number(string $value): string {
		if (strlen($value) > 64 || preg_match('/\A([+-]?)([0-9]+)(?:\.([0-9]{1,12}))?\z/', $value, $parts) !== 1) {
			throw new \InvalidArgumentException(__('Enter a bounded decimal number.', 'js-tools'));
		}
		$integer = ltrim($parts[2], '0');
		$integer = $integer === '' ? '0' : $integer;
		$fraction = rtrim($parts[3] ?? '', '0');
		if (strlen($integer) > 13 || (strlen($integer) === 13 && (strcmp($integer, '1000000000000') > 0 || $fraction !== ''))) {
			throw new \InvalidArgumentException(__('The number is outside the supported range.', 'js-tools'));
		}
		$negative = $parts[1] === '-' && ($integer !== '0' || $fraction !== '');
		return ($negative ? '-' : '') . $integer . ($fraction === '' ? '' : '.' . $fraction);
	}
}
