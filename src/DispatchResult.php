<?php

declare(strict_types=1);

namespace Eet2;


/**
 * Summary of one run of the Dispatcher.
 */
final class DispatchResult
{
	/**
	 * @param  int  $confirmed  sales that obtained the confirmation code
	 * @param  int  $rejected  sales refused permanently
	 * @param  int  $postponed  sales that failed again and will be retried later
	 */
	public function __construct(
		public readonly int $confirmed,
		public readonly int $rejected,
		public readonly int $postponed,
	) {
	}


	public function getTotal(): int
	{
		return $this->confirmed + $this->rejected + $this->postponed;
	}
}
