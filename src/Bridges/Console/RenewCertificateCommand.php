<?php

declare(strict_types=1);

namespace Eet2\Bridges\Console;

use Eet2\Certificate\CertificateRenewer;
use Eet2\ConfiguredClients;
use Eet2\Exception;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;


/**
 * Renews certificates that are about to expire and replaces their files; meant to be run by cron daily.
 */
final class RenewCertificateCommand extends Command
{
	public function __construct(
		private readonly ConfiguredClients $clients,
		private readonly CertificateRenewer $renewer,
	) {
		parent::__construct('eet2:cert:renew');
	}


	protected function configure(): void
	{
		$this->setDescription('Renews EET certificates expiring soon through the CA EET API')
			->addOption('days', 'd', InputOption::VALUE_REQUIRED, 'Renew when the certificate expires within this number of days', '21')
			->addOption('profile', 'p', InputOption::VALUE_REQUIRED, 'Only this taxpayer profile');
	}


	protected function execute(InputInterface $input, OutputInterface $output): int
	{
		$only = $input->getOption('profile');
		$before = new \DateInterval('P' . max(0, (int) $input->getOption('days')) . 'D');
		$failed = false;
		foreach ($only === null ? $this->clients->getProfiles() : [(string) $only] as $profile) {
			try {
				$config = $this->clients->getProfile($profile);
				$new = $this->renewer->renewFile($config['certificate'], $config['password'], $config['privateKey'], $before);
				if ($new === null) {
					if ($output->isVerbose()) {
						$output->writeln("Profile $profile: renewal is not due");
					}
				} else {
					$this->clients->reset($profile);
					$output->writeln("Profile $profile: certificate renewed, valid until " . $new->getValidTo()->format('Y-m-d'));
				}
			} catch (Exception $e) {
				$failed = true;
				$output->writeln("Profile $profile: <error>{$e->getMessage()}</error>");
			}
		}

		return $failed ? self::FAILURE : self::SUCCESS;
	}
}
