<?php

declare(strict_types=1);

namespace Eet2\Bridges\Doctrine;

use Doctrine\DBAL\Platforms\AbstractPlatform;
use Doctrine\DBAL\Types\DateTimeImmutableType;
use Doctrine\DBAL\Types\Type;
use Eet2\DateTimeFormat;
use Eet2\StorageException;
use function get_debug_type, is_string;


/**
 * Date-time kept in the database in UTC and read back as the same instant. The stock Doctrine type reads
 * the stored value in the default time zone of PHP, where an hour repeats when daylight saving ends and
 * an hour does not exist when it starts, so values from those hours would come back shifted.
 *
 * The type registers itself when the entities of this bridge are loaded.
 */
final class UtcDateTimeType extends DateTimeImmutableType
{
	public const Name = 'eet2_utc_datetime';


	public static function register(): void
	{
		if (!Type::hasType(self::Name)) {
			Type::addType(self::Name, self::class);
		}
	}


	public function getName(): string
	{
		return self::Name;
	}


	public function convertToDatabaseValue(mixed $value, AbstractPlatform $platform): ?string
	{
		if ($value === null) {
			return null;
		}

		if (!$value instanceof \DateTimeImmutable) {
			throw new StorageException('Expected DateTimeImmutable, ' . get_debug_type($value) . ' given.');
		}

		return $value->setTimezone(new \DateTimeZone('UTC'))->format($platform->getDateTimeFormatString());
	}


	public function convertToPHPValue(mixed $value, AbstractPlatform $platform): ?\DateTimeImmutable
	{
		if ($value === null) {
			return null;
		}

		$utc = new \DateTimeZone('UTC');
		if ($value instanceof \DateTimeImmutable) {
			$date = $value;
		} elseif (is_string($value)) {
			$date = \DateTimeImmutable::createFromFormat('!' . $platform->getDateTimeFormatString(), $value, $utc);
			if ($date === false) {
				try {
					$date = new \DateTimeImmutable($value, $utc); // e.g. a value with fractional seconds
				} catch (\Exception $e) {
					throw new StorageException("Invalid date-time '$value' in the EET storage.", 0, $e);
				}
			}
		} else {
			throw new StorageException('Expected a date-time string, ' . get_debug_type($value) . ' given.');
		}

		return $date->setTimezone(new \DateTimeZone(DateTimeFormat::TimeZone));
	}
}
