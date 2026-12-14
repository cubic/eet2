<?php

declare(strict_types=1);

namespace Eet2;

use Eet2\Certificate\Certificate;
use Eet2\Transport\Transport;
use Psr\Log\LoggerInterface;
use function array_keys, clearstatcache, filemtime, is_string, sha1_file;


/**
 * Clients created on demand from certificate files; the certificate is read when the profile is used for the first time.
 */
final class ConfiguredClients implements ClientProvider
{
	/** @var array<string, array{certificate: string, password: ?string, privateKey: ?string}> */
	private array $profiles = [];

	/** @var array<string, Client> */
	private array $clients = [];

	/** @var array<string, string>  state of the certificate files the clients were created from */
	private array $stamps = [];


	/**
	 * @param  array<string, string|array{certificate: string, password?: ?string, privateKey?: ?string}>  $profiles
	 *         profile name => path of a PKCS#12 or PEM file, or an array with the path, the password and optionally
	 *         a separate PEM file with the private key
	 */
	public function __construct(
		array $profiles,
		private readonly Environment $environment = Environment::Production,
		private readonly ?Transport $transport = null,
		private readonly ?LoggerInterface $logger = null,
		private readonly bool $verifyResponseSignature = true,
	) {
		foreach ($profiles as $name => $profile) {
			$profile = is_string($profile) ? ['certificate' => $profile] : $profile;
			$this->profiles[$name] = [
				'certificate' => $profile['certificate'],
				'password' => $profile['password'] ?? null,
				'privateKey' => $profile['privateKey'] ?? null,
			];
		}
	}


	public function get(string $profile = self::DefaultProfile): Client
	{
		// a long-running worker has to notice that the certificate file was replaced by the renewal
		$stamp = $this->getFileStamp($profile);
		if (($this->stamps[$profile] ?? $stamp) !== $stamp) {
			unset($this->clients[$profile]);
		}

		$this->stamps[$profile] = $stamp;
		return $this->clients[$profile] ??= new Client(
			$this->loadCertificate($profile),
			$this->environment,
			$this->transport,
			$this->logger,
			$this->verifyResponseSignature,
		);
	}


	public function getProfiles(): array
	{
		return array_keys($this->profiles);
	}


	public function getEnvironment(): Environment
	{
		return $this->environment;
	}


	/**
	 * Reads the certificate of the profile from its file.
	 */
	public function loadCertificate(string $profile = self::DefaultProfile): Certificate
	{
		$config = $this->getProfile($profile);
		return Certificate::fromFile($config['certificate'], $config['password'], $config['privateKey']);
	}


	/**
	 * @return array{certificate: string, password: ?string, privateKey: ?string}
	 */
	public function getProfile(string $profile = self::DefaultProfile): array
	{
		return $this->profiles[$profile] ?? throw new InvalidArgumentException("EET profile '$profile' is not configured.");
	}


	/**
	 * Forgets the loaded client so that a replaced certificate file is read again.
	 */
	public function reset(string $profile = self::DefaultProfile): void
	{
		unset($this->clients[$profile], $this->stamps[$profile]);
	}


	private function getFileStamp(string $profile): string
	{
		$config = $this->getProfile($profile);
		$stamp = '';
		foreach ([$config['certificate'], $config['privateKey']] as $file) {
			if ($file !== null) {
				clearstatcache(true, $file);
				$stamp .= @filemtime($file) . ':' . @sha1_file($file) . ';'; // @ - a missing file is reported when it is read
			}
		}

		return $stamp;
	}}
