<?php

declare(strict_types=1);

use JSTools\Contact\Submission;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/WordPressDoubles.php';
require_once __DIR__ . '/ContactTestSupport.php';

final class ContactSubmissionTest extends TestCase {
	private function payload(): array {
		return ['name' => ' Sender ', 'email' => 'sender@example.invalid', 'message' => " Hello\r\nworld ", 'submissionId' => '12345678-1234-4123-8123-123456789abc', 'website' => ''];
	}

	public function testCanonicalPayloadHasStableHashAndPlainText(): void {
		$first = Submission::from($this->payload());
		$input = $this->payload();
		$input['name'] = 'Sender';
		$input['message'] = "Hello\nworld";
		self::assertSame('Sender', $first->name);
		self::assertSame("Hello\nworld", $first->message);
		self::assertSame($first->hash, Submission::from($input)->hash);
		$input['message'] = 'Different';
		self::assertNotSame($first->hash, Submission::from($input)->hash);
	}

	public function testUnicodeLimitCountsCodepointsNotBytes(): void {
		$input = $this->payload();
		$input['name'] = str_repeat('ä', 100);
		self::assertSame($input['name'], Submission::from($input)->name);
		$input['name'] .= 'ä';
		$this->expectException(InvalidArgumentException::class);
		Submission::from($input);
	}

	public function testInvalidInputsAreRejectedBeforeStorage(): void {
		foreach (['name' => [' ', [], "\xff"], 'email' => ['invalid', str_repeat('x', 255)], 'message' => [' ', str_repeat('x', 5001)], 'website' => ['bot'], 'submissionId' => ['12345678-1234-1123-8123-123456789abc']] as $field => $values) {
			foreach ($values as $value) {
				$input = $this->payload();
				$input[$field] = $value;
				try {
					Submission::from($input);
					self::fail('Accepted invalid ' . $field);
				} catch (InvalidArgumentException) {
					self::assertTrue(true);
				}
			}
		}
	}
}
