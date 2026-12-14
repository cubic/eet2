<?php

declare(strict_types=1);

namespace Eet2;

use Eet2\Queue\Attempt;
use Eet2\Queue\QueuedSale;
use Eet2\Queue\SaleState;
use Eet2\Queue\SaleStorage;
use Eet2\Response\Confirmation;
use Eet2\Response\ErrorCode;
use Eet2\Response\Exchange;
use Eet2\Response\Warning;
use Eet2\Xml\MessageBuilder;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;
use function array_map, array_values, min;


/**
 * Registers sales reliably: every sale is stored first, then sent, and when the confirmation code cannot be
 * obtained right away the sale stays in the storage and the Dispatcher keeps sending it.
 */
final class Registrar
{
	/** seconds for which a sale being sent is hidden from concurrent dispatchers */
	public const LockSeconds = 300;

	/** @var array<callable(QueuedSale): void>  the sale was confirmed and its POK is known */
	public array $onConfirmed = [];

	/** @var array<callable(QueuedSale): void>  the sale was refused permanently and needs human attention */
	public array $onRejected = [];

	/** @var array<callable(QueuedSale): void>  the first attempt did not succeed, the sale waits for the dispatcher */
	public array $onQueued = [];

	/** @var array<callable(QueuedSale): void>  an attempt failed after the 48-hour deadline */
	public array $onOverdue = [];

	private readonly LoggerInterface $logger;


	/**
	 * @param  int  $initialDelay  seconds before the second attempt; doubles with every further attempt
	 * @param  int  $maxDelay  upper limit of the delay between attempts in seconds
	 * @param  int  $uncertainLimit  number of replies that may or may not be permanent (error 8, SOAP faults,
	 *         unreadable or unverifiable replies) after which the sale is rejected; outages are not counted
	 * @param  bool  $queueOnly  only stores sales and leaves all sending to the dispatcher
	 * @param  bool  $storeXml  keeps request and response XML in the audit trail
	 * @param  ?\Closure(): \DateTimeImmutable  $clock
	 */
	public function __construct(
		private readonly ClientProvider $clients,
		private readonly SaleStorage $storage,
		private readonly int $initialDelay = 60,
		private readonly int $maxDelay = 1800,
		private readonly int $uncertainLimit = 3,
		private readonly bool $queueOnly = false,
		?LoggerInterface $logger = null,
		private readonly bool $storeXml = true,
		private readonly ?\Closure $clock = null,
	) {
		$this->logger = $logger ?? new NullLogger;
	}


	/**
	 * Stores the sale and tries to register it. Check the state of the returned record: confirmed sales carry
	 * the POK, pending ones will be sent by the dispatcher, rejected ones need attention.
	 *
	 * @param  ?string  $reference  identifier chosen by the application, e.g. an order or receipt ID
	 * @throws StorageException  when the sale could not be stored (nothing was sent)
	 */
	public function register(Sale $sale, ?string $reference = null, string $profile = ClientProvider::DefaultProfile): QueuedSale
	{
		if ($sale->eic === null) {
			try {
				$sale = $sale->withEic($this->clients->get($profile)->getCertificate()->getEic());
			} catch (CertificateException $e) {
				// the sale must not be lost; the EIC is filled in when the certificate becomes available
				$this->logger->error('EET certificate is not available: ' . $e->getMessage(), ['profile' => $profile]);
			}
		}

		$now = $this->now();
		$queued = $this->storage->add($profile, $sale, $reference, $now, $this->queueOnly ? $now : DateTimeFormat::addSeconds($now, self::LockSeconds));
		if ($this->queueOnly) {
			$this->fire($this->onQueued, $queued);
			return $queued;
		}

		return $this->attempt($queued);
	}


	/**
	 * Sends a stored sale once and saves the outcome. Used by register() and by the Dispatcher.
	 */
	public function attempt(QueuedSale $queued): QueuedSale
	{
		if ($queued->isConfirmed()) {
			return $queued;
		}

		$now = $this->now();
		$uuid = MessageBuilder::generateUuid();
		$firstAttempt = $queued->attempts === 0;

		// the attempt is recorded before anything is sent: after a crash the next one is marked as repeated,
		// and a process that lost its lock cannot overwrite the result of the one that took over
		if (!$this->storage->beginAttempt($queued, $now, DateTimeFormat::addSeconds($now, self::LockSeconds))) {
			$this->logger->notice('EET sale is being handled by another process', ['saleId' => $queued->id, 'reference' => $queued->reference]);
			return $this->storage->get($queued->id) ?? $queued;
		}

		$result = Attempt::Failed;
		$code = null;
		$exchange = null;
		$responseXml = null;

		try {
			$client = $this->clients->get($queued->profile);
			if ($queued->sale->eic === null) {
				$queued->sale = $queued->sale->withEic($client->getCertificate()->getEic());
			}

			$response = $client->send($queued->sale, firstAttempt: $firstAttempt, uuid: $uuid);
			$exchange = $response->exchange;
			if ($response instanceof Confirmation) {
				$result = Attempt::Confirmed;
				$message = null;
				$this->confirm($queued, $response, $now);

			} else {
				$result = Attempt::Rejected;
				$code = $response->code;
				$message = $response->message;
				$permanent = !$response->isRetryable();
				if ($response->getErrorCode() === ErrorCode::ProcessingFailure) {
					$permanent = ++$queued->uncertainAttempts >= $this->uncertainLimit;
				}

				$this->fail($queued, $message, $code, $permanent, $now);
			}

		} catch (ResponseException $e) {
			$message = $e->getMessage();
			$responseXml = $e->responseBody;
			$exchange = $e->exchange;
			if ($e->response instanceof Confirmation) {
				// a confirmation that cannot be verified proves nothing: the sale stays unconfirmed and is sent
				// again (the server recognizes the repetition); the code is kept only for diagnostics
				$exchange ??= $e->response->exchange;
				$message = "Confirmation not verified (POK {$e->response->pok}): $message";
			}

			$this->fail($queued, $message, null, ++$queued->uncertainAttempts >= $this->uncertainLimit, $now);

		} catch (TransportException | CertificateException $e) {
			$message = $e->getMessage();
			$exchange = $e instanceof TransportException ? $e->exchange : null;
			$this->fail($queued, $message, null, false, $now);

		} catch (InvalidArgumentException | SigningException $e) {
			$message = $e->getMessage();
			$this->fail($queued, $message, null, true, $now);
		}

		$queued->transactionId = $exchange->transactionId ?? $queued->transactionId;
		$context = [
			'saleId' => $queued->id,
			'reference' => $queued->reference,
			'sequenceNumber' => $queued->sale->sequenceNumber,
			'attempts' => $queued->attempts,
		];

		try {
			$saved = $this->storage->saveOutcome($queued, $this->createAttempt($queued, $uuid, $now, $firstAttempt, $result, $code, $message, $exchange, $responseXml));
		} catch (\Throwable $e) {
			$this->logger->critical('EET sale outcome could not be stored: ' . $e->getMessage(), $context + ['state' => $queued->state->value, 'pok' => $queued->pok]);
			throw $e;
		}

		if (!$saved) { // the lock expired and another process took the sale over; its result is the valid one
			$this->logger->warning('EET sale outcome was superseded by another process', $context + ['result' => $result]);
			return $this->storage->get($queued->id) ?? $queued;
		}

		if ($queued->isConfirmed()) {
			$this->fire($this->onConfirmed, $queued);

		} elseif ($queued->isRejected()) {
			$this->logger->error("EET sale needs attention: $message", $context + ['code' => $code]);
			$this->fire($this->onRejected, $queued);

		} else {
			if ($firstAttempt) {
				$this->fire($this->onQueued, $queued);
			}

			if ($queued->isOverdue($now)) {
				$this->logger->error('EET sale is not registered after the 48-hour deadline', $context);
				$this->fire($this->onOverdue, $queued);
			}
		}

		return $queued;
	}


	/**
	 * Returns a rejected sale to the queue, e.g. after the cause was fixed. Uncertain replies are counted from zero
	 * again; the number of attempts is kept, so the message is still marked as a repeated one. When the sale is
	 * not rejected any more (another process requeued or confirmed it), its current stored state is returned.
	 */
	public function requeue(QueuedSale $queued): QueuedSale
	{
		if ($this->storage->requeue($queued, $this->now())) {
			return $queued;
		}

		return $this->storage->get($queued->id) ?? $queued;
	}


	public function getStorage(): SaleStorage
	{
		return $this->storage;
	}


	public function now(): \DateTimeImmutable
	{
		return $this->clock ? ($this->clock)() : new \DateTimeImmutable;
	}


	private function confirm(QueuedSale $queued, Confirmation $confirmation, \DateTimeImmutable $now): void
	{
		$queued->state = SaleState::Confirmed;
		$queued->pok = $confirmation->pok;
		$queued->test = $confirmation->test;
		$queued->confirmedAt = $confirmation->receivedAt;
		$queued->nextAttemptAt = null;
		$queued->lastErrorCode = null;
		$queued->lastError = null;
		$queued->warnings = array_values(array_map(
			fn(Warning $warning): array => ['code' => $warning->code, 'message' => $warning->message],
			$confirmation->warnings,
		));
	}


	private function fail(QueuedSale $queued, string $message, ?int $code, bool $permanent, \DateTimeImmutable $now): void
	{
		$queued->lastError = $message;
		$queued->lastErrorCode = $code;
		if ($permanent) {
			$queued->state = SaleState::Rejected;
			$queued->nextAttemptAt = null;
		} else {
			$delay = (int) min($this->maxDelay, $this->initialDelay * 2 ** min($queued->attempts - 1, 20));
			$queued->nextAttemptAt = DateTimeFormat::addSeconds($now, $delay);
		}
	}


	private function createAttempt(
		QueuedSale $queued,
		string $uuid,
		\DateTimeImmutable $now,
		bool $firstAttempt,
		string $result,
		?int $code,
		?string $message,
		?Exchange $exchange,
		?string $responseXml,
	): Attempt
	{
		return new Attempt(
			$queued->id,
			$uuid,
			$now,
			$firstAttempt,
			$result,
			$code,
			$message,
			$exchange?->transactionId,
			$exchange?->httpStatus ?: null, // 0 = no reply was received
			$exchange?->duration,
			$this->storeXml ? $exchange?->requestXml : null,
			$this->storeXml ? (($exchange?->responseXml ?: $responseXml) ?: null) : null,
		);
	}


	/**
	 * @param  array<callable(QueuedSale): void>  $handlers
	 */
	private function fire(array $handlers, QueuedSale $queued): void
	{
		foreach ($handlers as $handler) {
			try {
				$handler($queued);
			} catch (\Throwable $e) { // a failing listener must not break the registration
				$this->logger->error('EET event handler failed: ' . $e->getMessage(), ['saleId' => $queued->id, 'exception' => $e]);
			}
		}
	}
}
