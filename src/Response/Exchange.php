<?php

declare(strict_types=1);

namespace Eet2\Response;


/**
 * Technical details of one HTTP exchange with the tax administration, kept for auditing and support.
 */
final class Exchange
{
	/**
	 * @param  ?string  $transactionId  value of the X-Global-Transaction-Id response header
	 * @param  float  $duration  seconds between sending the request and receiving the response
	 */
	public function __construct(
		public readonly string $requestXml,
		public readonly string $responseXml,
		public readonly ?string $transactionId,
		public readonly float $duration,
		public readonly int $httpStatus,
	) {
	}
}
