<?php

declare(strict_types=1);

namespace Eet2\Queue;

use Eet2\Amount;
use Eet2\DateTimeFormat;
use Eet2\InvalidArgumentException;
use Eet2\Sale;
use Eet2\StorageException;
use PDO;
use function array_keys, array_map, array_values, explode, file_get_contents, implode, is_array, json_decode, json_encode,
	max, mb_substr, preg_match, str_replace, trim;


/**
 * Storage in a relational database accessed through PDO (MySQL/MariaDB and SQLite are supported out of the box).
 * Create the tables from resources/sql/*.sql or by createTables(). Dates are stored in UTC.
 */
final class PdoStorage implements SaleStorage
{
	private const MaxErrorLength = 500;


	public function __construct(
		private readonly PDO $pdo,
		private readonly string $saleTable = 'eet_sale',
		private readonly string $attemptTable = 'eet_attempt',
	) {
		foreach ([$saleTable, $attemptTable] as $table) {
			if (!preg_match('~^[a-zA-Z_][a-zA-Z0-9_]*$~', $table)) {
				throw new InvalidArgumentException("Invalid table name '$table'.");
			}
		}
	}


	/**
	 * Returns SQL statements creating the tables for the database behind the connection.
	 * @return list<string>
	 */
	public function getSchema(): array
	{
		$driver = (string) $this->pdo->getAttribute(PDO::ATTR_DRIVER_NAME);
		$file = __DIR__ . '/../../resources/sql/' . ($driver === 'sqlite' ? 'sqlite' : 'mysql') . '.sql';
		$sql = (string) file_get_contents($file);
		$sql = str_replace(['eet_sale', 'eet_attempt'], ["\x00sale", "\x00attempt"], $sql);
		$sql = str_replace(["\x00sale", "\x00attempt"], [$this->saleTable, $this->attemptTable], $sql);
		$statements = [];
		foreach (explode(';', $sql) as $statement) {
			$statement = trim((string) preg_replace('~^--.*$~m', '', $statement));
			if ($statement !== '') {
				$statements[] = $statement;
			}
		}

		return $statements;
	}


	public function createTables(): void
	{
		foreach ($this->getSchema() as $statement) {
			$this->pdo->exec($statement);
		}
	}


	public function add(
		string $profile,
		Sale $sale,
		?string $reference,
		\DateTimeImmutable $now,
		\DateTimeImmutable $nextAttemptAt,
	): QueuedSale
	{
		$queued = new QueuedSale(0, $profile, $sale, $reference, $now, nextAttemptAt: $nextAttemptAt);
		$row = ['profile' => $profile, 'reference' => $reference, 'created_at' => self::formatDate($now)] + $this->toRow($queued);
		$columns = array_keys($row);
		$this->execute(
			"INSERT INTO {$this->saleTable} (" . implode(', ', $columns) . ') VALUES (' . implode(', ', array_map(fn($c) => ":$c", $columns)) . ')',
			$row,
		);

		return new QueuedSale((int) $this->pdo->lastInsertId(), $profile, $sale, $reference, self::dropFraction($now), nextAttemptAt: self::dropFraction($nextAttemptAt));
	}


	public function update(QueuedSale $sale): void
	{
		$row = $this->toRow($sale);
		$assignments = implode(', ', array_map(fn($c) => "$c = :$c", array_keys($row)));
		$this->execute("UPDATE {$this->saleTable} SET $assignments WHERE id = :id", $row + ['id' => $sale->id]);
	}


	public function beginAttempt(QueuedSale $sale, \DateTimeImmutable $now, \DateTimeImmutable $lockUntil): bool
	{
		$statement = $this->execute(
			"UPDATE {$this->saleTable} SET attempts = attempts + 1, state = :pending, last_attempt_at = :now,"
			. ' first_sent_at = COALESCE(first_sent_at, :first), next_attempt_at = :until'
			. ' WHERE id = :id AND attempts = :attempts AND state <> :confirmed',
			[
				'pending' => SaleState::Pending->value,
				'now' => self::formatDate($now),
				'first' => self::formatDate($now),
				'until' => self::formatDate($lockUntil),
				'id' => $sale->id,
				'attempts' => $sale->attempts,
				'confirmed' => SaleState::Confirmed->value,
			],
		);
		if ($statement->rowCount() !== 1) {
			return false;
		}

		$sale->attempts++;
		$sale->state = SaleState::Pending;
		$sale->lastAttemptAt = self::dropFraction($now);
		$sale->firstSentAt ??= self::dropFraction($now);
		$sale->nextAttemptAt = self::dropFraction($lockUntil);
		return true;
	}


	public function saveOutcome(QueuedSale $sale, Attempt $attempt): bool
	{
		// inside a transaction of the application a savepoint keeps the two writes atomic as well
		$ownTransaction = !$this->pdo->inTransaction();
		$ownTransaction ? $this->pdo->beginTransaction() : $this->pdo->exec('SAVEPOINT eet2_outcome');

		try {
			$lock = $this->pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'sqlite' ? '' : ' FOR UPDATE';
			$current = $this->execute("SELECT state, attempts, last_attempt_at FROM {$this->saleTable} WHERE id = :id$lock", ['id' => $sale->id])->fetch(PDO::FETCH_ASSOC);
			$applied = is_array($current)
				&& $current['state'] !== SaleState::Confirmed->value
				&& ($sale->isConfirmed() || (int) $current['attempts'] === $sale->attempts);
			if ($applied) {
				if ((int) $current['attempts'] > $sale->attempts) { // a late confirmation keeps the newer bookkeeping
					$sale->attempts = (int) $current['attempts'];
					$sale->lastAttemptAt = max($sale->lastAttemptAt, self::parseDate($current['last_attempt_at']));
				}

				$this->update($sale);
			}

			$this->addAttempt($attempt);
			$ownTransaction ? $this->pdo->commit() : $this->pdo->exec('RELEASE SAVEPOINT eet2_outcome');
		} catch (\Throwable $e) {
			if ($ownTransaction) {
				if ($this->pdo->inTransaction()) {
					$this->pdo->rollBack();
				}
			} elseif ($this->pdo->inTransaction()) {
				$this->pdo->exec('ROLLBACK TO SAVEPOINT eet2_outcome');
				$this->pdo->exec('RELEASE SAVEPOINT eet2_outcome');
			}

			throw $e;
		}

		return $applied;
	}


	public function requeue(QueuedSale $sale, \DateTimeImmutable $now): bool
	{
		$statement = $this->execute(
			"UPDATE {$this->saleTable} SET state = :pending, next_attempt_at = :now, uncertain_attempts = 0"
			. ' WHERE id = :id AND state = :rejected AND attempts = :attempts',
			[
				'pending' => SaleState::Pending->value,
				'now' => self::formatDate($now),
				'id' => $sale->id,
				'rejected' => SaleState::Rejected->value,
				'attempts' => $sale->attempts,
			],
		);
		if ($statement->rowCount() !== 1) {
			return false;
		}

		$sale->state = SaleState::Pending;
		$sale->nextAttemptAt = self::dropFraction($now);
		$sale->uncertainAttempts = 0;
		return true;
	}


	public function get(int $id): ?QueuedSale
	{
		return $this->fetchSales('WHERE id = :id', ['id' => $id])[0] ?? null;
	}


	public function findByReference(string $reference): array
	{
		return $this->fetchSales('WHERE reference = :reference ORDER BY id', ['reference' => $reference]);
	}


	public function findByState(SaleState $state, int $limit = 100): array
	{
		return $this->fetchSales('WHERE state = :state ORDER BY id LIMIT ' . $limit, ['state' => $state->value]);
	}


	public function claimNext(\DateTimeImmutable $now, \DateTimeImmutable $lockUntil): ?QueuedSale
	{
		$params = ['state' => SaleState::Pending->value, 'now' => self::formatDate($now)];
		for ($i = 0; $i < 20; $i++) { // another dispatcher may snatch the candidate; then take the next one
			$candidate = $this->fetchSales('WHERE state = :state AND next_attempt_at <= :now ORDER BY next_attempt_at, id LIMIT 1', $params)[0] ?? null;
			if ($candidate === null) {
				return null;
			}

			$statement = $this->execute(
				"UPDATE {$this->saleTable} SET next_attempt_at = :until WHERE id = :id AND state = :state AND next_attempt_at <= :now",
				$params + ['until' => self::formatDate($lockUntil), 'id' => $candidate->id],
			);
			if ($statement->rowCount() === 1) {
				$candidate->nextAttemptAt = self::dropFraction($lockUntil);
				return $candidate;
			}
		}

		return null;
	}


	public function addAttempt(Attempt $attempt): void
	{
		$this->execute(
			"INSERT INTO {$this->attemptTable} (sale_id, uuid, sent_at, first_attempt, result, code, message, transaction_id, http_status, duration, request_xml, response_xml)"
			. ' VALUES (:sale_id, :uuid, :sent_at, :first_attempt, :result, :code, :message, :transaction_id, :http_status, :duration, :request_xml, :response_xml)',
			[
				'sale_id' => $attempt->saleId,
				'uuid' => $attempt->uuid,
				'sent_at' => self::formatDate($attempt->sentAt),
				'first_attempt' => (int) $attempt->firstAttempt,
				'result' => $attempt->result,
				'code' => $attempt->code,
				'message' => self::truncate($attempt->message),
				'transaction_id' => $attempt->transactionId,
				'http_status' => $attempt->httpStatus,
				'duration' => $attempt->duration,
				'request_xml' => $attempt->requestXml,
				'response_xml' => $attempt->responseXml,
			],
		);
	}


	/**
	 * Returns the audit trail of a sale, oldest attempt first.
	 * @return list<Attempt>
	 */
	public function getAttempts(int $saleId): array
	{
		$attempts = [];
		foreach ($this->execute("SELECT * FROM {$this->attemptTable} WHERE sale_id = :id ORDER BY id", ['id' => $saleId])->fetchAll(PDO::FETCH_ASSOC) as $row) {
			$attempts[] = new Attempt(
				(int) $row['sale_id'],
				(string) $row['uuid'],
				self::parseDate($row['sent_at']) ?? new \DateTimeImmutable,
				(bool) $row['first_attempt'],
				(string) $row['result'],
				$row['code'] === null ? null : (int) $row['code'],
				$row['message'],
				$row['transaction_id'],
				$row['http_status'] === null ? null : (int) $row['http_status'],
				$row['duration'] === null ? null : (float) $row['duration'],
				$row['request_xml'],
				$row['response_xml'],
			);
		}

		return $attempts;
	}


	public function countByState(): array
	{
		$counts = [];
		foreach (SaleState::cases() as $state) {
			$counts[$state->value] = 0;
		}

		foreach ($this->execute("SELECT state, COUNT(*) AS total FROM {$this->saleTable} GROUP BY state", [])->fetchAll(PDO::FETCH_ASSOC) as $row) {
			$counts[(string) $row['state']] = (int) $row['total'];
		}

		return $counts;
	}


	public function countOverdue(\DateTimeImmutable $now): int
	{
		return (int) $this->execute(
			"SELECT COUNT(*) FROM {$this->saleTable} WHERE state <> :state AND deadline_at < :now",
			['state' => SaleState::Confirmed->value, 'now' => self::formatDate($now)],
		)->fetchColumn();
	}


	public function purgeAttemptXml(\DateTimeImmutable $before): int
	{
		return $this->execute(
			"UPDATE {$this->attemptTable} SET request_xml = NULL, response_xml = NULL"
			. ' WHERE sent_at < :before AND (request_xml IS NOT NULL OR response_xml IS NOT NULL)',
			['before' => self::formatDate($before)],
		)->rowCount();
	}


	/**
	 * @return array<string, scalar|null>
	 */
	private function toRow(QueuedSale $queued): array
	{
		$sale = $queued->sale;
		return [
			'state' => $queued->state->value,
			'eic' => $sale->eic,
			'delegating_eic' => $sale->delegatingEic,
			'multiple_taxpayers' => (int) $sale->multipleTaxpayers,
			'unit_id' => $sale->unitId,
			'register_id' => $sale->registerId,
			'sequence_number' => $sale->sequenceNumber,
			'sale_time' => DateTimeFormat::format($sale->dateTime),
			'deadline_at' => self::formatDate($queued->getDeadline()),
			'total_amount' => $sale->totalAmount->toHalere(),
			'prepaid_amount' => $sale->prepaidAmount?->toHalere(),
			'redeemed_amount' => $sale->redeemedAmount?->toHalere(),
			'attempts' => $queued->attempts,
			'uncertain_attempts' => $queued->uncertainAttempts,
			'first_sent_at' => self::formatDate($queued->firstSentAt),
			'last_attempt_at' => self::formatDate($queued->lastAttemptAt),
			'next_attempt_at' => self::formatDate($queued->nextAttemptAt),
			'confirmed_at' => self::formatDate($queued->confirmedAt),
			'pok' => $queued->pok,
			'is_test' => (int) $queued->test,
			'last_error_code' => $queued->lastErrorCode,
			'last_error' => self::truncate($queued->lastError),
			'transaction_id' => $queued->transactionId,
			'warnings' => $queued->warnings ? json_encode($queued->warnings, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE) : null,
		];
	}


	/**
	 * @param  array<string, scalar|null>  $params
	 * @return list<QueuedSale>
	 */
	private function fetchSales(string $condition, array $params): array
	{
		$sales = [];
		foreach ($this->execute("SELECT * FROM {$this->saleTable} $condition", $params)->fetchAll(PDO::FETCH_ASSOC) as $row) {
			$warnings = $row['warnings'] === null ? [] : json_decode((string) $row['warnings'], true);
			$sales[] = new QueuedSale(
				(int) $row['id'],
				(string) $row['profile'],
				new Sale(
					(string) $row['sequence_number'],
					DateTimeFormat::parse((string) $row['sale_time']),
					Amount::fromHalere((int) $row['total_amount']),
					(int) $row['unit_id'],
					(string) $row['register_id'],
					$row['eic'],
					$row['delegating_eic'],
					(bool) $row['multiple_taxpayers'],
					$row['prepaid_amount'] === null ? null : Amount::fromHalere((int) $row['prepaid_amount']),
					$row['redeemed_amount'] === null ? null : Amount::fromHalere((int) $row['redeemed_amount']),
				),
				$row['reference'],
				self::parseDate($row['created_at']) ?? new \DateTimeImmutable,
				SaleState::from((string) $row['state']),
				(int) $row['attempts'],
				self::parseDate($row['first_sent_at']),
				self::parseDate($row['last_attempt_at']),
				self::parseDate($row['next_attempt_at']),
				self::parseDate($row['confirmed_at']),
				$row['pok'],
				(bool) $row['is_test'],
				$row['last_error_code'] === null ? null : (int) $row['last_error_code'],
				$row['last_error'],
				$row['transaction_id'],
				is_array($warnings) ? array_values($warnings) : [],
				(int) $row['uncertain_attempts'],
			);
		}

		return $sales;
	}


	/**
	 * @param  array<string, scalar|null>  $params
	 */
	private function execute(string $sql, array $params): \PDOStatement
	{
		$statement = $this->pdo->prepare($sql);
		if ($statement === false || !$statement->execute($params)) {
			$error = ($statement ?: $this->pdo)->errorInfo();
			throw new StorageException('EET storage query failed: ' . ($error[2] ?? 'unknown error'));
		}

		return $statement;
	}


	private static function formatDate(?\DateTimeImmutable $date): ?string
	{
		return $date?->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d H:i:s');
	}


	private static function parseDate(?string $value): ?\DateTimeImmutable
	{
		return $value === null
			? null
			: (new \DateTimeImmutable($value, new \DateTimeZone('UTC')))->setTimezone(new \DateTimeZone(DateTimeFormat::TimeZone));
	}


	private static function dropFraction(\DateTimeImmutable $date): \DateTimeImmutable
	{
		return self::parseDate(self::formatDate($date)) ?? $date;
	}


	private static function truncate(?string $text): ?string
	{
		return $text === null ? null : mb_substr($text, 0, self::MaxErrorLength);
	}
}
