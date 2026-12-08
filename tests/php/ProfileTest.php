<?php

declare(strict_types=1);

use JSTools\Team\Profile;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/WordPressDoubles.php';

/** Synthetic test-only profile fixtures. */
final class ProfileTest extends TestCase {
	public function testPictureChangesRequireReviewAndSurviveTextEdits(): void {
		$profile = new Profile(12, 'Member', '', 'approved', 3);
		$changed = $profile->withPicture(42, 3, 'portrait', 'accent');
		self::assertSame('pending', $changed->status);
		self::assertSame(4, $changed->revision);
		self::assertSame(42, $changed->edit('Member', '', 4)->pictureId);
		self::assertSame(42, $changed->approve(4)->pictureId);
		self::assertSame('accent', $changed->edit('Member', '', 4)->approve(5)->cardColor);
	}

	public function testChangesResetApprovalAndIncrementRevision(): void {
		$profile = new Profile(12, 'Test Member', 'Test biography', 'approved', 3);
		$changed = $profile->edit('Updated Member', 'Updated biography', 3);
		self::assertSame('pending', $changed->status);
		self::assertSame(4, $changed->revision);
	}

	public function testStaleApprovalIsRejected(): void {
		$this->expectException(DomainException::class);
		(new Profile(12, 'Test Member', '', 'pending', 4))->approve(3);
	}

	public function testPublicProjectionDoesNotExposeIdentityOrApprovalMetadata(): void {
		$profile = new Profile(12, 'Test Member', 'Test biography', 'approved', 1);
		self::assertSame(['displayName' => 'Test Member', 'bio' => 'Test biography', 'pictureStyle' => 'circle', 'cardColor' => ''], $profile->publicProjection(true));
		self::assertArrayNotHasKey('roleTitle', $profile->toArray());
		self::assertNull($profile->publicProjection(false));
		self::assertNull((new Profile(12, 'Test Member', '', 'pending', 1))->publicProjection(true));
	}

	public function testUnicodeCharacterBoundaries(): void {
		$profile = new Profile(12, 'Member', '', 'pending', 1);
		$name = str_repeat('界', 100);
		self::assertSame($name, $profile->edit($name, str_repeat('é', 500), 1)->displayName);
		foreach ([[str_repeat('a', 101), ''], ['Member', str_repeat('🙂', 501)], ["\xC3\x28", ''], ['Member', "\xFF"], ["\u{2003}\u{00A0}", '']] as [$name, $bio]) {
			try {
				$profile->edit($name, $bio, 1);
				self::fail('Invalid or overlong Unicode field was accepted.');
			} catch (InvalidArgumentException) {
				self::assertTrue(true);
			}
		}
	}

	public function testBlankNameIsRejected(): void {
		$this->expectException(InvalidArgumentException::class);
		(new Profile(12, 'Test Member', '', 'pending', 1))->edit(' ', '', 1);
	}
}
