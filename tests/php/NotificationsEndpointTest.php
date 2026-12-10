<?php

declare(strict_types=1);

use JSTools\Notifications\Endpoint;
use PHPUnit\Framework\TestCase;

final class NotificationsEndpointTest extends TestCase {
	public function testOnlyHttpsBrowserProvidersAreAccepted(): void {
		foreach (['http://fcm.googleapis.com/a', 'https://localhost/a', 'https://fcm.googleapis.com.evil.invalid/a', 'https://fcm.googleapis.com:444/a', 'https://user@fcm.googleapis.com/a', 'https://127.0.0.1/a', 'https://web.push.apple.com/a#secret'] as $endpoint) {
			try {
				Endpoint::host($endpoint);
				self::fail('Unsafe endpoint accepted.');
			} catch (InvalidArgumentException) {
				self::assertTrue(true);
			}
		}
		self::assertSame('fcm.googleapis.com', Endpoint::host('https://fcm.googleapis.com/fcm/send/synthetic'));
		self::assertSame('web.push.apple.com', Endpoint::host('https://web.push.apple.com/synthetic'));
	}

	public function testPushKeysRequireCanonicalBase64UrlAndAnActualP256Point(): void {
		$this->expectException(InvalidArgumentException::class);
		Endpoint::keys(['p256dh' => rtrim(strtr(base64_encode("\x04" . str_repeat("\0", 64)), '+/', '-_'), '='), 'auth' => rtrim(strtr(base64_encode(str_repeat('a', 16)), '+/', '-_'), '=')]);
	}

	public function testPrivateReservedAndMappedAddressesAreRejected(): void {
		foreach (['127.0.0.1', '10.1.2.3', '169.254.169.254', '192.168.1.1', '0.0.0.0', '::1', 'fc00::1', 'fe80::1', '::ffff:127.0.0.1', '2001:db8::1'] as $address) {
			self::assertFalse(Endpoint::publicAddress($address), $address);
		}
		self::assertTrue(Endpoint::publicAddress('8.8.8.8'));
		self::assertTrue(Endpoint::publicAddress('2606:4700:4700::1111'));
	}
}
