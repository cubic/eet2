<?php

declare(strict_types=1);

namespace Eet2\Bridges\Console;

use Eet2\Dispatcher;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;


/**
 * Sends the pending sales that are due; meant to be run by cron every minute.
 */
final class DispatchCommand extends Command
{
	public function __construct(
		private readonly Dispatcher $dispatcher,
	) {
		parent::__construct('eet2:dispatch');
	}


	protected function configure(): void
	{
		$this->setDescription('Sends EET sales waiting in the queue')
			->addOption('limit', 'l', InputOption::VALUE_REQUIRED, 'Maximum number of sales sent in this run', '100')
			->addOption('time', 't', InputOption::VALUE_REQUIRED, 'Seconds after which no further sale is started', '50');
	}


	protected function execute(InputInterface $input, OutputInterface $output): int
	{
		$result = $this->dispatcher->run((int) $input->getOption('limit'), (float) $input->getOption('time'));
		if ($result->getTotal() > 0 || $output->isVerbose()) {
			$output->writeln("EET: confirmed {$result->confirmed}, rejected {$result->rejected}, postponed {$result->postponed}");
		}

		return $result->rejected > 0 ? self::FAILURE : self::SUCCESS;
	}
}
