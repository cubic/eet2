<?php

declare(strict_types=1);

namespace Eet2;

use function abs, explode, intdiv, is_finite, is_float, is_int, ltrim, max, number_format, preg_match, sprintf, str_pad, str_replace, strlen, substr, trim;


/**
 * Monetary amount in CZK stored as an integer number of haléře (1/100 CZK).
 * Formats according to the EET data-interface mask: exactly two decimals, no leading zeros, no "-0.00".
 */
final class Amount
{
	/** maximum absolute value in haléře (amounts must be below 100 000 000.00 CZK) */
	public const MaxHalere = 9_999_999_999;


	private function __construct(
		private readonly int $halere,
	) {
		if (abs($halere) > self::MaxHalere) {
			throw new InvalidArgumentException('Amount must be below 100 000 000.00 CZK in absolute value.');
		}
	}


	public static function fromHalere(int $halere): self
	{
		return new self($halere);
	}


	/**
	 * Parses a decimal string such as "1234.50", "1 234,50" or "-0.01". At most two decimal places are allowed.
	 */
	public static function fromString(string $value): self
	{
		$normalized = str_replace([' ', "\u{A0}", ','], ['', '', '.'], trim($value));
		if (!preg_match('~^(-?)(\d+)(?:\.(\d{1,2}))?$~', $normalized, $m)) {
			throw new InvalidArgumentException("Invalid amount '$value'.");
		}

		if (strlen(ltrim($m[2], '0')) > 8) { // checked before the multiplication so that it cannot overflow
			throw new InvalidArgumentException('Amount must be below 100 000 000.00 CZK in absolute value.');
		}

		$fraction = str_pad($m[3] ?? '', 2, '0');
		$halere = (int) $m[2] * 100 + (int) $fraction;
		return new self($m[1] === '-' ? -$halere : $halere);
	}


	/**
	 * Converts a float amount in CZK, rounding half away from zero to haléře. Prefer fromHalere() or fromString()
	 * when the source system keeps exact amounts.
	 */
	public static function fromFloat(float $czk): self
	{
		if (!is_finite($czk) || abs($czk) >= 100_000_000) {
			throw new InvalidArgumentException('Amount must be a finite number below 100 000 000.00 CZK in absolute value.');
		}

		// The amount is rounded in its decimal notation: 1.005 is stored as 1.00499999999999989 and
		// round(1.005 * 100) would give 100. Fifteen significant digits are what a float holds reliably.
		$decimals = max(2, 15 - strlen((string) (int) abs($czk)));
		[$whole, $fraction] = explode('.', number_format(abs($czk), $decimals, '.', ''));
		$halere = (int) $whole * 100 + (int) substr($fraction, 0, 2) + ((int) ($fraction[2] ?? '0') >= 5 ? 1 : 0);
		return new self($czk < 0 ? -$halere : $halere);
	}


	public static function from(self|int|float|string $value): self
	{
		return match (true) {
			$value instanceof self => $value,
			is_int($value) => abs($value) < 100_000_000
				? new self($value * 100)
				: throw new InvalidArgumentException('Amount must be below 100 000 000.00 CZK in absolute value.'),
			is_float($value) => self::fromFloat($value),
			default => self::fromString($value),
		};
	}


	public function toHalere(): int
	{
		return $this->halere;
	}


	public function toFloat(): float
	{
		return $this->halere / 100;
	}


	public function negate(): self
	{
		return new self(-$this->halere);
	}


	public function isNegative(): bool
	{
		return $this->halere < 0;
	}


	public function isZero(): bool
	{
		return $this->halere === 0;
	}


	/**
	 * Formats the amount as required by the XML schema, e.g. "250.00", "-187.20", "0.56".
	 */
	public function format(): string
	{
		$abs = abs($this->halere);
		return ($this->halere < 0 ? '-' : '') . sprintf('%d.%02d', intdiv($abs, 100), $abs % 100);
	}


	public function __toString(): string
	{
		return $this->format();
	}
}
