<?php

declare(strict_types=1);

namespace Eet2\Response;


/**
 * Warning codes of non-critical checks returned in <Varovani> elements; the POK is issued regardless.
 */
enum WarningCode: int
{
	/** The taxpayer EIC in the message differs from the EIC in the certificate. */
	case EicMismatch = 1;

	/** Invalid format of the delegating taxpayer EIC. */
	case InvalidDelegatingEic = 2;

	/** The sale date and time is more than 2 hours after the receipt of the message. */
	case SaleInFuture = 4;

	/** The sale date and time is more than 2 years in the past or before the minimum date of the environment. */
	case SaleFarInPast = 5;

	/** The unit ID does not match the format assigned to evidence units in DIS+. */
	case UnitIdFormat = 6;

	/** The delegating EIC equals the taxpayer EIC. */
	case DelegatingEicEqualsEic = 7;
}
