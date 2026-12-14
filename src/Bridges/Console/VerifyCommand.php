<?php

declare(strict_types=1);

namespace Eet2\Bridges\Console;

use Eet2\Amount;
use Eet2\ClientProvider;
use Eet2\Exception;
use Eet2\Response\Rejection;
use Eet2\Sale;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;


/**
 * Sends a sale in verification mode: checks the certificate, connection and identifiers without registering anything.
 */
final class VerifyCommand extends Command
{
	public function __construct(
		private readonly ClientProvider $clients,
	) {
		parent::__construct('eet2:verify');
	}


	protected function configure(): void
	{
		$this->setDescription('Checks the EET setup by a message in verification mode (nothing is registered)')
			->addArgument('unit', InputArgument::REQUIRED, 'Number of the evidence unit from DIS+ (id_jednotky)')
			->addArgument('register', InputArgument::OPTIONAL, 'Identifier of the cash register (id_pokl)', 'TEST')
			->addOption('profile', 'p', InputOption::VALUE_REQUIRED, 'Taxpayer profile', ClientProvider::DefaultProfile);
	}


	protected function execute(InputInterface $input, OutputInterface $output): int
	{
		try {
			$client = $this->clients->get((string) $input->getOption('profile'));
			$certificate = $client->getCertificate();
			$output->writeln(sprintf(
				'Environment %s, EIC %s, certificate valid until %s',
				$client->getEnvironment()->value,
				$certificate->getEic(),
				$certificate->getValidTo()->format('Y-m-d'),
			));

			$sale = new Sale('VERIFY-' . date('YmdHis'), new \DateTimeImmutable, Amount::fromString('1.00'), (int) $input->getArgument('unit'), (string) $input->getArgument('register'));
			$response = $client->send($sale, verificationMode: true);
		} catch (Exception $e) {
			$output->writeln('<error>' . $e::class . ': ' . $e->getMessage() . '</error>');
			return self::FAILURE;
		}

		foreach ($response->warnings as $warning) {
			$output->writeln("<comment>Warning {$warning->code}: {$warning->message}</comment>");
		}

		$output->writeln('Transaction ID: ' . ($response->exchange->transactionId ?? 'n/a'));
		if ($response instanceof Rejection && $response->isVerificationSuccess()) {
			$output->writeln('<info>OK: ' . $response->message . '</info>');
			return $response->warnings ? self::FAILURE : self::SUCCESS;
		}

		$output->writeln('<error>' . ($response instanceof Rejection ? "Error {$response->code}: {$response->message}" : 'Unexpected confirmation in verification mode') . '</error>');
		return self::FAILURE;
	}
}
