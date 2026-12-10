<?php

declare(strict_types=1);

namespace JSTools\Forms;

/** An output validates its own configuration and stages only same-connection durable work. */
interface Output {
	public function type(): string;

	/** @param array<string,mixed> $config @return array<string,mixed> */
	public function validate(array $config): array;

	/** @param array<string,mixed> $config @param array<string,mixed> $definition @param array<string,string|bool> $answers */
	public function stage(array $config, array $definition, array $answers, int $submissionId, int $connectionId): void;
}
