<?php

declare(strict_types=1);

namespace Eet2\Bridges\NetteDI;

use Eet2\Bridges\Console;
use Eet2\Certificate\CertificateRenewer;
use Eet2\ConfiguredClients;
use Eet2\Dispatcher;
use Eet2\Environment;
use Eet2\Registrar;
use Eet2\Transport\CurlTransport;
use Nette\DI\CompilerExtension;
use Nette\DI\Definitions\Statement;
use Nette\Schema\Expect;
use Nette\Schema\Schema;
use Symfony\Component\Console\Command\Command;
use function class_exists;


/**
 * Registers the EET 2.0 client in a Nette DI container.
 *
 * eet2:
 *     environment: production        # or playground
 *     profiles:
 *         default:
 *             certificate: %appDir%/../secrets/eet.p12   # PKCS#12 or PEM
 *             password: ...
 *     storage: Eet2\Queue\PdoStorage(@pdo)   # enables Registrar, Dispatcher and the queue commands
 */
final class Eet2Extension extends CompilerExtension
{
	public function getConfigSchema(): Schema
	{
		$service = Expect::anyOf(Expect::string(), Expect::type(Statement::class))->nullable();
		return Expect::structure([
			'environment' => Expect::anyOf(Environment::Production->value, Environment::Playground->value)->default(Environment::Production->value),
			'profiles' => Expect::arrayOf(
				Expect::anyOf(Expect::string(), Expect::structure([
					'certificate' => Expect::string()->required(),
					'password' => Expect::string()->nullable(),
					'privateKey' => Expect::string()->nullable(),
				])->castTo('array')),
				Expect::string(),
			),
			'timeout' => Expect::anyOf(Expect::float(), Expect::int())->default(5.0),
			'connectTimeout' => Expect::anyOf(Expect::float(), Expect::int())->default(2.0),
			'verifyResponseSignature' => Expect::bool(true),
			'logger' => (clone $service),
			'storage' => (clone $service),
			'retry' => Expect::structure([
				'initialDelay' => Expect::int(60)->min(1),
				'maxDelay' => Expect::int(1800)->min(1),
				'uncertainLimit' => Expect::int(3)->min(1),
			]),
			'queueOnly' => Expect::bool(false),
			'storeXml' => Expect::bool(true),
			'certificateAuthorityUrl' => Expect::string()->nullable(),
			'commands' => Expect::bool(true),
		]);
	}


	public function loadConfiguration(): void
	{
		$builder = $this->getContainerBuilder();
		/** @var \stdClass $config */
		$config = $this->getConfig();
		$environment = Environment::from($config->environment);

		$transport = $builder->addDefinition($this->prefix('transport'))
			->setFactory(CurlTransport::class, ['timeout' => (float) $config->timeout, 'connectTimeout' => (float) $config->connectTimeout])
			->setAutowired(false);

		$builder->addDefinition($this->prefix('clients'))
			->setFactory(ConfiguredClients::class, [
				'profiles' => $config->profiles,
				'environment' => new Statement(Environment::class . '::from', [$environment->value]),
				'transport' => $transport,
				'logger' => $config->logger,
				'verifyResponseSignature' => $config->verifyResponseSignature,
			]);

		$builder->addDefinition($this->prefix('renewer'))
			->setFactory(CertificateRenewer::class, [
				'apiUrl' => $config->certificateAuthorityUrl
					?? ($environment === Environment::Production ? CertificateRenewer::ProductionUrl : CertificateRenewer::TestUrl),
				'logger' => $config->logger,
			]);

		$commands = [];
		if ($config->storage !== null) {
			$storage = $builder->addDefinition($this->prefix('storage'))
				->setFactory($config->storage);

			$builder->addDefinition($this->prefix('registrar'))
				->setFactory(Registrar::class, [
					'storage' => $storage,
					'initialDelay' => $config->retry->initialDelay,
					'maxDelay' => $config->retry->maxDelay,
					'uncertainLimit' => $config->retry->uncertainLimit,
					'queueOnly' => $config->queueOnly,
					'logger' => $config->logger,
					'storeXml' => $config->storeXml,
				]);

			$builder->addDefinition($this->prefix('dispatcher'))
				->setFactory(Dispatcher::class);

			$commands += [
				'eet2:dispatch' => Console\DispatchCommand::class,
				'eet2:status' => Console\StatusCommand::class,
			];
		}

		if ($config->commands && class_exists(Command::class)) {
			$commands += [
				'eet2:verify' => Console\VerifyCommand::class,
				'eet2:cert:renew' => Console\RenewCertificateCommand::class,
			];
			foreach ($commands as $name => $class) {
				$builder->addDefinition($this->prefix('command.' . strtr($name, ':', '.')))
					->setFactory($class)
					->addTag('console.command', $name)
					->setAutowired(false);
			}
		}
	}
}
