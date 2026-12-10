<?php

declare(strict_types=1);

namespace JSTools\Contact;

/** Expected HTTP failures without exposing SQL or private payloads. */
final class Failure extends \RuntimeException {
	public function __construct(public readonly int $status, string $message, public readonly int $retryAfter = 0) {
		parent::__construct($message);
	}

	public static function storage(): self {
		return new self(503, __('Contact storage is unavailable. Please try again later.', 'js-tools'));
	}

	public static function conflict(): self {
		return new self(409, __('This contact record changed. Reload before saving.', 'js-tools'));
	}

	public static function notFound(): self {
		return new self(404, __('Contact message not found.', 'js-tools'));
	}
}
