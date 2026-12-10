<?php

declare(strict_types=1);

namespace JSTools\Gallery;

/** Gallery passwords allow 200 characters, but bcrypt reads only 72 bytes: pre-hash to a fixed-length digest. */
final class Password {
	/** @param array{cost?:int} $options only tests lower the cost */
	public static function hash(string $password, array $options = []): string {
		return password_hash(self::digest($password), PASSWORD_DEFAULT, $options);
	}

	public static function verify(string $password, string $hash): bool {
		return password_verify(self::digest($password), $hash);
	}

	private static function digest(string $password): string {
		return base64_encode(hash_hmac('sha256', $password, 'js-tools-gallery-password', true));
	}
}
