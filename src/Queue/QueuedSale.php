<?php

declare(strict_types=1);

namespace Eet2\Queue;

use Eet2\DateTimeFormat;
use Eet2\Sale;


/**
 * Sale kept in the storage together with the progress of its registration.
 */
final class QueuedSale
{
	/** hours within which a sale that could not be registered in time has to be sent */
	public const DeadlineHours = 48;


	/**
	 * @param  string  $profile  name of the taxpayer profile (certificate) used for sending
	 * @param  ?string  $reference  identifier chosen by the application, e.g. an order or receipt ID
	 * @param  ?\DateTimeImmutable  $nextAttemptAt  when the dispatcher may send the sale again
	 * @param  ?int  $lastErrorCode  error code of the last rejection
	 * @param  ?string  $lastError  description of the last failure; cleared by a confirmation
	 * @param  list<array{code: int, message: string}>  $warnings  warnings returned along with the confirmation
	 * @param  int  $attempts  number of started attempts; it also guards the record against concurrent writers
	 * @param  int  $uncertainAttempts  attempts answered by a reply that may or may not be permanent
	 */
	public function __construct(
		public readonly int $id,
		public readonly string $profile,
		public Sale $sale,
		public readonly ?string $reference,
		public readonly \DateTimeImmutable $createdAt,
		public SaleState $state = SaleState::Pending,
		public int $attempts = 0,
		public ?\DateTimeImmutable $firstSentAt = null,
		public ?\DateTimeImmutable $lastAttemptAt = null,
		public ?\DateTimeImmutable $nextAttemptAt = null,
		public ?\DateTimeImmutable $confirmedAt = null,
		public ?string $pok = null,
		public bool $test = false,
		public ?int $lastErrorCode = null,
		public ?string $lastError = null,
		public ?string $transactionId = null,
		public array $warnings = [],
		public int $uncertainAttempts = 0,
	) {
	}


	public function isConfirmed(): bool
	{
		return $this->state === SaleState::Confirmed;
	}


	public function isPending(): bool
	{
		return $this->state === SaleState::Pending;
	}


	public function isRejected(): bool
	{
		return $this->state === SaleState::Rejected;
	}


	/**
	 * Returns the moment by which the sale has to be sent when it could not be registered immediately.
	 */
	public function getDeadline(): \DateTimeImmutable
	{
		return DateTimeFormat::addSeconds($this->sale->dateTime, self::DeadlineHours * 3600);
	}


	/**
	 * Returns true when the sale is still not registered although the deadline has passed.
	 */
	public function isOverdue(?\DateTimeInterface $now = null): bool
	{
		return !$this->isConfirmed() && ($now ?? new \DateTimeImmutable) > $this->getDeadline();
	}
}
