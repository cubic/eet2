<?php

declare(strict_types=1);

namespace Eet2\Response;


/**
 * Reply of the tax administration to a data message: either a confirmation or a rejection.
 */
abstract class Response
{
	/**
	 * @param  ?string  $uuid  UUID of the data message being answered (missing when the message could not be parsed)
	 * @param  bool  $test  the message was processed by a non-production environment or in verification mode
	 * @param  Warning[]  $warnings
	 */
	public function __construct(
		public readonly ?string $uuid,
		public readonly bool $test,
		public readonly array $warnings,
		public readonly ?Exchange $exchange,
	) {
	}


	abstract public function isConfirmed(): bool;


	public function hasWarnings(): bool
	{
		return $this->warnings !== [];
	}
}
