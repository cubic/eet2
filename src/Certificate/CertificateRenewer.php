<?php

declare(strict_types=1);

namespace Eet2\Certificate;

use Eet2\CertificateException;
use Eet2\RenewalException;
use Eet2\Transport\CurlTransport;
use Eet2\Transport\HttpClient;
use Eet2\Transport\HttpResponse;
use Eet2\TransportException;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;
use function array_flip, array_intersect_key, base64_decode, base64_encode, bin2hex, chmod, copy, date, fclose, file_put_contents, fileperms,
	flock, fopen, is_array, is_file, is_string, json_decode, json_encode, max, min, openssl_sign, random_bytes, rawurlencode, rename,
	rtrim, sleep, strlen, strtr, time, unlink;


/**
 * Renews a cash-register certificate through the REST API of CA EET. The request is authorized by a token
 * signed with the certificate being renewed, which therefore has to be still valid.
 */
final class CertificateRenewer
{
	public const ProductionUrl = 'https://ca.caeet.gov.cz/api';
	public const TrialUrl = 'https://ca.zkus.caeet.gov.cz/api';
	public const TestUrl = 'https://ca.test.caeet.gov.cz/api';

	/** lifetime of the authorization token in seconds; the API accepts at most 5 minutes */
	private const TokenLifetime = 240;

	private readonly HttpClient $http;
	private readonly LoggerInterface $logger;
	private readonly \Closure $sleep;


	/**
	 * @param  int  $pollTimeout  seconds to wait for the certificate to be issued; an unfinished request
	 *         is picked up by the next call of renew()
	 * @param  ?\Closure(int): void  $sleep  waits the given number of seconds
	 */
	public function __construct(
		private readonly string $apiUrl = self::ProductionUrl,
		?HttpClient $http = null,
		?LoggerInterface $logger = null,
		private readonly int $pollTimeout = 120,
		?\Closure $sleep = null,
	) {
		$this->http = $http ?? new CurlTransport(timeout: 30.0, connectTimeout: 10.0);
		$this->logger = $logger ?? new NullLogger;
		$this->sleep = $sleep ?? static function (int $seconds): void {
			sleep($seconds);
		};
	}


	/**
	 * Obtains the successor of the given certificate. The callback has to store the new certificate durably;
	 * only then the download is acknowledged, after which the certification authority deletes its copy.
	 * When the callback throws, the same certificate is offered again by the next call.
	 *
	 * @param  callable(Certificate $new, string $pkcs12, string $password): void  $store
	 * @throws RenewalException
	 * @throws TransportException
	 */
	public function renew(Certificate $current, callable $store): Certificate
	{
		if (!$current->isValidAt()) {
			throw new RenewalException('The certificate ' . $current->getEic() . ' has expired and cannot be renewed through the API; issue a new one in DIS+.');
		}

		$context = ['eic' => $current->getEic(), 'serialNumber' => $current->getSerialNumber()];
		$pending = $this->call($current, 'GET', '/request/not-finished', 200)['data'] ?? [];
		if (is_array($pending) && isset($pending[0]) && is_string($pending[0])) {
			$requestId = $pending[0];
			$this->logger->info('EET certificate renewal: resuming an unfinished request', $context + ['requestId' => $requestId]);
		} else {
			$requestId = $this->call($current, 'POST', '/request/renew', 201)['reqId'] ?? null;
			if (!is_string($requestId)) {
				throw new RenewalException('The certification authority did not return a request ID.');
			}

			$this->logger->info('EET certificate renewal requested', $context + ['requestId' => $requestId]);
		}

		$this->waitUntilIssued($current, $requestId);

		$path = '/request/' . rawurlencode($requestId);
		$download = $this->call($current, 'POST', "$path/claim-download", 200);
		$pkcs12 = base64_decode((string) ($download['pkcs12'] ?? ''), strict: true);
		$password = $download['password'] ?? null;
		if ($pkcs12 === false || $pkcs12 === '' || !is_string($password)) {
			throw new RenewalException('The certification authority returned an incomplete certificate download.');
		}

		try {
			$new = Certificate::fromPkcs12($pkcs12, $password);
		} catch (CertificateException $e) {
			throw new RenewalException('The renewed certificate cannot be read: ' . $e->getMessage(), 0, $e);
		}

		$this->assertSuccessor($current, $new);
		$store($new, $pkcs12, $password);
		$this->call($current, 'POST', "$path/ack-download", 204);
		$this->logger->notice('EET certificate renewed', $context + [
			'requestId' => $requestId,
			'newSerialNumber' => $new->getSerialNumber(),
			'validTo' => $new->getValidTo()->format('Y-m-d'),
		]);
		return $new;
	}


	/**
	 * Renews the certificate stored in a file when it expires within the given period, and replaces the file
	 * with the new certificate in PEM format (key encrypted by the same password). The previous file is kept
	 * next to it with a ".bak-<date>" suffix, and so is the ".lock" file guarding concurrent runs. Returns null when the renewal is not due yet.
	 *
	 * @param  ?string  $password  password of the PKCS#12 file or passphrase of the PEM key
	 * @param  ?string  $privateKeyFile  separate PEM file with the private key, if used
	 * @throws RenewalException
	 * @throws TransportException
	 * @throws CertificateException
	 */
	public function renewFile(
		string $file,
		?string $password = null,
		?string $privateKeyFile = null,
		\DateInterval $before = new \DateInterval('P21D'),
	): ?Certificate
	{
		if (!Certificate::fromFile($file, $password, $privateKeyFile)->expiresWithin($before)) {
			return null;
		}

		$lock = @fopen("$file.lock", 'c'); // @ - reported by the exception
		if ($lock === false || !flock($lock, LOCK_EX | LOCK_NB)) {
			throw new RenewalException("Another renewal of '$file' is in progress.");
		}

		try {
			$current = Certificate::fromFile($file, $password, $privateKeyFile); // a concurrent run may have just finished
			if (!$current->expiresWithin($before)) {
				return null;
			}

			return $this->renew($current, static function (Certificate $new) use ($file, $password, $privateKeyFile): void {
				$key = $new->exportPrivateKeyPem($password);
				$contents = $privateKeyFile === null
					? [$file => $new->getPem() . $key]
					: [$privateKeyFile => $key, $file => $new->getPem()];
				$backups = self::replaceFiles($contents, '.bak-' . date('Ymd-His'));
				try { // the download is acknowledged only when the files really work
					$stored = Certificate::fromFile($file, $password, $privateKeyFile);
					if ($stored->getThumbprintSha256() !== $new->getThumbprintSha256()) {
						throw new RenewalException("The certificate stored in '$file' is not the renewed one.");
					}
				} catch (CertificateException | RenewalException $e) {
					self::restoreFiles($backups);
					throw new RenewalException("The renewed certificate could not be stored in '$file': " . $e->getMessage(), 0, $e);
				}
			});
		} finally {
			flock($lock, LOCK_UN);
			fclose($lock); // the lock file stays: deleting it would let two processes lock different files
		}
	}


	/**
	 * The new certificate has to be a successor of the current one; anything else must not replace it.
	 */
	private function assertSuccessor(Certificate $current, Certificate $new): void
	{
		if ($new->getEic() !== $current->getEic()) {
			throw new RenewalException("The renewed certificate belongs to another taxpayer ({$new->getEic()} instead of {$current->getEic()}).");
		}

		if ($new->getThumbprintSha256() === $current->getThumbprintSha256()) {
			throw new RenewalException('The certification authority returned the current certificate instead of a new one.');
		}

		if (!$new->isValidAt()) {
			throw new RenewalException('The renewed certificate is not valid now (' . $new->getValidFrom()->format('Y-m-d') . ' – ' . $new->getValidTo()->format('Y-m-d') . ').');
		}

		if ($new->getValidTo() <= $current->getValidTo()) {
			throw new RenewalException('The renewed certificate does not extend the validity of the current one.');
		}
	}


	/**
	 * Creates the authorization token (JWS compact, RS256) identifying the certificate by its SHA-256 thumbprint.
	 */
	public function createToken(Certificate $certificate, ?int $issuedAt = null): string
	{
		$issuedAt ??= time();
		$encode = static fn(string $data): string => rtrim(strtr(base64_encode($data), '+/', '-_'), '=');
		$header = ['alg' => 'RS256', 'typ' => 'JWT', 'x5t#S256' => $certificate->getThumbprintSha256()];
		$payload = ['iat' => $issuedAt, 'exp' => $issuedAt + self::TokenLifetime];
		$input = $encode(json_encode($header, JSON_THROW_ON_ERROR)) . '.' . $encode(json_encode($payload, JSON_THROW_ON_ERROR));
		if (!openssl_sign($input, $signature, $certificate->getPrivateKey(), OPENSSL_ALGO_SHA256)) {
			throw new RenewalException('Failed to sign the authorization token.');
		}

		return $input . '.' . $encode($signature);
	}


	private function waitUntilIssued(Certificate $current, string $requestId): void
	{
		$waited = 0;
		while (true) {
			$status = $this->call($current, 'GET', '/request/' . rawurlencode($requestId) . '/status', 200);
			$state = $status['state'] ?? null;
			if ($state === 'ISSUED' || $state === 'DELIVERING') {
				return;
			} elseif ($state === 'REJECTED') {
				throw new RenewalException('The renewal request was rejected: ' . ($status['rejectedReason'] ?? 'no reason given'));
			} elseif ($state !== 'INPROCESS') {
				throw new RenewalException("The renewal request $requestId is in an unexpected state '" . (is_string($state) ? $state : '?') . "'.");
			}

			$delay = max(1, min(30, (int) ($status['pollAfterSeconds'] ?? 2)));
			if ($waited + $delay > $this->pollTimeout) {
				throw new RenewalException("The certificate was not issued within {$this->pollTimeout} s; run the renewal again later (request $requestId).");
			}

			($this->sleep)($delay);
			$waited += $delay;
		}
	}


	/**
	 * @param  non-empty-string  $method
	 * @return array<mixed>
	 */
	private function call(Certificate $certificate, string $method, string $path, int $expectedStatus): array
	{
		$response = $this->http->request($method, rtrim($this->apiUrl, '/') . $path, [
			'Authorization' => 'Bearer ' . $this->createToken($certificate),
			'Accept' => 'application/json',
		]);
		$data = $response->body === '' ? [] : json_decode($response->body, true);
		if ($response->statusCode !== $expectedStatus) {
			throw new RenewalException("CA EET API $method $path failed with HTTP {$response->statusCode}" . self::describeError($response, $data), $response->statusCode);
		}

		if (!is_array($data)) {
			throw new RenewalException("CA EET API $method $path returned an invalid response.");
		}

		return $data;
	}


	private static function describeError(HttpResponse $response, mixed $data): string
	{
		$message = is_array($data) && is_string($data['message'] ?? null) ? $data['message'] : null;
		$info = is_array($data) && is_string($data['additionalInfo'] ?? null) ? $data['additionalInfo'] : null;
		$retryAfter = $response->getHeader('Retry-After');
		return ($message === null ? '' : ": $message")
			. ($info === null ? '' : " ($info)")
			. ($retryAfter === null ? '.' : ", retry after $retryAfter s.");
	}


	/**
	 * Replaces several files as one step: everything is prepared in temporary files and backed up first,
	 * the originals stay in place until the very rename and are put back when anything fails.
	 * @param  array<string, string>  $contents  file => new content
	 * @return array<string, string>  file => its backup
	 */
	private static function replaceFiles(array $contents, string $backupSuffix): array
	{
		$temps = $backups = $replaced = [];
		try {
			foreach ($contents as $file => $content) {
				$temp = $file . '.new-' . bin2hex(random_bytes(4));
				$temps[$file] = $temp;
				if (@file_put_contents($temp, $content) !== strlen($content)) { // @ - reported by the exception
					throw new RenewalException("Failed to write the renewed certificate to '$temp'.");
				}

				if (is_file($file)) {
					$permissions = fileperms($file);
					if ($permissions !== false) {
						@chmod($temp, $permissions & 0o777); // @ - not supported everywhere
					}

					if (!@copy($file, $file . $backupSuffix)) {
						throw new RenewalException("Failed to back up '$file'.");
					}

					$backups[$file] = $file . $backupSuffix;
				}
			}

			foreach ($temps as $file => $temp) {
				if (!@rename($temp, $file)) {
					throw new RenewalException("Failed to replace '$file'.");
				}

				$replaced[] = $file;
			}
		} catch (\Throwable $e) {
			self::restoreFiles(array_intersect_key($backups, array_flip($replaced)));
			foreach ($temps as $temp) {
				if (is_file($temp)) {
					@unlink($temp);
				}
			}

			throw $e;
		}

		return $backups;
	}


	/**
	 * @param  array<string, string>  $backups  file => its backup
	 */
	private static function restoreFiles(array $backups): void
	{
		foreach ($backups as $file => $backup) {
			if (!@copy($backup, $file)) {
				throw new RenewalException("Failed to restore '$file' from '$backup'; restore it manually.");
			}
		}
	}
}
