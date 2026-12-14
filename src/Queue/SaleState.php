<?php

declare(strict_types=1);

namespace Eet2\Queue;


/**
 * State of a sale kept in the storage.
 */
enum SaleState: string
{
	/** Not confirmed yet; it is sent again until the confirmation code is obtained. */
	case Pending = 'pending';

	/** Registered by the tax administration, the confirmation code (POK) is known. */
	case Confirmed = 'confirmed';

	/** Refused in a way that sending again cannot fix; requires human attention, the duty to register remains. */
	case Rejected = 'rejected';
}
