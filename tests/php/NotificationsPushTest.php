<?php

declare(strict_types=1);

use GuzzleHttp\Client;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Middleware;
use GuzzleHttp\Psr7\Request;
use GuzzleHttp\Psr7\Response;
use JSTools\Notifications\Endpoint;
use JSTools\Notifications\Push;
use Minishlink\WebPush\MessageSentReport;
use Minishlink\WebPush\VAPID;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/WordPressDoubles.php';
require_once __DIR__ . '/ContactTestSupport.php';
require_once __DIR__ . '/NotificationsTestSupport.php';

/** Real installed WebPush encryption/signature and PSR-18 Guzzle boundary; no live provider calls. */
final class NotificationsPushTest extends TestCase {
	public function testRealLibraryEncryptsAndSignsTheGenericNotification(): void {
		$history = [];
		$stack = HandlerStack::create(new MockHandler([new Response(201)]));
		$stack->push(Middleware::history($history));
		$client = new Client(['handler' => $stack, 'allow_redirects' => false]);
		$browser = VAPID::createVapidKeys();
		$keys = VAPID::createVapidKeys();
		$device = ['endpoint' => 'https://fcm.googleapis.com/fcm/send/synthetic', 'p256dh' => $browser['publicKey'], 'auth' => rtrim(strtr(base64_encode(str_repeat('a', 16)), '+/', '-_'), '=')];
		self::assertSame(['p256dh' => $device['p256dh'], 'auth' => $device['auth']], Endpoint::keys($device));
		$payload = '{"title":"JS Tools","body":"There is a new message in your inbox.","url":"https://synthetic.invalid/intern/inbox"}';
		self::assertSame('accepted', Push::send($device, $keys, $payload, $client));
		self::assertCount(1, $history);
		$request = $history[0]['request'];
		self::assertSame('POST', $request->getMethod());
		self::assertSame($device['endpoint'], (string) $request->getUri());
		self::assertSame('aes128gcm', $request->getHeaderLine('Content-Encoding'));
		self::assertStringStartsWith('vapid t=', $request->getHeaderLine('Authorization'));
		self::assertSame('300', $request->getHeaderLine('TTL'));
		self::assertStringNotContainsString('new message', (string) $request->getBody());
		self::assertGreaterThan(strlen($payload), strlen((string) $request->getBody()));
	}

	public function testResponseClassificationDoesNotMistakeRedirectOrNoResponseForAcceptance(): void {
		$request = new Request('POST', 'https://fcm.googleapis.com/synthetic');
		foreach ([201 => 'accepted', 302 => 'failed', 400 => 'failed', 401 => 'failed', 404 => 'expired', 410 => 'expired', 429 => 'retry', 500 => 'retry', 503 => 'retry'] as $status => $expected) {
			self::assertSame($expected, Push::outcome(new MessageSentReport($request, new Response($status))));
		}
		self::assertSame('uncertain', Push::outcome(new MessageSentReport($request, null, false, 'Synthetic timeout after writing')));
	}

	public function testTransportPinsApprovedAddressAndDisablesRedirectProxyAndInsecureTls(): void {
		$client = Push::client(['host' => 'fcm.googleapis.com', 'address' => '8.8.8.8']);
		self::assertFalse($client->getConfig('allow_redirects'));
		self::assertTrue($client->getConfig('verify'));
		self::assertSame('', $client->getConfig('proxy'));
		self::assertSame(10, $client->getConfig('timeout'));
		self::assertSame(3, $client->getConfig('connect_timeout'));
		self::assertSame(['fcm.googleapis.com:443:8.8.8.8'], $client->getConfig('curl')[CURLOPT_RESOLVE]);
		self::assertSame('', $client->getConfig('curl')[CURLOPT_PROXY]);
		self::assertSame(CURLPROTO_HTTPS, $client->getConfig('curl')[CURLOPT_PROTOCOLS]);
	}
}
