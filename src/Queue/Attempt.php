<?php

declare(strict_types=1);

namespace Eet2\Queue;


/**
 * Audit record of one attempt to send a sale.
 */
final class Attempt
{
	public const Confirmed = 'confirmed';
	public const Rejected = 'rejected';
	public const Failed = 'failed';


	/**
	 * @param  string  $uuid  UUID of the data message
	 * @param  string  $result  one of the class constants; Failed means that no usable reply was received
	 * @param  ?int  $code  error code of a rejection
	 * @param  ?string  $message  text of the rejection or description of the failure
	 * @param  ?string  $transactionId  value of the X-Global-Transaction-Id header, needed by the support
	 */
	public function __construct(
		public readonly int $saleId,
		public readonly string $uuid,
		public readonly \DateTimeImmutable $sentAt,
		public readonly bool $firstAttempt,
		public readonly string $result,
		public readonly ?int $code = null,
		public readonly ?string $message = null,
		public readonly ?string $transactionId = null,
		public readonly ?int $httpStatus = null,
		public readonly ?float $duration = null,
		public readonly ?string $requestXml = null,
		public readonly ?string $responseXml = null,
	) {
	}
}
