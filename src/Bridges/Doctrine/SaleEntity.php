<?php

declare(strict_types=1);

namespace Eet2\Bridges\Doctrine;

use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;
use Eet2\Amount;
use Eet2\DateTimeFormat;
use Eet2\Queue\QueuedSale;
use Eet2\Queue\SaleState;
use Eet2\Sale;
use function array_values, mb_substr;


/**
 * Mapping of a sale kept in the queue. Create an entity in your application that extends this class:
 *
 *     #[ORM\Entity]
 *     #[ORM\Table(name: 'eet_sale')]
 *     class EetSale extends Eet2\Bridges\Doctrine\SaleEntity {}
 *
 * Dates are stored in UTC (see UtcDateTimeType).
 */
UtcDateTimeType::register(); // the mapping below refers to the type

#[ORM\MappedSuperclass]
#[ORM\Index(columns: ['state', 'next_attempt_at'])]
#[ORM\Index(columns: ['reference'])]
abstract class SaleEntity
{
	private const MaxErrorLength = 500;

	#[ORM\Id]
	#[ORM\GeneratedValue]
	#[ORM\Column(type: Types::INTEGER)]
	protected ?int $id = null;

	#[ORM\Column(type: Types::STRING, length: 50)]
	protected string $profile;

	#[ORM\Column(type: Types::STRING, length: 100, nullable: true)]
	protected ?string $reference = null;

	#[ORM\Column(type: Types::STRING, length: 10)]
	protected string $state = 'pending'; // SaleState::Pending; enum values in initializers need PHP 8.2

	#[ORM\Column(type: Types::STRING, length: 12, nullable: true)]
	protected ?string $eic = null;

	#[ORM\Column(name: 'delegating_eic', type: Types::STRING, length: 12, nullable: true)]
	protected ?string $delegatingEic = null;

	#[ORM\Column(name: 'multiple_taxpayers', type: Types::BOOLEAN)]
	protected bool $multipleTaxpayers = false;

	#[ORM\Column(name: 'unit_id', type: Types::INTEGER)]
	protected int $unitId;

	#[ORM\Column(name: 'register_id', type: Types::STRING, length: 20)]
	protected string $registerId;

	#[ORM\Column(name: 'sequence_number', type: Types::STRING, length: 25)]
	protected string $sequenceNumber;

	/** dat_trzby exactly as sent, with the UTC offset */
	#[ORM\Column(name: 'sale_time', type: Types::STRING, length: 25)]
	protected string $saleTime;

	#[ORM\Column(name: 'deadline_at', type: UtcDateTimeType::Name)]
	protected \DateTimeImmutable $deadlineAt;

	/** in hundredths of CZK */
	#[ORM\Column(name: 'total_amount', type: Types::BIGINT)]
	protected int $totalAmount;

	#[ORM\Column(name: 'prepaid_amount', type: Types::BIGINT, nullable: true)]
	protected ?int $prepaidAmount = null;

	#[ORM\Column(name: 'redeemed_amount', type: Types::BIGINT, nullable: true)]
	protected ?int $redeemedAmount = null;

	#[ORM\Column(type: Types::INTEGER)]
	protected int $attempts = 0;

	#[ORM\Column(name: 'uncertain_attempts', type: Types::INTEGER, options: ['default' => 0])]
	protected int $uncertainAttempts = 0;

	#[ORM\Column(name: 'created_at', type: UtcDateTimeType::Name)]
	protected \DateTimeImmutable $createdAt;

	#[ORM\Column(name: 'first_sent_at', type: UtcDateTimeType::Name, nullable: true)]
	protected ?\DateTimeImmutable $firstSentAt = null;

	#[ORM\Column(name: 'last_attempt_at', type: UtcDateTimeType::Name, nullable: true)]
	protected ?\DateTimeImmutable $lastAttemptAt = null;

	#[ORM\Column(name: 'next_attempt_at', type: UtcDateTimeType::Name, nullable: true)]
	protected ?\DateTimeImmutable $nextAttemptAt = null;

	#[ORM\Column(name: 'confirmed_at', type: UtcDateTimeType::Name, nullable: true)]
	protected ?\DateTimeImmutable $confirmedAt = null;

	#[ORM\Column(type: Types::STRING, length: 39, nullable: true)]
	protected ?string $pok = null;

	#[ORM\Column(name: 'is_test', type: Types::BOOLEAN)]
	protected bool $test = false;

	#[ORM\Column(name: 'last_error_code', type: Types::INTEGER, nullable: true)]
	protected ?int $lastErrorCode = null;

	#[ORM\Column(name: 'last_error', type: Types::STRING, length: 500, nullable: true)]
	protected ?string $lastError = null;

	#[ORM\Column(name: 'transaction_id', type: Types::STRING, length: 64, nullable: true)]
	protected ?string $transactionId = null;

	/** @var list<array{code: int, message: string}>|null */
	#[ORM\Column(type: Types::JSON, nullable: true)]
	protected ?array $warnings = null;


	/**
	 * Fills a new entity. The storage creates entities without calling the constructor arguments,
	 * so a subclass may define its own constructor only if all its parameters are optional.
	 * @internal
	 */
	public function initialize(string $profile, ?string $reference, \DateTimeImmutable $createdAt): void
	{
		$this->profile = $profile;
		$this->reference = $reference;
		$this->createdAt = self::toStorage($createdAt);
	}


	/**
	 * Copies the sale data and the progress of its registration into the entity.
	 * @internal
	 */
	public function apply(QueuedSale $queued): void
	{
		$sale = $queued->sale;
		$this->state = $queued->state->value;
		$this->eic = $sale->eic;
		$this->delegatingEic = $sale->delegatingEic;
		$this->multipleTaxpayers = $sale->multipleTaxpayers;
		$this->unitId = $sale->unitId;
		$this->registerId = $sale->registerId;
		$this->sequenceNumber = $sale->sequenceNumber;
		$this->saleTime = DateTimeFormat::format($sale->dateTime);
		$this->deadlineAt = self::toStorage($queued->getDeadline());
		$this->totalAmount = $sale->totalAmount->toHalere();
		$this->prepaidAmount = $sale->prepaidAmount?->toHalere();
		$this->redeemedAmount = $sale->redeemedAmount?->toHalere();
		$this->attempts = $queued->attempts;
		$this->uncertainAttempts = $queued->uncertainAttempts;
		$this->firstSentAt = self::toStorage($queued->firstSentAt);
		$this->lastAttemptAt = self::toStorage($queued->lastAttemptAt);
		$this->nextAttemptAt = self::toStorage($queued->nextAttemptAt);
		$this->confirmedAt = self::toStorage($queued->confirmedAt);
		$this->pok = $queued->pok;
		$this->test = $queued->test;
		$this->lastErrorCode = $queued->lastErrorCode;
		$this->lastError = $queued->lastError === null ? null : mb_substr($queued->lastError, 0, self::MaxErrorLength);
		$this->transactionId = $queued->transactionId;
		$this->warnings = $queued->warnings ?: null;
	}


	public function toQueuedSale(): QueuedSale
	{
		return new QueuedSale(
			(int) $this->id,
			$this->profile,
			$this->getSale(),
			$this->reference,
			self::fromStorage($this->createdAt),
			SaleState::from($this->state),
			$this->attempts,
			self::fromStorage($this->firstSentAt),
			self::fromStorage($this->lastAttemptAt),
			self::fromStorage($this->nextAttemptAt),
			self::fromStorage($this->confirmedAt),
			$this->pok,
			$this->test,
			$this->lastErrorCode,
			$this->lastError,
			$this->transactionId,
			array_values($this->warnings ?? []),
			$this->uncertainAttempts,
		);
	}


	public function getSale(): Sale
	{
		return new Sale(
			$this->sequenceNumber,
			DateTimeFormat::parse($this->saleTime),
			Amount::fromHalere((int) $this->totalAmount),
			$this->unitId,
			$this->registerId,
			$this->eic,
			$this->delegatingEic,
			$this->multipleTaxpayers,
			$this->prepaidAmount === null ? null : Amount::fromHalere((int) $this->prepaidAmount),
			$this->redeemedAmount === null ? null : Amount::fromHalere((int) $this->redeemedAmount),
		);
	}


	public function getId(): ?int
	{
		return $this->id;
	}


	public function getProfile(): string
	{
		return $this->profile;
	}


	public function getReference(): ?string
	{
		return $this->reference;
	}


	public function getState(): SaleState
	{
		return SaleState::from($this->state);
	}


	public function getSequenceNumber(): string
	{
		return $this->sequenceNumber;
	}


	public function getTotalAmount(): Amount
	{
		return Amount::fromHalere((int) $this->totalAmount);
	}


	public function getAttempts(): int
	{
		return $this->attempts;
	}


	public function getCreatedAt(): \DateTimeImmutable
	{
		return self::fromStorage($this->createdAt);
	}


	public function getConfirmedAt(): ?\DateTimeImmutable
	{
		return self::fromStorage($this->confirmedAt);
	}


	public function getNextAttemptAt(): ?\DateTimeImmutable
	{
		return self::fromStorage($this->nextAttemptAt);
	}


	public function getDeadlineAt(): \DateTimeImmutable
	{
		return self::fromStorage($this->deadlineAt);
	}


	/** Returns the confirmation code issued by the tax administration. */
	public function getPok(): ?string
	{
		return $this->pok;
	}


	public function isTest(): bool
	{
		return $this->test;
	}


	public function getLastErrorCode(): ?int
	{
		return $this->lastErrorCode;
	}


	public function getLastError(): ?string
	{
		return $this->lastError;
	}


	public function getTransactionId(): ?string
	{
		return $this->transactionId;
	}


	/**
	 * Returns the value in UTC without fractions of a second, as it is stored. Query parameters are passed
	 * this way so that Doctrine binds the UTC wall-clock time.
	 * @return ($date is null ? null : \DateTimeImmutable)
	 * @internal
	 */
	public static function toStorage(?\DateTimeImmutable $date): ?\DateTimeImmutable
	{
		if ($date === null) {
			return null;
		}

		$utc = $date->setTimezone(new \DateTimeZone('UTC'));
		return $utc->setTime((int) $utc->format('G'), (int) $utc->format('i'), (int) $utc->format('s'));
	}


	/**
	 * Returns the stored instant in Czech local time.
	 * @return ($date is null ? null : \DateTimeImmutable)
	 * @internal
	 */
	public static function fromStorage(?\DateTimeImmutable $date): ?\DateTimeImmutable
	{
		return $date?->setTimezone(new \DateTimeZone(DateTimeFormat::TimeZone));
	}
}
