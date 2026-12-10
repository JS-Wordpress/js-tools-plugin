<?php

declare(strict_types=1);

use JSTools\Contact\Failure;
use JSTools\Gallery\Access;
use JSTools\Gallery\GalleryInfraDatabase;
use JSTools\Gallery\Schema;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/WordPressDoubles.php';
require_once __DIR__ . '/GalleryInfraTestSupport.php';

/** Authority, grant cookie and throttle at the SQL boundary; not a native cookie, InnoDB or browser test. */
final class GalleryAccessTest extends TestCase {
	private GalleryInfraDatabase $db;
	private Access $access;

	protected function setUp(): void {
		GalleryInfraState::reset();
		TestState::$options = [];
		TestState::$users = [
			12 => new WP_User(12, ['js_tools_leiter']),
			13 => new WP_User(13, ['js_tools_gruppenleiter']),
			14 => new WP_User(14, ['administrator']),
			15 => new WP_User(15, ['subscriber']),
		];
		TestState::$cookieUser = 12;
		TestState::$userMetaCache = null;
		TestState::$afterUserRead = null;
		$this->db = new GalleryInfraDatabase();
		$this->db->galleries = [
			5 => ['id' => 5, 'title' => 'Sommerlager', 'status' => 'published', 'password_hash' => \JSTools\Gallery\Password::hash('correct horse', ['cost' => 4]), 'password_revision' => 3],
			6 => ['id' => 6, 'title' => 'Entwurf', 'status' => 'draft', 'password_hash' => \JSTools\Gallery\Password::hash('correct horse', ['cost' => 4]), 'password_revision' => 1],
			7 => ['id' => 7, 'title' => 'Ohne Passwort', 'status' => 'published', 'password_hash' => '', 'password_revision' => 0],
		];
		$this->access = new Access($this->db, new Schema($this->db));
	}

	private function signIn(int $userId): void {
		TestState::$cookieUser = $userId;
		$_COOKIE[LOGGED_IN_COOKIE] = 'synthetic-logged-in';
	}

	private function failure(callable $operation): Failure {
		try {
			$operation();
		} catch (Failure $failure) {
			return $failure;
		}
		$this->fail('Expected a Failure.');
	}

	public function testMembershipComesFromTheValidatedCookieWithFreshRoles(): void {
		$this->assertFalse($this->access->member(), 'No cookie, no membership, even if a current user exists.');
		$this->signIn(12);
		$this->assertTrue($this->access->member());
		$this->assertFalse($this->access->manager());
		$this->assertContains([12, 'users'], GalleryInfraState::$evictions);
		$this->assertContains([12, 'user_meta'], GalleryInfraState::$evictions);
		$this->signIn(13);
		$this->assertTrue($this->access->manager());
		$this->signIn(14);
		$this->assertTrue($this->access->manager());
		$this->signIn(15);
		$this->assertFalse($this->access->member());
		$_COOKIE[LOGGED_IN_COOKIE] = 'forged';
		$this->assertFalse($this->access->member());
	}

	public function testDemotionIsSeenDespiteAStaleRoleCache(): void {
		$this->signIn(13);
		TestState::$users[13] = new WP_User(13, ['subscriber']);
		TestState::$userMetaCache = [13 => ['js_tools_gruppenleiter']];
		$this->assertFalse($this->access->manager());
		$this->assertFalse($this->access->member());
	}

	public function testGrantCookieMatchesTheContract(): void {
		$before = time();
		$this->access->grant(5, 3);
		[$name, $value, $options] = GalleryInfraState::$cookies[0];
		$this->assertSame('js_tools_gallery_5', $name);
		$this->assertMatchesRegularExpression('/^([0-9]+)\.([0-9a-f]{64})$/', $value);
		[$expires, $hmac] = explode('.', $value);
		$this->assertSame(hash_hmac('sha256', "gallery|5|3|{$expires}", 'synthetic-gallery-test-salt'), $hmac);
		$this->assertGreaterThanOrEqual($before + 7 * 86400, (int) $expires);
		$this->assertLessThanOrEqual(time() + 7 * 86400, (int) $expires);
		$this->assertSame(['expires' => (int) $expires, 'path' => '/', 'domain' => '', 'secure' => false, 'httponly' => true, 'samesite' => 'Lax'], $options);
		GalleryInfraState::$ssl = true;
		$this->access->grant(5, 3);
		$this->assertTrue(GalleryInfraState::$cookies[1][2]['secure']);
	}

	public function testGrantIsBoundToGalleryRevisionSignatureAndExpiry(): void {
		$this->access->grant(5, 3);
		$value = GalleryInfraState::$cookies[0][1];
		$_COOKIE = ['js_tools_gallery_5' => $value];
		$this->assertTrue($this->access->granted(5, 3));
		$this->assertFalse($this->access->granted(5, 4), 'A password change revokes the grant.');
		$_COOKIE['js_tools_gallery_8'] = $value;
		$this->assertFalse($this->access->granted(8, 3), 'A grant for one gallery never opens another.');
		[$expires, $hmac] = explode('.', $value);
		$_COOKIE['js_tools_gallery_5'] = ($expires + 86400) . '.' . $hmac;
		$this->assertFalse($this->access->granted(5, 3), 'An extended expiry breaks the signature.');
		$_COOKIE['js_tools_gallery_5'] = $expires . '.' . strtoupper($hmac);
		$this->assertFalse($this->access->granted(5, 3));
		$past = time() - 1;
		$_COOKIE['js_tools_gallery_5'] = $past . '.' . hash_hmac('sha256', "gallery|5|3|{$past}", 'synthetic-gallery-test-salt');
		$this->assertFalse($this->access->granted(5, 3), 'Expired grants are rejected.');
		$_COOKIE['js_tools_gallery_5'] = ['array'];
		$this->assertFalse($this->access->granted(5, 3));
	}

	public function testCanViewRules(): void {
		$published = ['id' => 5, 'status' => 'published', 'password_revision' => 3];
		$draft = ['id' => 6, 'status' => 'draft', 'password_revision' => 1];
		$this->assertFalse($this->access->canView($published));
		$this->assertFalse($this->access->canView($draft));
		$this->access->grant(5, 3);
		$this->assertTrue($this->access->canView($published));
		$this->assertFalse($this->access->canView(['id' => 5, 'status' => 'published', 'password_revision' => '4']));
		$this->assertFalse($this->access->canView(['id' => 5, 'status' => 'draft', 'password_revision' => 3]), 'A guest grant never opens a draft.');
		$_COOKIE = [];
		$this->signIn(12);
		$this->assertTrue($this->access->canView($published), 'Members need no password.');
		$this->assertFalse($this->access->canView($draft));
		$this->signIn(13);
		$this->assertTrue($this->access->canView($draft));
		$this->assertFalse($this->access->canView(['id' => 6, 'status' => 'archived', 'password_revision' => 1]));
	}

	public function testUnlockVerifiesThePasswordAndGrants(): void {
		$this->access->unlock(5, 'correct horse', '203.0.113.9');
		$this->assertSame('js_tools_gallery_5', GalleryInfraState::$cookies[0][0]);
		$this->assertTrue($this->access->granted(5, 3), 'The same request sees its grant.');
		$this->assertSame(403, $this->failure(fn() => $this->access->unlock(5, 'wrong', '203.0.113.9'))->status);
		$this->assertSame(403, $this->failure(fn() => $this->access->unlock(5, str_repeat('x', 201), '203.0.113.9'))->status);
		foreach ([6, 7, 99, 0] as $id) {
			$this->assertSame(404, $this->failure(fn() => $this->access->unlock($id, 'correct horse', '203.0.113.9'))->status, (string) $id);
		}
		$this->assertCount(1, GalleryInfraState::$cookies);
	}

	public function testUnlockFailsClosedOnStorageAndInvalidAddresses(): void {
		$this->assertSame(503, $this->failure(fn() => $this->access->unlock(5, 'correct horse', 'not-an-ip'))->status);
		$this->db->failOn = 'FOR UPDATE';
		$this->assertSame(503, $this->failure(fn() => $this->access->unlock(5, 'correct horse', '203.0.113.9'))->status);
		$this->db->failOn = 'password_hash';
		$this->assertSame(503, $this->failure(fn() => $this->access->unlock(5, 'correct horse', '203.0.113.9'))->status);
		GalleryInfraState::$setcookieResult = false;
		$this->db->failOn = null;
		$this->assertSame(503, $this->failure(fn() => $this->access->unlock(5, 'correct horse', '203.0.113.9'))->status);
		$this->assertFalse($this->access->granted(5, 3));
	}

	public function testGalleryAndAddressThrottleAndNoRawAddressIsStored(): void {
		for ($attempt = 0; $attempt < 10; ++$attempt) {
			$this->failure(fn() => $this->access->unlock(5, 'wrong', '203.0.113.9'));
		}
		$throttled = $this->failure(fn() => $this->access->unlock(5, 'correct horse', '203.0.113.9'));
		$this->assertSame(429, $throttled->status);
		$this->assertGreaterThan(0, $throttled->retryAfter);
		$this->assertLessThanOrEqual(600, $throttled->retryAfter);
		$this->assertSame(403, $this->failure(fn() => $this->access->unlock(5, 'wrong', '203.0.113.10'))->status, 'Another address is independent.');
		$this->assertCount(5, $this->db->limits, 'Address, gallery+address per client plus one gallery-wide bucket.');
		foreach (array_keys($this->db->limits) as $bucket) {
			$this->assertMatchesRegularExpression('/^[0-9a-f]{64}$/', $bucket);
		}
		$this->assertStringNotContainsString('203.0.113', implode("\n", $this->db->sql));
		$this->assertStringNotContainsString(inet_pton('203.0.113.9'), implode("\n", $this->db->sql));
		foreach ($this->db->limits as $bucket => $row) {
			$this->db->limits[$bucket]['window_start'] = time() - 601;
		}
		$this->access->unlock(5, 'correct horse', '203.0.113.9');
	}

	public function testRejectedAttemptDoesNotConsumeTheAddressBudget(): void {
		for ($attempt = 0; $attempt < 10; ++$attempt) {
			$this->failure(fn() => $this->access->unlock(5, 'wrong', '198.51.100.4'));
		}
		$before = $this->db->limits;
		$this->assertSame(429, $this->failure(fn() => $this->access->unlock(5, 'wrong', '198.51.100.4'))->status);
		$this->assertSame($before, $this->db->limits, 'The throttled transaction is rolled back.');
		$this->assertContains('ROLLBACK', $this->db->sql);
	}

	public function testAddressBudgetSpansGalleries(): void {
		$ids = [];
		for ($id = 100; $id < 130; ++$id) {
			$ids[] = $id;
			$this->assertSame(404, $this->failure(fn() => $this->access->unlock($id, 'x', '2001:db8::1'))->status);
		}
		$this->assertSame(429, $this->failure(fn() => $this->access->unlock(5, 'correct horse', '2001:db8::ffff'))->status, 'One IPv6 /64 is one client.');
		$this->assertSame(403, $this->failure(fn() => $this->access->unlock(5, 'wrong', '2001:db8:0:1::1'))->status);
		$this->assertSame(403, $this->failure(fn() => $this->access->unlock(5, 'wrong', '::ffff:192.0.2.1'))->status, 'IPv4-mapped clients are not pooled.');
		$this->assertSame(403, $this->failure(fn() => $this->access->unlock(5, 'wrong', '::ffff:192.0.2.2'))->status);
	}

	/** Parents on one camp Wi-Fi share an address; only wrong passwords count. */
	public function testSuccessfulUnlocksDoNotConsumeTheBudget(): void {
		for ($attempt = 0; $attempt < 40; ++$attempt) {
			$this->access->unlock(5, 'correct horse', '203.0.113.20');
		}
		$this->assertSame(403, $this->failure(fn() => $this->access->unlock(5, 'wrong', '203.0.113.20'))->status);
	}

	/** Rotating addresses (IPv6 /64s, botnets) must not allow unlimited guesses against one gallery. */
	public function testGalleryWideBudgetStopsRotatingAddresses(): void {
		for ($client = 1; $client <= 100; ++$client) {
			$this->assertSame(403, $this->failure(fn() => $this->access->unlock(5, 'wrong', '2001:db8:' . dechex($client) . '::1'))->status);
		}
		$this->assertSame(429, $this->failure(fn() => $this->access->unlock(5, 'wrong', '198.51.100.77'))->status);
		$this->assertSame(404, $this->failure(fn() => $this->access->unlock(99, 'wrong', '198.51.100.77'))->status, 'Other galleries are not throttled.');
	}
}
