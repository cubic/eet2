<?php

declare(strict_types=1);

namespace Eet2\Response;

use function str_ends_with, strtolower;


/**
 * The sale was accepted; carries the confirmation code (POK).
 */
final class Confirmation extends Response
{
	/**
	 * @param  string  $pok  confirmation code, 39 characters
	 * @param  Warning[]  $warnings
	 */
	public function __construct(
		public readonly string $pok,
		public readonly \DateTimeImmutable $receivedAt,
		?string $uuid,
		bool $test,
		array $warnings,
		?Exchange $exchange,
	) {
		parent::__construct($uuid, $test, $warnings, $exchange);
	}


	public function isConfirmed(): bool
	{
		return true;
	}


	/**
	 * Returns true when the POK comes from a non-production environment and therefore is not a valid confirmation code.
	 */
	public function isFictitiousPok(): bool
	{
		return str_ends_with(strtolower($this->pok), '-ff');
	}
}
