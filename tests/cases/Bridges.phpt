<?php

declare(strict_types=1);

use Eet2\Bridges\NetteDI\Eet2Extension;
use Eet2\ClientProvider;
use Eet2\ConfiguredClients;
use Eet2\Dispatcher;
use Eet2\Environment;
use Eet2\Queue\PdoStorage;
use Eet2\Queue\SaleState;
use Eet2\Registrar;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;
use Tester\Assert;

require __DIR__ . '/../bootstrap.php';
require __DIR__ . '/../helpers.php';

if (!class_exists(Nette\DI\Compiler::class) || !class_exists(Command::class)) {
	Tester\Environment::skip('Requires nette/di and symfony/console.');
}


function createContainer(array $config): Nette\DI\Container
{
	$class = 'Container' . bin2hex(random_bytes(4));
	$compiler = new Nette\DI\Compiler;
	$compiler->addExtension('eet2', new Eet2Extension);
	$compiler->addConfig(['eet2' => $config, 'services' => ['pdo' => ['factory' => 'PDO', 'arguments' => ['sqlite::memory:']]]]);
	eval($compiler->setClassName($class)->compile());
	return new $class;
}


test('registers clients only when no storage is configured', function () {
	$container = createContainer([
		'environment' => 'playground',
		'profiles' => ['default' => FIXTURES_DIR . '/CA_EET-Playground-CZ00000019.p12'],
	]);
	$clients = $container->getByType(ClientProvider::class);
	Assert::type(ConfiguredClients::class, $clients);
	Assert::same(Environment::Playground, $clients->getEnvironment());
	Assert::same(['default'], $clients->getProfiles());
	Assert::null($container->getByType(Registrar::class, throw: false));
	$names = array_values($container->findByTag('console.command'));
	sort($names);
	Assert::same(['eet2:cert:renew', 'eet2:verify'], $names);
});


test('wires the queue and the commands', function () {
	$container = createContainer([
		'environment' => 'playground',
		'profiles' => [
			'default' => ['certificate' => FIXTURES_DIR . '/CA_EET-Playground-CZ00000019.p12', 'password' => PLAYGROUND_P12_PASSWORD],
			'broken' => ['certificate' => FIXTURES_DIR . '/missing.pem'],
		],
		'storage' => new Nette\DI\Definitions\Statement(PdoStorage::class, ['@pdo']),
		'retry' => ['initialDelay' => 10],
		'queueOnly' => true,
	]);
	$storage = $container->getByType(PdoStorage::class);
	$storage->createTables();
	$registrar = $container->getByType(Registrar::class);
	Assert::same($storage, $registrar->getStorage());
	Assert::type(Dispatcher::class, $container->getByType(Dispatcher::class));
	Assert::same('CZ00000019', $container->getByType(ClientProvider::class)->get()->getCertificate()->getEic());

	$tags = $container->findByTag('console.command');
	$names = array_values($tags);
	sort($names);
	Assert::same(['eet2:cert:renew', 'eet2:dispatch', 'eet2:status', 'eet2:verify'], $names);
	$commands = [];
	foreach ($tags as $service => $name) {
		$commands[$name] = $container->getService($service);
		Assert::same($name, $commands[$name]->getName());
	}

	// queue-only mode: nothing is sent, the sale waits
	$queued = $registrar->register(createSale(['dateTime' => new DateTimeImmutable('-3 days')]), 'order-1');
	Assert::same(0, $queued->attempts);

	$tester = new CommandTester($commands['eet2:status']);
	Assert::same(Command::FAILURE, $tester->execute([]));
	Assert::match(
		"Sales: 0 confirmed, 1 pending, 0 rejected, 1 past the 48-hour deadline\n"
		. "Profile default: CZ00000019, playground, certificate 15584C0A86BB6E65CC5C7097792CB26481A9A6AC valid until 2027-05-14%A?%\n"
		. "Profile broken: Failed to read certificate file '%a%missing.pem'.\n",
		str_replace("\r\n", "\n", $tester->getDisplay()),
	);

	$queued->state = SaleState::Confirmed;
	$storage->update($queued);
	$tester = new CommandTester($commands['eet2:dispatch']);
	Assert::same(Command::SUCCESS, $tester->execute([], ['verbosity' => Symfony\Component\Console\Output\OutputInterface::VERBOSITY_VERBOSE]));
	Assert::match('EET: confirmed 0, rejected 0, postponed 0%A?%', $tester->getDisplay());

	$tester = new CommandTester($commands['eet2:cert:renew']);
	Assert::same(Command::FAILURE, $tester->execute(['--days' => '0'], ['verbosity' => Symfony\Component\Console\Output\OutputInterface::VERBOSITY_VERBOSE]));
	Assert::match("Profile default: renewal is not due\nProfile broken: Failed to read certificate file%A%", str_replace("\r\n", "\n", $tester->getDisplay()));
});


test('validates the configuration', function () {
	Assert::exception(
		fn() => createContainer(['environment' => 'test']),
		Nette\DI\InvalidConfigurationException::class,
		"%a%environment%a%'test' given.",
	);
});


test('a long-running process notices a replaced certificate file', function () {
	$file = sys_get_temp_dir() . '/eet2-reload-' . bin2hex(random_bytes(4)) . '.p12';
	copy(FIXTURES_DIR . '/CA_EET-Playground-CZ00000019.p12', $file);
	touch($file, time() - 100);
	$clients = new Eet2\ConfiguredClients(['default' => ['certificate' => $file, 'password' => PLAYGROUND_P12_PASSWORD]], Eet2\Environment::Playground);
	$client = $clients->get();
	Assert::same('CZ00000019', $client->getCertificate()->getEic());
	Assert::same($client, $clients->get());

	copy(FIXTURES_DIR . '/CA_EET-Playground-CZ8551015704.p12', $file);
	Assert::same('CZ8551015704', $clients->get()->getCertificate()->getEic());
	unlink($file);
});
