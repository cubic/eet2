<?php

declare(strict_types=1);

namespace Eet2;

use Eet2\Certificate\Certificate;
use Eet2\Response\Confirmation;
use Eet2\Response\Exchange;
use Eet2\Response\Rejection;
use Eet2\Transport\CurlTransport;
use Eet2\Transport\Transport;
use Eet2\Xml\MessageBuilder;
use Eet2\Xml\ResponseParser;
use Eet2\Xml\SignatureVerifier;
use Eet2\Xml\Signer;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;
use function microtime, round, strcasecmp, strlen;


/**
 * Sends registered sales to the EET 2.0 system: builds, signs and posts the data message and interprets the reply.
 * One client corresponds to one taxpayer certificate and one target environment.
 */
final class Client
{
	public const MaxMessageSize = 12 * 1024;

	/** organization name in the subject of the certificate signing production confirmations */
	public const ConfirmationSignerOrganization = 'Generální finanční ředitelství';

	/** PEM files of the I.CA chain issuing the confirmation signing certificate */
	public const ConfirmationTrustedCertificates = [
		__DIR__ . '/../resources/ca/ica_root_ca_rsa_2022.pem',
		__DIR__ . '/../resources/ca/ica_public_ca_rsa_2022.pem',
	];

	private readonly Transport $transport;
	private readonly LoggerInterface $logger;
	private readonly bool $verifyResponseSignature;
	private readonly SignatureVerifier $verifier;
	private readonly string $endpointUrl;
	private readonly MessageBuilder $builder;
	private readonly Signer $signer;
	private readonly ResponseParser $parser;


	/**
	 * @param  bool  $verifyResponseSignature  verifies the signature of confirmations; a missing signature is
	 *         an error in production and only logged on the Playground
	 * @param  ?string  $endpointUrl  overrides the environment URL, e.g. for a local mock server
	 */
	public function __construct(
		private readonly Certificate $certificate,
		private readonly Environment $environment = Environment::Production,
		?Transport $transport = null,
		?LoggerInterface $logger = null,
		bool $verifyResponseSignature = true,
		?SignatureVerifier $verifier = null,
		?string $endpointUrl = null,
		private readonly bool $validateSchema = true,
	) {
		$this->transport = $transport ?? new CurlTransport;
		$this->logger = $logger ?? new NullLogger;
		$this->verifyResponseSignature = $verifyResponseSignature;
		$this->verifier = $verifier ?? new SignatureVerifier(self::ConfirmationTrustedCertificates, self::ConfirmationSignerOrganization);
		$this->endpointUrl = $endpointUrl ?? $environment->getEndpointUrl();
		$this->builder = new MessageBuilder;
		$this->signer = new Signer;
		$this->parser = new ResponseParser;
	}


	/**
	 * Sends one data message and returns the reply. Throws TransportException when no reply was received
	 * (the sale may still have been registered; send again with $firstAttempt = false).
	 *
	 * @param  bool  $firstAttempt  false when the same sale is being re-sent after a failure
	 * @param  bool  $verificationMode  only checks processability; no sale is registered, the reply is a Rejection with code 0
	 * @param  ?string  $uuid  message UUID; generated when null
	 * @param  ?\DateTimeInterface  $sentAt  time of sending; now when null
	 * @throws TransportException
	 * @throws ResponseException
	 * @throws CertificateException
	 * @throws InvalidArgumentException
	 */
	public function send(
		Sale $sale,
		bool $firstAttempt = true,
		bool $verificationMode = false,
		?string $uuid = null,
		?\DateTimeInterface $sentAt = null,
	): Confirmation|Rejection
	{
		$uuid ??= MessageBuilder::generateUuid();
		$requestXml = $this->buildRequest($sale, $uuid, $sentAt, $firstAttempt, $verificationMode);
		$context = ['uuid' => $uuid, 'sequenceNumber' => $sale->sequenceNumber, 'environment' => $this->environment->value];

		$start = microtime(true);
		try {
			$http = $this->transport->post($this->endpointUrl, $requestXml, [
				'Content-Type' => 'text/xml; charset=utf-8',
				'SOAPAction' => MessageBuilder::SoapAction,
			]);
		} catch (TransportException $e) {
			$e->exchange = new Exchange($requestXml, '', null, round(microtime(true) - $start, 3), 0);
			$this->logger->error('EET transport failure: ' . $e->getMessage(), $context + ['timeout' => $e->isTimeout()]);
			throw $e;
		}

		$exchange = new Exchange(
			requestXml: $requestXml,
			responseXml: $http->body,
			transactionId: $http->getHeader('X-Global-Transaction-Id'),
			duration: round(microtime(true) - $start, 3),
			httpStatus: $http->statusCode,
		);
		$context += ['transactionId' => $exchange->transactionId, 'duration' => $exchange->duration, 'httpStatus' => $http->statusCode];

		try {
			$response = $this->parser->parse($http->body, $exchange);
		} catch (SoapFaultException $e) {
			$e->exchange = $exchange;
			$this->logger->error('EET SOAP fault: ' . $e->faultString, $context);
			throw $e;
		} catch (ResponseException $e) {
			if ($http->statusCode >= 500) {
				$this->logger->error("EET server error HTTP {$http->statusCode}", $context);
				$failure = new TransportException("The EET server responded with HTTP {$http->statusCode}.", timeout: false, code: $http->statusCode, previous: $e);
				$failure->exchange = $exchange;
				throw $failure;
			}

			$e->exchange = $exchange;
			$this->logger->error('EET invalid response: ' . $e->getMessage(), $context);
			throw $e;
		}

		try {
			// the reply header carries the UUID only optionally; when present it must be ours
			if ($response->uuid !== null && strcasecmp($response->uuid, $uuid) !== 0) {
				$this->logger->error('EET response belongs to another message', $context + ['responseUuid' => $response->uuid]);
				throw new ResponseException("The response UUID '{$response->uuid}' does not match the UUID of the sent message.", $http->body);
			}

			if ($response instanceof Confirmation) {
				if ($this->verifyResponseSignature) {
					$this->verifyConfirmation($response, $http->body, $context);
				}

				// a test confirmation does not register anything; in production it must never pass for a real one
				if ($this->environment === Environment::Production && ($response->test || $response->isFictitiousPok())) {
					$this->logger->error('EET production endpoint returned a test confirmation', $context + ['pok' => $response->pok]);
					throw new ResponseException('The production environment returned a test confirmation.', $http->body, $response);
				}
			}
		} catch (ResponseException $e) {
			$e->exchange = $exchange;
			throw $e;
		}

		if ($response instanceof Confirmation) {
			$this->logger->info('EET sale confirmed', $context + ['pok' => $response->pok, 'warnings' => count($response->warnings)]);

		} elseif ($response->isVerificationSuccess()) {
			$this->logger->info('EET verification succeeded', $context + ['warnings' => count($response->warnings)]);

		} else {
			$this->logger->warning("EET sale rejected: {$response->code} {$response->message}", $context + ['retryable' => $response->isRetryable()]);
		}

		return $response;
	}


	/**
	 * Builds and signs the data message without sending it; useful for debugging and tests.
	 */
	public function buildRequest(
		Sale $sale,
		?string $uuid = null,
		?\DateTimeInterface $sentAt = null,
		bool $firstAttempt = true,
		bool $verificationMode = false,
	): string
	{
		if (!$this->certificate->isValidAt($sentAt)) {
			throw new CertificateException('The cash-register certificate ' . $this->certificate->getEic() . ' is not valid (expires ' . $this->certificate->getValidTo()->format('Y-m-d') . ').');
		}

		if ($sale->eic === null) {
			$sale = $sale->withEic($this->certificate->getEic());
		}

		$document = $this->builder->build($sale, $uuid ?? MessageBuilder::generateUuid(), $sentAt ?? new \DateTimeImmutable, $firstAttempt, $verificationMode);
		if ($this->validateSchema) {
			$this->builder->validateSchema($document);
		}

		$xml = $this->signer->sign($document, $this->certificate)->saveXML();
		if ($xml === false) {
			throw new SigningException('Failed to serialize the data message.');
		}

		if (strlen($xml) > self::MaxMessageSize) {
			throw new SigningException('The data message exceeds the limit of 12 kB.');
		}

		return $xml;
	}


	/**
	 * @param  array<string, mixed>  $context
	 * @throws ResponseException
	 */
	private function verifyConfirmation(Confirmation $response, string $responseXml, array $context): void
	{
		$document = $this->parser->load($responseXml);
		if (!$this->verifier->isSigned($document)) {
			if ($this->environment->hasSignedResponses()) {
				$this->logger->error('EET confirmation is not signed', $context + ['pok' => $response->pok]);
				throw new ResponseException('The confirmation is not signed.', $responseXml, $response);
			}

			$this->logger->notice('EET confirmation is not signed (allowed outside production)', $context);
			return;
		}

		try {
			$signer = $this->verifier->verify($document);
			$this->logger->debug('EET confirmation signature verified', $context + ['signer' => $signer['subject']['CN'] ?? null]);
		} catch (ResponseException $e) {
			$this->logger->error('EET confirmation signature invalid: ' . $e->getMessage(), $context + ['pok' => $response->pok]);
			throw new ResponseException($e->getMessage(), $responseXml, $response, $e);
		}
	}


	public function getEnvironment(): Environment
	{
		return $this->environment;
	}


	public function getCertificate(): Certificate
	{
		return $this->certificate;
	}
}
