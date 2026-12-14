<?php

declare(strict_types=1);

namespace Eet2\Response;


/**
 * The sale was not accepted (critical error), or the message was processed in verification mode (code 0).
 */
final class Rejection extends Response
{
	/**
	 * @param  int  $code  error code; 0 means success in verification mode, negative codes are temporary failures
	 * @param  Warning[]  $warnings
	 */
	public function __construct(
		public readonly int $code,
		public readonly string $message,
		public readonly ?\DateTimeImmutable $rejectedAt,
		?string $uuid,
		bool $test,
		array $warnings,
		?Exchange $exchange,
	) {
		parent::__construct($uuid, $test, $warnings, $exchange);
	}


	public function isConfirmed(): bool
	{
		return false;
	}


	public function getErrorCode(): ?ErrorCode
	{
		return ErrorCode::tryFrom($this->code);
	}


	/**
	 * Returns true when the message in verification mode passed all critical checks.
	 */
	public function isVerificationSuccess(): bool
	{
		return $this->code === ErrorCode::VerificationSuccess->value;
	}


	/**
	 * Returns true when sending the same sale again may succeed; unknown negative codes are treated as temporary.
	 */
	public function isRetryable(): bool
	{
		$errorCode = $this->getErrorCode();
		return $errorCode === null ? $this->code < 0 : $errorCode->isRetryable();
	}
}
