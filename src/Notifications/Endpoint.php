<?php

declare(strict_types=1);

namespace JSTools\Notifications;

/** Browser-provider URLs are not general purpose HTTP destinations. */
final class Endpoint {
	public static function host(string $endpoint): string {
		$parts = parse_url($endpoint);
		if (strlen($endpoint) > 2048 || preg_match('/[\x00-\x20\x7f\\\\]/', $endpoint) || filter_var($endpoint, FILTER_VALIDATE_URL) === false || !is_array($parts)
			|| ($parts['scheme'] ?? '') !== 'https' || isset($parts['user']) || isset($parts['pass']) || isset($parts['port']) || isset($parts['fragment']) || empty($parts['path'])) {
			throw new \InvalidArgumentException(__('Invalid browser push endpoint.', 'js-tools'));
		}
		$host = $parts['host'] ?? '';
		if (!in_array($host, ['fcm.googleapis.com', 'updates.push.services.mozilla.com', 'web.push.apple.com'], true)
			&& preg_match('/\A[a-z0-9-]+\.notify\.windows\.com\z/', $host) !== 1) {
			throw new \InvalidArgumentException(__('Unsupported browser push provider.', 'js-tools'));
		}
		return $host;
	}

	public static function publicAddress(string $address): bool {
		if (filter_var($address, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE) === false) {
			return false;
		}
		$bytes = inet_pton($address);
		// IPv6 global unicast only; excludes mapped IPv4 and special-purpose ranges.
		if (is_string($bytes) && strlen($bytes) === 16) {
			return (ord($bytes[0]) & 0xe0) === 0x20 && !str_starts_with($bytes, "\x20\x01\x0d\xb8");
		}
		return !preg_match('/\A(?:0\.|100\.(?:6[4-9]|[7-9][0-9]|1[01][0-9]|12[0-7])\.|192\.0\.0\.|192\.0\.2\.|198\.(?:1[89]\.|51\.100\.)|203\.0\.113\.|(?:22[4-9]|23[0-9]|24[0-9]|25[0-5])\.)/', $address);
	}

	/** Re-resolve at dispatch; pin the validated address in cURL to defeat DNS rebinding. @return array{host:string,address:string} */
	public static function destination(string $endpoint): array {
		$host = self::host($endpoint);
		$records = dns_get_record($host, DNS_A | DNS_AAAA);
		$addresses = [];
		foreach (is_array($records) ? $records : [] as $record) {
			$address = $record['ip'] ?? $record['ipv6'] ?? null;
			if (is_string($address)) {
				if (!self::publicAddress($address)) {
					throw new \InvalidArgumentException(__('Unsafe browser push provider address.', 'js-tools'));
				}
				$addresses[] = $address;
			}
		}
		if ($addresses === []) {
			throw new \RuntimeException('Browser push provider DNS is unavailable.');
		}
		return ['host' => $host, 'address' => $addresses[0]];
	}

	private static function decode(string $value, int $length): string {
		if (preg_match('/\A[A-Za-z0-9_-]+\z/', $value) !== 1) {
			throw new \InvalidArgumentException(__('Invalid browser push keys.', 'js-tools'));
		}
		$decoded = base64_decode(strtr($value, '-_', '+/'), true);
		if (!is_string($decoded) || strlen($decoded) !== $length || rtrim(strtr(base64_encode($decoded), '+/', '-_'), '=') !== $value) {
			throw new \InvalidArgumentException(__('Invalid browser push keys.', 'js-tools'));
		}
		return $decoded;
	}

	/** @param array<string,mixed> $keys @return array{p256dh:string,auth:string} */
	public static function keys(array $keys): array {
		if (!isset($keys['p256dh'], $keys['auth']) || !is_string($keys['p256dh']) || !is_string($keys['auth']) || strlen($keys['p256dh']) !== 87 || strlen($keys['auth']) !== 22) {
			throw new \InvalidArgumentException(__('Invalid browser push keys.', 'js-tools'));
		}
		$point = self::decode($keys['p256dh'], 65);
		self::decode($keys['auth'], 16);
		$der = hex2bin('3059301306072a8648ce3d020106082a8648ce3d030107034200') . $point;
		$key = openssl_pkey_get_public("-----BEGIN PUBLIC KEY-----\n" . chunk_split(base64_encode($der), 64, "\n") . "-----END PUBLIC KEY-----\n");
		if ($point[0] !== "\x04" || $key === false) {
			throw new \InvalidArgumentException(__('Invalid browser push public key.', 'js-tools'));
		}
		return ['p256dh' => $keys['p256dh'], 'auth' => $keys['auth']];
	}
}
