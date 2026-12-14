<?php

declare(strict_types=1);

namespace Eet2\Certificate;

use Eet2\CertificateException;
use function base64_decode, base64_encode, file_get_contents, hash, implode, is_array, is_string, openssl_error_string,
	openssl_pkcs12_read, openssl_pkey_export, openssl_pkey_get_private, openssl_x509_check_private_key, openssl_x509_export, openssl_x509_parse, openssl_x509_read,
	preg_replace, rtrim, str_contains, strtr, sys_get_temp_dir, tempnam, unlink;


/**
 * Cash-register certificate (pokladní certifikát) with its private key, as issued by CA EET.
 */
final class Certificate
{
	/** @var array<string, mixed> result of openssl_x509_parse() */
	private readonly array $info;


	/**
	 * @param  string[]  $chain  PEM certificates of the issuing chain
	 */
	private function __construct(
		private readonly string $pem,
		private readonly \OpenSSLAsymmetricKey $privateKey,
		private readonly array $chain = [],
	) {
		$info = openssl_x509_parse($pem);
		if (!is_array($info)) {
			throw new CertificateException('Failed to parse the certificate: ' . self::lastOpensslError());
		}

		if (!openssl_x509_check_private_key($pem, $privateKey)) {
			self::lastOpensslError();
			throw new CertificateException('The private key does not match the certificate.');
		}

		$this->info = $info;
	}


	/**
	 * Loads a PKCS#12 (.p12/.pfx) container. Files issued by CA EET use the legacy RC2 and 3DES encryption,
	 * which OpenSSL 3 refuses unless the legacy provider is enabled; those are read by a built-in fallback.
	 */
	public static function fromPkcs12(string $data, string $password): self
	{
		if (!@openssl_pkcs12_read($data, $parts, $password)) { // @ - the fallback below reports errors
			$error = self::lastOpensslError();
			try {
				return self::fromLegacyPkcs12($data, $password);
			} catch (CertificateException $e) {
				throw new CertificateException("Failed to read PKCS#12 data: {$e->getMessage()} (OpenSSL: $error)", 0, $e);
			}
		}

		$key = openssl_pkey_get_private($parts['pkey']);
		if ($key === false) {
			throw new CertificateException('Failed to read the private key from PKCS#12: ' . self::lastOpensslError());
		}

		return new self($parts['cert'], $key, $parts['extracerts'] ?? []);
	}


	/**
	 * Reads containers using RC2 and 3DES encryption without the OpenSSL legacy provider.
	 */
	private static function fromLegacyPkcs12(string $data, string $password): self
	{
		$parts = LegacyPkcs12::read($data, $password);
		$key = openssl_pkey_get_private($parts['key']);
		if ($key === false) {
			throw new CertificateException('Failed to read the private key from PKCS#12: ' . self::lastOpensslError());
		}

		$chain = [];
		$own = null;
		foreach ($parts['certificates'] as $pem) {
			if ($own === null && openssl_x509_check_private_key($pem, $key)) {
				$own = $pem;
			} else {
				$chain[] = $pem;
			}
		}

		if ($own === null) {
			throw new CertificateException('The PKCS#12 container has no certificate matching the private key.');
		}

		self::lastOpensslError(); // clears errors queued by the failed attempts
		return new self($own, $key, $chain);
	}


	/**
	 * Loads a certificate with its key from a PKCS#12 or PEM file; the format is detected from the content.
	 * @param  ?string  $password  password of the PKCS#12 container or passphrase of the PEM private key
	 * @param  ?string  $privateKeyFile  PEM file with the key when it is not stored along with the certificate
	 */
	public static function fromFile(string $file, ?string $password = null, ?string $privateKeyFile = null): self
	{
		$data = self::readFile($file);
		if (!str_contains($data, '-----BEGIN ')) {
			return self::fromPkcs12($data, (string) $password);
		}

		return self::fromPem($data, $privateKeyFile === null ? $data : self::readFile($privateKeyFile), $password);
	}


	public static function fromPkcs12File(string $file, string $password): self
	{
		return self::fromPkcs12(self::readFile($file), $password);
	}


	/**
	 * @param  string[]  $chain  PEM certificates of the issuing chain
	 */
	public static function fromPem(
		string $certificatePem,
		string $privateKeyPem,
		?string $passphrase = null,
		array $chain = [],
	): self
	{
		$certificate = @openssl_x509_read($certificatePem); // @ - error is reported via exception
		if ($certificate === false) {
			throw new CertificateException('Failed to read the PEM certificate: ' . self::lastOpensslError());
		}

		$key = openssl_pkey_get_private($privateKeyPem, $passphrase);
		if ($key === false) {
			throw new CertificateException('Failed to read the PEM private key: ' . self::lastOpensslError());
		}

		openssl_x509_export($certificate, $normalizedPem);
		return new self($normalizedPem, $key, $chain);
	}


	/**
	 * Loads a PEM certificate and key; the key may be stored in the same file.
	 */
	public static function fromPemFile(string $certificateFile, ?string $privateKeyFile = null, ?string $passphrase = null): self
	{
		$certificatePem = self::readFile($certificateFile);
		$keyPem = $privateKeyFile === null ? $certificatePem : self::readFile($privateKeyFile);
		return self::fromPem($certificatePem, $keyPem, $passphrase);
	}


	/**
	 * Returns the taxpayer EIČ stored in the certificate subject (CN).
	 */
	public function getEic(): string
	{
		$cn = $this->info['subject']['CN'] ?? null;
		if (!is_string($cn)) {
			throw new CertificateException('The certificate subject does not contain a common name (EIC).');
		}

		return $cn;
	}


	/**
	 * Returns the optional note entered by the taxpayer when requesting the certificate.
	 */
	public function getDescription(): ?string
	{
		$description = $this->info['subject']['description'] ?? null;
		return is_string($description) ? $description : null;
	}


	/** @return array<string, string|string[]> */
	public function getSubject(): array
	{
		return $this->info['subject'];
	}


	/** @return array<string, string|string[]> */
	public function getIssuer(): array
	{
		return $this->info['issuer'];
	}


	/** Returns the serial number as an upper-case hexadecimal string. */
	public function getSerialNumber(): string
	{
		return (string) $this->info['serialNumberHex'];
	}


	public function getValidFrom(): \DateTimeImmutable
	{
		return (new \DateTimeImmutable('@' . $this->info['validFrom_time_t']))->setTimezone(new \DateTimeZone('UTC'));
	}


	public function getValidTo(): \DateTimeImmutable
	{
		return (new \DateTimeImmutable('@' . $this->info['validTo_time_t']))->setTimezone(new \DateTimeZone('UTC'));
	}


	public function isValidAt(?\DateTimeInterface $at = null): bool
	{
		$timestamp = ($at ?? new \DateTimeImmutable)->getTimestamp();
		return $timestamp >= $this->info['validFrom_time_t'] && $timestamp <= $this->info['validTo_time_t'];
	}


	/**
	 * Checks whether the certificate expires within the given interval from now; useful to trigger renewal.
	 */
	public function expiresWithin(\DateInterval $interval, ?\DateTimeInterface $now = null): bool
	{
		$limit = \DateTimeImmutable::createFromInterface($now ?? new \DateTimeImmutable)->add($interval);
		return $this->getValidTo() <= $limit;
	}


	public function getPem(): string
	{
		return $this->pem;
	}


	/** Returns the certificate in binary DER encoding. */
	public function getDer(): string
	{
		$body = preg_replace('~-----(BEGIN|END) CERTIFICATE-----|\s~', '', $this->pem);
		return (string) base64_decode((string) $body, strict: true);
	}


	/** Returns the DER certificate encoded in Base64 as used in the BinarySecurityToken. */
	public function getDerBase64(): string
	{
		return base64_encode($this->getDer());
	}


	/**
	 * Returns the SHA-256 thumbprint of the DER certificate in base64url, as used in the JWT header x5t#S256.
	 */
	public function getThumbprintSha256(): string
	{
		return rtrim(strtr(base64_encode(hash('sha256', $this->getDer(), binary: true)), '+/', '-_'), '=');
	}


	public function getPrivateKey(): \OpenSSLAsymmetricKey
	{
		return $this->privateKey;
	}


	/** @return string[]  PEM certificates of the issuing chain, if available */
	public function getChain(): array
	{
		return $this->chain;
	}


	/**
	 * Exports the private key as PEM, optionally encrypted with a passphrase (AES-256-CBC).
	 * Useful for converting legacy PKCS#12 files to a format readable by OpenSSL 3.
	 */
	public function exportPrivateKeyPem(?string $passphrase = null): string
	{
		$options = $passphrase === null ? [] : ['encrypt_key' => true, 'encrypt_key_cipher' => OPENSSL_CIPHER_AES_256_CBC];
		if (openssl_pkey_export($this->privateKey, $pem, $passphrase, $options)) {
			return $pem;
		}

		// OpenSSL on Windows fails without a configuration file; an empty one is sufficient
		$config = tempnam(sys_get_temp_dir(), 'eet2-openssl');
		try {
			if ($config !== false && openssl_pkey_export($this->privateKey, $pem, $passphrase, $options + ['config' => $config])) {
				return $pem;
			}
		} finally {
			if ($config !== false) {
				@unlink($config); // @ - cleanup only
			}
		}

		throw new CertificateException('Failed to export the private key: ' . self::lastOpensslError());
	}


	private static function readFile(string $file): string
	{
		$data = @file_get_contents($file); // @ - error is handled below
		if ($data === false) {
			throw new CertificateException("Failed to read certificate file '$file'.");
		}

		return $data;
	}


	private static function lastOpensslError(): string
	{
		$messages = [];
		while (($message = openssl_error_string()) !== false) {
			$messages[] = $message;
		}

		return $messages ? implode('; ', $messages) : 'unknown error';
	}
}
