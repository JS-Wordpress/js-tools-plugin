<?php

declare(strict_types=1);

use JSTools\Forms\Definition;
use JSTools\Forms\Submission;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/WordPressDoubles.php';
require_once __DIR__ . '/ContactTestSupport.php';
require_once __DIR__ . '/FormsTestSupport.php';

final class FormsDomainTest extends TestCase {
	private function fields(): array {
		$fields = [];
		foreach (['text', 'textarea', 'email', 'number', 'date', 'checkbox', 'select'] as $type) {
			$fields[] = ['id' => $type, 'type' => $type, 'label' => ucfirst($type), 'required' => true] + ($type === 'select' ? ['options' => ['One', 'Two']] : []);
		}
		return $fields;
	}

	public function testAllSevenTypesHaveCanonicalAnswersAndStableVersionScopedHash(): void {
		$body = ['versionId' => 2, 'submissionId' => '12345678-1234-4123-8123-123456789abc', 'website' => '', 'answers' => ['select' => 'One', 'checkbox' => true, 'date' => '2024-02-29', 'number' => '+0012.5000', 'email' => 'test@example.invalid', 'textarea' => " Hello\r\nworld ", 'text' => ' Name ']];
		$first = Submission::from(1, $body, $this->fields());
		self::assertSame('12.5', $first->answers['number']);
		self::assertSame("Hello\nworld", $first->answers['textarea']);
		$body['answers'] = $first->answers;
		self::assertSame($first->hash, Submission::from(1, $body, $this->fields())->hash);
		self::assertNotSame($first->hash, Submission::from(3, $body, $this->fields())->hash);
		$body['versionId'] = 3;
		self::assertNotSame($first->hash, Submission::from(1, $body, $this->fields())->hash);
	}

	public function testInvalidAnswersAreRejectedBeforeStorage(): void {
		$valid = ['text' => 'Name', 'textarea' => 'Message', 'email' => 'test@example.invalid', 'number' => '12', 'date' => '2024-02-29', 'checkbox' => true, 'select' => 'One'];
		foreach (['text' => ['', str_repeat('ä', 1001), "\xff"], 'textarea' => [str_repeat('x', 5001)], 'email' => ['bad', str_repeat('a', 255)], 'number' => ['INF', 'NaN', '1000000000001', 12], 'date' => ['2023-02-29', '2024-2-29', ' 2024-02-29 '], 'checkbox' => [false, 'true'], 'select' => ['Three', ' One '], 'unknown' => ['value']] as $field => $values) {
			foreach ($values as $value) {
				$body = ['versionId' => 2, 'submissionId' => '12345678-1234-4123-8123-123456789abc', 'website' => '', 'answers' => array_replace($valid, [$field => $value])];
				try {
					Submission::from(1, $body, $this->fields());
					self::fail('Accepted invalid ' . $field);
				} catch (InvalidArgumentException) { self::assertTrue(true); }
			}
		}
	}

	public function testOptionalEmptyValuesAreConsistentlyOmitted(): void {
		$fields = array_map(static fn(array $field): array => array_replace($field, ['required' => false]), $this->fields());
		$body = ['versionId' => 2, 'submissionId' => '12345678-1234-4123-8123-123456789abc', 'website' => '', 'answers' => ['text' => ' ', 'number' => '', 'checkbox' => false]];
		self::assertSame([], Submission::from(1, $body, $fields)->answers);
	}

	public function testDefinitionsRejectDuplicateAndUnknownOrUnsafeSchemas(): void {
		$body = ['title' => 'Synthetic form', 'enabled' => true, 'fields' => $this->fields(), 'outputs' => []];
		self::assertSame($body, Definition::from($body, []));
		foreach ([array_replace($body, ['fields' => [$body['fields'][0], $body['fields'][0]]]), array_replace($body, ['title' => '<script>bad</script>']), array_replace($body, ['outputs' => [['id' => 'event', 'type' => 'event']]]), array_replace($body, ['fields' => [array_replace($body['fields'][0], ['options' => ['bad']])]]), array_replace($body, ['fields' => [array_replace($body['fields'][0], ['regex' => '.*'])]])] as $invalid) {
			try { Definition::from($invalid, []); self::fail('Accepted unsafe definition.'); }
			catch (InvalidArgumentException) { self::assertTrue(true); }
		}
	}
}
