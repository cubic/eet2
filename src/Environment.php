<?php

declare(strict_types=1);

namespace Eet2;


/**
 * Target environment of the EET 2.0 system.
 */
enum Environment: string
{
	/** Non-production environment for developers; returned POK is not valid (ends with "-ff"). */
	case Playground = 'playground';

	/** Production environment for taxpayers. */
	case Production = 'production';


	public function getEndpointUrl(): string
	{
		return match ($this) {
			self::Playground => 'https://pg.trzbyeet.gov.cz/eet/services/EETServiceSOAP/v4',
			self::Production => 'https://trzbyeet.gov.cz/eet/services/EETServiceSOAP/v4',
		};
	}


	/**
	 * Returns true when a signed confirmation is guaranteed (production). The specification states that
	 * Playground replies are unsigned, although in practice they are signed by a Playground certificate.
	 */
	public function hasSignedResponses(): bool
	{
		return $this === self::Production;
	}


	/** Returns the earliest sale date accepted without a warning. */
	public function getMinimumSaleDate(): \DateTimeImmutable
	{
		return new \DateTimeImmutable(match ($this) {
			self::Playground => '2026-07-01 00:00:00',
			self::Production => '2026-11-01 00:00:00', // transitional regime; 2027-01-01 for regular operation
		}, new \DateTimeZone('Europe/Prague'));
	}
}
