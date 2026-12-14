<?php

declare(strict_types=1);

namespace Eet2;

use function implode, preg_match;


/**
 * Data of one registered sale (e-tržba) as sent in the <Data> element of the data message.
 *
 * Mapping to the official XML attribute names:
 *   eic              -> eic_popl
 *   delegatingEic    -> eic_poverujiciho
 *   multipleTaxpayers-> povereni_vice_popl
 *   unitId           -> id_jednotky
 *   registerId       -> id_pokl
 *   sequenceNumber   -> porad_cis
 *   dateTime         -> dat_trzby
 *   totalAmount      -> celk_trzba
 *   prepaidAmount    -> urceno_cerp_zuct
 *   redeemedAmount   -> cerp_zuct
 */
final class Sale
{
	public const EicPattern = '~^CZ[0-9]{8,10}$~';
	public const RegisterIdPattern = '~^[0-9a-zA-Z.,:;/#\-_ ]{1,20}$~';
	public const SequenceNumberPattern = '~^[0-9a-zA-Z.,:;/#\-_ ]{1,25}$~';
	public const MaxUnitId = 999_999_999;

	/** date and time of the sale in Czech local time */
	public readonly \DateTimeImmutable $dateTime;


	/**
	 * @param  string  $sequenceNumber  sequence number of the sale, typically the receipt number (porad_cis)
	 * @param  int  $unitId  number of the evidence unit assigned in DIS+ (id_jednotky)
	 * @param  string  $registerId  identifier of the cash register chosen by the taxpayer (id_pokl)
	 * @param  ?string  $eic  EIČ of the taxpayer; null means it is taken from the signing certificate
	 * @param  ?string  $delegatingEic  EIČ of the taxpayer who delegated registration of this sale
	 * @param  bool  $multipleTaxpayers  the sale accrues to several taxpayers (association, co-ownership)
	 * @param  ?Amount  $prepaidAmount  part intended for later drawdown or settlement (vouchers, top-ups)
	 * @param  ?Amount  $redeemedAmount  part that is a drawdown or settlement of an earlier payment
	 */
	public function __construct(
		public readonly string $sequenceNumber,
		\DateTimeInterface $dateTime,
		public readonly Amount $totalAmount,
		public readonly int $unitId,
		public readonly string $registerId,
		public readonly ?string $eic = null,
		public readonly ?string $delegatingEic = null,
		public readonly bool $multipleTaxpayers = false,
		public readonly ?Amount $prepaidAmount = null,
		public readonly ?Amount $redeemedAmount = null,
	) {
		if (!preg_match(self::SequenceNumberPattern, $sequenceNumber)) {
			throw new InvalidArgumentException("Sequence number '$sequenceNumber' must be 1-25 characters of [0-9a-zA-Z.,:;/#-_ ].");
		}

		if (!preg_match(self::RegisterIdPattern, $registerId)) {
			throw new InvalidArgumentException("Register ID '$registerId' must be 1-20 characters of [0-9a-zA-Z.,:;/#-_ ].");
		}

		if ($unitId < 1 || $unitId > self::MaxUnitId) {
			throw new InvalidArgumentException("Unit ID must be between 1 and 999999999, $unitId given.");
		}

		if ($eic !== null && !preg_match(self::EicPattern, $eic)) {
			throw new InvalidArgumentException("EIC '$eic' must match CZ followed by 8-10 digits.");
		}

		if ($delegatingEic !== null && !preg_match(self::EicPattern, $delegatingEic)) {
			throw new InvalidArgumentException("Delegating EIC '$delegatingEic' must match CZ followed by 8-10 digits.");
		}

		$this->dateTime = DateTimeFormat::normalize($dateTime);
	}


	/**
	 * Returns a copy with the taxpayer EIČ filled in.
	 */
	public function withEic(string $eic): self
	{
		return new self(
			$this->sequenceNumber,
			$this->dateTime,
			$this->totalAmount,
			$this->unitId,
			$this->registerId,
			$eic,
			$this->delegatingEic,
			$this->multipleTaxpayers,
			$this->prepaidAmount,
			$this->redeemedAmount,
		);
	}


	/**
	 * Creates a cancellation of this sale: all amounts negated, current date and time, new sequence number.
	 * Cancellations are not linked to the original sale in EET 2.0.
	 */
	public function storno(string $sequenceNumber, ?\DateTimeInterface $dateTime = null): self
	{
		return new self(
			$sequenceNumber,
			$dateTime ?? new \DateTimeImmutable,
			$this->totalAmount->negate(),
			$this->unitId,
			$this->registerId,
			$this->eic,
			$this->delegatingEic,
			$this->multipleTaxpayers,
			$this->prepaidAmount?->negate(),
			$this->redeemedAmount?->negate(),
		);
	}


	/**
	 * Returns the plaintext by which the tax administration identifies the sale:
	 * "eic_popl|id_jednotky|id_pokl|porad_cis|dat_trzby|celk_trzba". Repeated submissions
	 * with the same key are treated as the same sale.
	 */
	public function getUniqueKey(): string
	{
		if ($this->eic === null) {
			throw new InvalidArgumentException('Unique key requires the taxpayer EIC to be set.');
		}

		return implode('|', [
			$this->eic,
			(string) $this->unitId,
			$this->registerId,
			$this->sequenceNumber,
			DateTimeFormat::format($this->dateTime),
			$this->totalAmount->format(),
		]);
	}


	/**
	 * Returns attributes of the <Data> element in schema order. Optional items are omitted when empty.
	 * @return array<string, string>
	 */
	public function toAttributes(): array
	{
		if ($this->eic === null) {
			throw new InvalidArgumentException('The taxpayer EIC must be set before building the message.');
		}

		$attributes = ['eic_popl' => $this->eic];
		if ($this->delegatingEic !== null) {
			$attributes['eic_poverujiciho'] = $this->delegatingEic;
		}

		if ($this->multipleTaxpayers) {
			$attributes['povereni_vice_popl'] = 'true';
		}

		$attributes += [
			'id_jednotky' => (string) $this->unitId,
			'id_pokl' => $this->registerId,
			'porad_cis' => $this->sequenceNumber,
			'dat_trzby' => DateTimeFormat::format($this->dateTime),
			'celk_trzba' => $this->totalAmount->format(),
		];

		if ($this->prepaidAmount !== null) {
			$attributes['urceno_cerp_zuct'] = $this->prepaidAmount->format();
		}

		if ($this->redeemedAmount !== null) {
			$attributes['cerp_zuct'] = $this->redeemedAmount->format();
		}

		return $attributes;
	}
}
