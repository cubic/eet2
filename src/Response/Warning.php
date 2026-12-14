<?php

declare(strict_types=1);

namespace Eet2\Response;


/**
 * Result of a failed non-critical check.
 */
final class Warning
{
	public function __construct(
		public readonly int $code,
		public readonly string $message,
	) {
	}


	public function getWarningCode(): ?WarningCode
	{
		return WarningCode::tryFrom($this->code);
	}
}
