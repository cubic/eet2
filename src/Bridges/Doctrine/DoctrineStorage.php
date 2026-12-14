<?php

declare(strict_types=1);

namespace Eet2\Bridges\Doctrine;

use Doctrine\DBAL\LockMode;
use Doctrine\ORM\EntityManagerInterface;
use Eet2\InvalidArgumentException;
use Eet2\Queue\Attempt;
use Eet2\Queue\QueuedSale;
use Eet2\Queue\SaleState;
use Eet2\Queue\SaleStorage;
use Eet2\Sale;
use Eet2\StorageException;
use function array_map, array_values, is_a, max;


/**
 * Storage of the sale queue in Doctrine ORM entities supplied by the application (subclasses of SaleEntity
 * and AttemptEntity). Every write is flushed immediately because an issued confirmation code must not be lost;
 * note that EntityManager::flush() also writes other pending changes of the application.
 */
final class DoctrineStorage implements SaleStorage
{
	/**
	 * @param  class-string<SaleEntity>  $saleClass
	 * @param  class-string<AttemptEntity>  $attemptClass
	 */
	public function __construct(
		private readonly EntityManagerInterface $entityManager,
		private readonly string $saleClass,
		private readonly string $attemptClass,
	) {
		UtcDateTimeType::register();
		if (!is_a($saleClass, SaleEntity::class, allow_string: true)) {
			throw new InvalidArgumentException("Class $saleClass must extend " . SaleEntity::class . '.');
		}

		if (!is_a($attemptClass, AttemptEntity::class, allow_string: true)) {
			throw new InvalidArgumentException("Class $attemptClass must extend " . AttemptEntity::class . '.');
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
		$entity = new ($this->saleClass);
		$entity->initialize($profile, $reference, $now);
		$entity->apply(new QueuedSale(0, $profile, $sale, $reference, $now, nextAttemptAt: $nextAttemptAt));
		$this->entityManager->persist($entity);
		$this->entityManager->flush();
		return $entity->toQueuedSale();
	}


	public function update(QueuedSale $sale): void
	{
		$entity = $this->entityManager->find($this->saleClass, $sale->id)
			?? throw new StorageException("EET sale #{$sale->id} does not exist.");
		$entity->apply($sale);
		$this->entityManager->flush();
	}


	public function beginAttempt(QueuedSale $sale, \DateTimeImmutable $now, \DateTimeImmutable $lockUntil): bool
	{
		$started = $this->entityManager
			->createQuery("UPDATE {$this->saleClass} s SET s.attempts = s.attempts + 1, s.state = :pending, s.lastAttemptAt = :now,"
				. ' s.firstSentAt = COALESCE(s.firstSentAt, :now), s.nextAttemptAt = :until'
				. ' WHERE s.id = :id AND s.attempts = :attempts AND s.state <> :confirmed')
			->setParameters([
				'pending' => SaleState::Pending->value,
				'now' => SaleEntity::toStorage($now),
				'until' => SaleEntity::toStorage($lockUntil),
				'id' => $sale->id,
				'attempts' => $sale->attempts,
				'confirmed' => SaleState::Confirmed->value,
			])
			->execute();
		$entity = $this->entityManager->find($this->saleClass, $sale->id);
		if ($entity !== null) {
			$this->entityManager->refresh($entity); // the bulk update bypassed the entity
		}

		if ($started !== 1 || $entity === null) {
			return false;
		}

		$current = $entity->toQueuedSale();
		$sale->attempts = $current->attempts;
		$sale->state = $current->state;
		$sale->lastAttemptAt = $current->lastAttemptAt;
		$sale->firstSentAt = $current->firstSentAt;
		$sale->nextAttemptAt = $current->nextAttemptAt;
		return true;
	}


	public function saveOutcome(QueuedSale $sale, Attempt $attempt): bool
	{
		return (bool) $this->entityManager->wrapInTransaction(function () use ($sale, $attempt): bool {
			$entity = $this->entityManager->find($this->saleClass, $sale->id);
			if ($entity !== null) {
				$this->entityManager->refresh($entity, LockMode::PESSIMISTIC_WRITE); // current row, locked until commit
			}

			$applied = $entity !== null
				&& $entity->getState() !== SaleState::Confirmed
				&& ($sale->isConfirmed() || $entity->getAttempts() === $sale->attempts);
			if ($applied) {
				$current = $entity->toQueuedSale();
				if ($current->attempts > $sale->attempts) { // a late confirmation keeps the newer bookkeeping
					$sale->attempts = $current->attempts;
					$sale->lastAttemptAt = max($sale->lastAttemptAt, $current->lastAttemptAt);
				}

				$entity->apply($sale);
			}

			$record = new ($this->attemptClass);
			$record->apply($attempt);
			$this->entityManager->persist($record);
			return $applied;
		});
	}


	public function requeue(QueuedSale $sale, \DateTimeImmutable $now): bool
	{
		$requeued = $this->entityManager
			->createQuery("UPDATE {$this->saleClass} s SET s.state = :pending, s.nextAttemptAt = :now, s.uncertainAttempts = 0"
				. ' WHERE s.id = :id AND s.state = :rejected AND s.attempts = :attempts')
			->setParameters([
				'pending' => SaleState::Pending->value,
				'now' => SaleEntity::toStorage($now),
				'id' => $sale->id,
				'rejected' => SaleState::Rejected->value,
				'attempts' => $sale->attempts,
			])
			->execute();
		$entity = $this->entityManager->find($this->saleClass, $sale->id);
		if ($entity !== null) {
			$this->entityManager->refresh($entity); // the bulk update bypassed the entity
		}

		if ($requeued !== 1 || $entity === null) {
			return false;
		}

		$current = $entity->toQueuedSale();
		$sale->state = $current->state;
		$sale->nextAttemptAt = $current->nextAttemptAt;
		$sale->uncertainAttempts = $current->uncertainAttempts;
		return true;
	}


	public function get(int $id): ?QueuedSale
	{
		return $this->entityManager->find($this->saleClass, $id)?->toQueuedSale();
	}


	/**
	 * Returns the entity behind a queued sale, e.g. to link it with other entities of the application.
	 */
	public function getEntity(int $id): ?SaleEntity
	{
		return $this->entityManager->find($this->saleClass, $id);
	}


	public function findByReference(string $reference): array
	{
		return $this->toQueuedSales($this->entityManager->getRepository($this->saleClass)->findBy(['reference' => $reference], ['id' => 'ASC']));
	}


	public function findByState(SaleState $state, int $limit = 100): array
	{
		return $this->toQueuedSales($this->entityManager->getRepository($this->saleClass)->findBy(['state' => $state->value], ['id' => 'ASC'], $limit));
	}


	public function claimNext(\DateTimeImmutable $now, \DateTimeImmutable $lockUntil): ?QueuedSale
	{
		$params = ['state' => SaleState::Pending->value, 'now' => SaleEntity::toStorage($now)];
		for ($i = 0; $i < 20; $i++) { // another dispatcher may snatch the candidate; then take the next one
			$candidates = $this->entityManager
				->createQuery("SELECT s FROM {$this->saleClass} s WHERE s.state = :state AND s.nextAttemptAt <= :now ORDER BY s.nextAttemptAt, s.id")
				->setParameters($params)
				->setMaxResults(1)
				->getResult();
			$candidate = $candidates[0] ?? null;
			if (!$candidate instanceof SaleEntity) {
				return null;
			}

			$claimed = $this->entityManager
				->createQuery("UPDATE {$this->saleClass} s SET s.nextAttemptAt = :until WHERE s.id = :id AND s.state = :state AND s.nextAttemptAt <= :now")
				->setParameters($params + ['until' => SaleEntity::toStorage($lockUntil), 'id' => $candidate->getId()])
				->execute();
			$this->entityManager->refresh($candidate); // the bulk update bypassed the entity
			if ($claimed === 1) {
				return $candidate->toQueuedSale();
			}
		}

		return null;
	}


	public function addAttempt(Attempt $attempt): void
	{
		$entity = new ($this->attemptClass);
		$entity->apply($attempt);
		$this->entityManager->persist($entity);
		$this->entityManager->flush();
	}


	/**
	 * Returns the audit trail of a sale, oldest attempt first.
	 * @return list<Attempt>
	 */
	public function getAttempts(int $saleId): array
	{
		$entities = $this->entityManager->getRepository($this->attemptClass)->findBy(['saleId' => $saleId], ['id' => 'ASC']);
		return array_values(array_map(fn(AttemptEntity $entity): Attempt => $entity->toAttempt(), $entities));
	}


	public function countByState(): array
	{
		$counts = [];
		foreach (SaleState::cases() as $state) {
			$counts[$state->value] = 0;
		}

		$rows = $this->entityManager
			->createQuery("SELECT s.state AS state, COUNT(s.id) AS total FROM {$this->saleClass} s GROUP BY s.state")
			->getArrayResult();
		foreach ($rows as $row) {
			$counts[(string) $row['state']] = (int) $row['total'];
		}

		return $counts;
	}


	public function countOverdue(\DateTimeImmutable $now): int
	{
		return (int) $this->entityManager
			->createQuery("SELECT COUNT(s.id) FROM {$this->saleClass} s WHERE s.state <> :state AND s.deadlineAt < :now")
			->setParameters(['state' => SaleState::Confirmed->value, 'now' => SaleEntity::toStorage($now)])
			->getSingleScalarResult();
	}


	public function purgeAttemptXml(\DateTimeImmutable $before): int
	{
		return (int) $this->entityManager
			->createQuery("UPDATE {$this->attemptClass} a SET a.requestXml = NULL, a.responseXml = NULL"
				. ' WHERE a.sentAt < :before AND (a.requestXml IS NOT NULL OR a.responseXml IS NOT NULL)')
			->setParameters(['before' => SaleEntity::toStorage($before)])
			->execute();
	}


	/**
	 * @param  array<SaleEntity>  $entities
	 * @return list<QueuedSale>
	 */
	private function toQueuedSales(array $entities): array
	{
		return array_values(array_map(fn(SaleEntity $entity): QueuedSale => $entity->toQueuedSale(), $entities));
	}
}
