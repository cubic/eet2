<?php

declare(strict_types=1);

namespace Eet2\Queue;

use Eet2\Sale;


/**
 * Persistent storage of sales to be registered and of the audit trail of all attempts.
 */
interface SaleStorage
{
	/**
	 * Stores a new pending sale.
	 * @param  \DateTimeImmutable  $nextAttemptAt  the dispatcher leaves the sale alone until then
	 */
	function add(
		string $profile,
		Sale $sale,
		?string $reference,
		\DateTimeImmutable $now,
		\DateTimeImmutable $nextAttemptAt,
	): QueuedSale;

	/**
	 * Saves the whole stored sale without any guard against concurrent writers; the registration itself
	 * goes through beginAttempt(), saveOutcome() and requeue().
	 */
	function update(QueuedSale $sale): void;

	function get(int $id): ?QueuedSale;

	/**
	 * Returns sales stored with the given application reference, oldest first.
	 * @return list<QueuedSale>
	 */
	function findByReference(string $reference): array;

	/**
	 * Returns sales in the given state, oldest first.
	 * @return list<QueuedSale>
	 */
	function findByState(SaleState $state, int $limit = 100): array;

	/**
	 * Picks the pending sale that is due the longest and atomically postpones its next attempt to $lockUntil,
	 * so that concurrent dispatchers never process the same sale. Returns null when nothing is due.
	 */
	function claimNext(\DateTimeImmutable $now, \DateTimeImmutable $lockUntil): ?QueuedSale;

	/**
	 * Durably records that an attempt to send the sale is starting, before anything goes to the network:
	 * increases the number of attempts, marks the sale pending and hides it from dispatchers until $lockUntil.
	 * Succeeds only when the stored sale is not confirmed and still has $sale->attempts attempts; the object
	 * is updated accordingly. Returns false when another process got ahead.
	 */
	function beginAttempt(QueuedSale $sale, \DateTimeImmutable $now, \DateTimeImmutable $lockUntil): bool;

	/**
	 * Saves the outcome of an attempt together with its audit record in one transaction. The sale is written
	 * only when the stored one is not confirmed and either the outcome is a confirmation or no newer attempt
	 * has started meanwhile; the audit record is written always. Returns whether the sale was written.
	 */
	function saveOutcome(QueuedSale $sale, Attempt $attempt): bool;

	/**
	 * Returns a rejected sale to the queue: makes it pending and due at $now and clears the number of uncertain
	 * replies. Succeeds only when the stored sale is still rejected and has $sale->attempts attempts; the object
	 * is updated accordingly. Returns false when another process changed the sale meanwhile.
	 */
	function requeue(QueuedSale $sale, \DateTimeImmutable $now): bool;

	function addAttempt(Attempt $attempt): void;
	/**
	 * Returns numbers of sales by state.
	 * @return array<string, int>  indexed by SaleState values
	 */
	function countByState(): array;

	/**
	 * Returns the number of unconfirmed sales whose 48-hour deadline has passed.
	 */
	function countOverdue(\DateTimeImmutable $now): int;

	/**
	 * Removes request and response XML of attempts older than the given moment. Returns the number of trimmed records.
	 */
	function purgeAttemptXml(\DateTimeImmutable $before): int;
}
