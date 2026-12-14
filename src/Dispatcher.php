<?php

declare(strict_types=1);

namespace Eet2;

use function microtime;


/**
 * Sends the pending sales that are due. Run it regularly (every minute or so) from cron or a worker.
 */
final class Dispatcher
{
	/**
	 * @param  int  $maxConsecutiveFailures  the run stops after this many failures in a row, which usually
	 *         means an outage; the remaining sales are left for the next run
	 */
	public function __construct(
		private readonly Registrar $registrar,
		private readonly int $maxConsecutiveFailures = 3,
	) {
	}


	/**
	 * @param  int  $limit  maximum number of sales sent in this run
	 * @param  ?float  $timeBudget  seconds after which no further sale is started
	 */
	public function run(int $limit = 100, ?float $timeBudget = null): DispatchResult
	{
		$started = microtime(true);
		$storage = $this->registrar->getStorage();
		$confirmed = $rejected = $postponed = $failuresInRow = 0;

		for ($i = 0; $i < $limit; $i++) {
			if ($timeBudget !== null && microtime(true) - $started >= $timeBudget) {
				break;
			}

			$now = $this->registrar->now();
			$queued = $storage->claimNext($now, DateTimeFormat::addSeconds($now, Registrar::LockSeconds));
			if ($queued === null) {
				break;
			}

			$queued = $this->registrar->attempt($queued);
			if ($queued->isConfirmed()) {
				$confirmed++;
				$failuresInRow = 0;
			} elseif ($queued->isRejected()) {
				$rejected++;
				$failuresInRow = 0;
			} else {
				$postponed++;
				if (++$failuresInRow >= $this->maxConsecutiveFailures) {
					break;
				}
			}
		}

		return new DispatchResult($confirmed, $rejected, $postponed);
	}
}
