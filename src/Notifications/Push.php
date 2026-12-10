<?php

declare(strict_types=1);

namespace JSTools\Notifications;

use GuzzleHttp\Client;
use GuzzleHttp\Handler\CurlHandler;
use GuzzleHttp\HandlerStack;
use Minishlink\WebPush\MessageSentReport;
use Minishlink\WebPush\Subscription;
use Minishlink\WebPush\WebPush;
use Psr\Log\NullLogger;

final class Push {
	/** Explicit cURL transport: validated/pinned DNS, no proxy, no redirect, TLS verification. @param array{host:string,address:string} $destination */
	public static function client(array $destination): Client {
		$address = str_contains($destination['address'], ':') ? '[' . $destination['address'] . ']' : $destination['address'];
		return new Client([
			'handler' => HandlerStack::create(new CurlHandler()),
			'allow_redirects' => false, 'http_errors' => false, 'timeout' => 10, 'connect_timeout' => 3,
			'verify' => true, 'proxy' => '',
			'curl' => [CURLOPT_RESOLVE => [$destination['host'] . ':443:' . $address], CURLOPT_PROTOCOLS => CURLPROTO_HTTPS, CURLOPT_REDIR_PROTOCOLS => CURLPROTO_HTTPS, CURLOPT_PROXY => ''],
		]);
	}

	/** Only explicit 2xx means provider acceptance; transport errors may have sent. */
	public static function outcome(MessageSentReport $report): string {
		$status = $report->getResponse()?->getStatusCode();
		if ($status === null) {
			return 'uncertain';
		}
		if ($report->isSubscriptionExpired()) {
			return 'expired';
		}
		if ($status >= 200 && $status < 300) {
			return 'accepted';
		}
		return $status === 429 || $status >= 500 ? 'retry' : 'failed';
	}

	/** @param array<string,mixed> $device @param array{publicKey:string,privateKey:string} $keys */
	public static function send(array $device, #[\SensitiveParameter] array $keys, string $payload, Client $client): string {
		$push = new WebPush(['VAPID' => ['subject' => home_url('/'), 'publicKey' => $keys['publicKey'], 'privateKey' => $keys['privateKey']]], ['TTL' => 300, 'urgency' => 'normal', 'batchSize' => 1], $client, logger: new NullLogger());
		$subscription = new Subscription($device['endpoint'], $device['p256dh'], $device['auth'], 'aes128gcm');
		return self::outcome($push->sendOneNotification($subscription, $payload));
	}
}
