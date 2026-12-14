<?php

declare(strict_types=1);

namespace Eet2\Bridges\Console;

use Eet2\ClientProvider;
use Eet2\Exception;
use Eet2\Queue\SaleState;
use Eet2\Registrar;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;


/**
 * Shows the state of the queue and of the certificates; fails when something needs attention, so it can be monitored.
 */
final class StatusCommand extends Command
{
	private const ExpiryWarning = 'P21D';


	public function __construct(
		private readonly Registrar $registrar,
		private readonly ClientProvider $clients,
	) {
		parent::__construct('eet2:status');
	}


	protected function configure(): void
	{
		$this->setDescription('Shows the EET queue and certificates; exits with 1 when attention is needed');
	}


	protected function execute(InputInterface $input, OutputInterface $output): int
	{
		$storage = $this->registrar->getStorage();
		$now = $this->registrar->now();
		$counts = $storage->countByState();
		$overdue = $storage->countOverdue($now);
		$problem = $overdue > 0 || $counts[SaleState::Rejected->value] > 0;

		$output->writeln('Sales: ' . $counts[SaleState::Confirmed->value] . ' confirmed, '
			. $counts[SaleState::Pending->value] . ' pending, '
			. $counts[SaleState::Rejected->value] . ' rejected, '
			. "$overdue past the 48-hour deadline");

		foreach ($storage->findByState(SaleState::Rejected, 20) as $sale) {
			$output->writeln(sprintf(
				'  <error>rejected</error> #%d %s %s CZK (%s): %s%s',
				$sale->id,
				$sale->sale->sequenceNumber,
				$sale->sale->totalAmount->format(),
				$sale->reference ?? 'no reference',
				$sale->lastErrorCode === null ? '' : "[{$sale->lastErrorCode}] ",
				$sale->lastError ?? '',
			));
		}

		foreach ($this->clients->getProfiles() as $profile) {
			try {
				$client = $this->clients->get($profile);
				$certificate = $client->getCertificate();
				$validTo = $certificate->getValidTo();
				$expiring = $certificate->expiresWithin(new \DateInterval(self::ExpiryWarning), $now);
				$problem = $problem || $expiring;
				$output->writeln(sprintf(
					'Profile %s: %s, %s, certificate %s valid until %s%s',
					$profile,
					$certificate->getEic(),
					$client->getEnvironment()->value,
					$certificate->getSerialNumber(),
					$validTo->format('Y-m-d'),
					$expiring ? ' <error>expires soon</error>' : '',
				));
			} catch (Exception $e) {
				$problem = true;
				$output->writeln("Profile $profile: <error>{$e->getMessage()}</error>");
			}
		}

		return $problem ? self::FAILURE : self::SUCCESS;
	}
}
