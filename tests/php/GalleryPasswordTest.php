<?php

declare(strict_types=1);

use JSTools\Gallery\Password;
use PHPUnit\Framework\TestCase;

final class GalleryPasswordTest extends TestCase {
	public function testCharactersBeyondBcryptLimitStillMatter(): void {
		$shared = str_repeat('ä', 40);
		$hash = Password::hash($shared . 'first-ending');
		self::assertTrue(Password::verify($shared . 'first-ending', $hash));
		self::assertFalse(Password::verify($shared . 'other-ending', $hash), 'Bytes after 72 must not be ignored.');
		self::assertFalse(Password::verify('', $hash));
		self::assertNotSame($hash, Password::hash($shared . 'first-ending'), 'Each hash is salted.');
	}
}
