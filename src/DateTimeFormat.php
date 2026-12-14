<?php

declare(strict_types=1);

namespace Eet2;

use function preg_match, substr;


/**
 * Date-time representation used in EET messages: ISO 8601 with seconds and a mandatory UTC offset,
 * e.g. "2027-01-09T04:25:28+01:00". Czech local times carry +01:00 (CET) or +02:00 (CEST).
 */
final class DateTimeFormat
{
	public const Pattern = '~^\d{4}-\d\d-\d\dT\d\d:\d\d:\d\d(Z|[+\-]\d\d:\d\d)$~';
	public const TimeZone = 'Europe/Prague';


	/**
	 * Converts the value to Czech local time and drops sub-second precision.
	 */
	public static function normalize(\DateTimeInterface $dateTime): \DateTimeImmutable
	{
		$local = \DateTimeImmutable::createFromInterface($dateTime)->setTimezone(new \DateTimeZone(self::TimeZone));
		return $local->setTime((int) $local->format('G'), (int) $local->format('i'), (int) $local->format('s'));
	}


	public static function format(\DateTimeInterface $dateTime): string
	{
		return $dateTime->format('Y-m-d\TH:i:sP');
	}


	public static function parse(string $value): \DateTimeImmutable
	{
		if (!preg_match(self::Pattern, $value)) {
			throw new InvalidArgumentException("Invalid date-time '$value'.");
		}

		try {
			$parsed = new \DateTimeImmutable($value);
		} catch (\Exception $e) { // well-formed but impossible, e.g. month 99
			throw new InvalidArgumentException("Invalid date-time '$value'.", 0, $e);
		}

		// PHP silently rolls over nonexistent days and times (February 31 becomes March 3)
		if ($parsed->format('Y-m-d\TH:i:s') !== substr($value, 0, 19)) {
			throw new InvalidArgumentException("Invalid date-time '$value'.");
		}

		return $parsed;	}


	/**
	 * Adds elapsed time; unlike modify('+48 hours') it is not affected by daylight-saving changes.
	 */
	public static function addSeconds(\DateTimeImmutable $dateTime, int $seconds): \DateTimeImmutable
	{
		return $dateTime->setTimestamp($dateTime->getTimestamp() + $seconds);
	}
}
