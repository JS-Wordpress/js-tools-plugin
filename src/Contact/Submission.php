<?php

declare(strict_types=1);

namespace JSTools\Contact;

/** Validated, canonical plain text; the hash never includes recipient configuration. */
final class Submission {
	private function __construct(
		public readonly string $key,
		public readonly string $name,
		public readonly string $email,
		public readonly string $message,
		public readonly string $hash,
	) {}

	/** @param array<string,mixed> $body */
	public static function from(array $body): self {
		foreach (['name' => 100, 'email' => 254, 'message' => 5000, 'submissionId' => 36, 'website' => 0] as $field => $limit) {
			$value = $body[$field] ?? null;
			if (!is_string($value) || preg_match('//u', $value) !== 1 || preg_match_all('/./us', $value) > $limit) {
				throw new \InvalidArgumentException(__('Check the contact form fields and their lengths.', 'js-tools'));
			}
		}
		if ($body['website'] !== '' || preg_match('/\A[0-9a-f]{8}-[0-9a-f]{4}-4[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}\z/i', $body['submissionId']) !== 1) {
			throw new \InvalidArgumentException(__('The contact submission is invalid.', 'js-tools'));
		}
		$name = trim(sanitize_text_field($body['name']));
		$message = trim(str_replace(["\r\n", "\r"], "\n", sanitize_textarea_field($body['message'])));
		$email = trim($body['email']);
		if (preg_match('/[^\s\p{Z}]/u', $name) !== 1 || preg_match('/[^\s\p{Z}]/u', $message) !== 1 || strlen($email) > 254 || !is_email($email)) {
			throw new \InvalidArgumentException(__('Enter a name, valid email address and message.', 'js-tools'));
		}
		$hash = hash('sha256', (string) wp_json_encode([$name, $email, $message]));
		return new self(strtolower($body['submissionId']), $name, $email, $message, $hash);
	}
}
