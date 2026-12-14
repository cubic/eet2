<?php

declare(strict_types=1);

use Eet2\Transport\HttpResponse;
use Eet2\Transport\Transport;
use Eet2\TransportException;


/** Transport replaying prepared results; the last one is repeated. */
final class ScriptedTransport implements Transport
{
	/** placeholder UUID in prepared replies */
	public const Uuid = '03965780-6457-4842-bd80-5f9195c0b8c8';

	/** @var list<string> */
	public array $bodies = [];

	/** @var list<HttpResponse|TransportException> */
	private array $results;


	public function __construct(HttpResponse|TransportException ...$results)
	{
		$this->results = array_values($results);
	}


	public function post(string $url, string $body, array $headers): HttpResponse
	{
		$this->bodies[] = $body;
		$result = count($this->results) > 1 ? array_shift($this->results) : $this->results[0];
		if ($result instanceof TransportException) {
			throw $result;
		}

		// the server answers with the UUID of the request
		return preg_match('~uuid_zpravy="([^"]+)"~', $body, $m)
			? new HttpResponse($result->statusCode, $result->headers, str_replace(self::Uuid, $m[1], $result->body))
			: $result;
	}
}


function soapResponse(string $content): HttpResponse
{
	return new HttpResponse(200, ['x-global-transaction-id' => 'tx-' . md5($content)], '<?xml version="1.0" encoding="UTF-8"?>'
		. '<soapenv:Envelope xmlns:soapenv="http://schemas.xmlsoap.org/soap/envelope/"><soapenv:Body>'
		. '<tns:Odpoved xmlns:tns="http://fs.gov.cz/eet/schema/v4">' . $content . '</tns:Odpoved></soapenv:Body></soapenv:Envelope>');
}


function confirmationResponse(string $pok = '987a6be5-6af5-44f3-b4fc-987654321000-ff', string $warnings = ''): HttpResponse
{
	return soapResponse('<tns:Hlavicka uuid_zpravy="03965780-6457-4842-bd80-5f9195c0b8c8" dat_prij="2027-01-07T22:01:05+01:00"/>'
		. "<tns:Potvrzeni pok=\"$pok\" test=\"true\"/>$warnings");
}


function rejectionResponse(int $code, string $message = 'Chyba'): HttpResponse
{
	return soapResponse("<tns:Hlavicka dat_odmit=\"2027-01-07T22:01:05+01:00\"/><tns:Chyba kod=\"$code\" test=\"true\">$message</tns:Chyba>");
}


function createStorage(): Eet2\Queue\PdoStorage
{
	$pdo = new PDO('sqlite::memory:');
	$pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
	$storage = new Eet2\Queue\PdoStorage($pdo);
	$storage->createTables();
	return $storage;
}


/** Clock that can be moved forward. */
final class TestClock
{
	public DateTimeImmutable $now;


	public function __construct(string $now = '2027-01-07 22:01:10')
	{
		$this->now = new DateTimeImmutable($now, new DateTimeZone('Europe/Prague'));
	}


	public function advance(string $modifier): void
	{
		$this->now = $this->now->modify($modifier);
	}


	public function toClosure(): Closure
	{
		return fn() => $this->now;
	}
}


/**
 * Scenario shared by all storages: a process whose lock expired must not overwrite the result of its successor.
 */
function assertConcurrencyGuards(Eet2\Queue\SaleStorage $storage): void
{
	$attempt = fn(int $id, string $uuid, string $result) => new Eet2\Queue\Attempt($id, $uuid, new DateTimeImmutable('2027-01-07 22:02:00'), false, $result);
	$now = new DateTimeImmutable('2027-01-07 22:01:10', new DateTimeZone('Europe/Prague'));
	$lock = $now->modify('+5 minutes');

	// the start of an attempt is stored before anything is sent
	$queued = $storage->add('default', createSale(), 'guard-1', $now, $now);
	$first = $storage->get($queued->id);
	$second = $storage->get($queued->id);
	Tester\Assert::true($storage->beginAttempt($first, $now, $lock));
	Tester\Assert::same(1, $first->attempts);
	Tester\Assert::same(1, $storage->get($queued->id)->attempts);
	Tester\Assert::same('2027-01-07 22:01:10', $storage->get($queued->id)->firstSentAt->format('Y-m-d H:i:s'));
	Tester\Assert::same('2027-01-07 22:06:10', $storage->get($queued->id)->nextAttemptAt->format('Y-m-d H:i:s'));
	Tester\Assert::false($storage->beginAttempt($second, $now, $lock)); // stale copy

	// the lock of the first process expires and a second one takes the sale over and confirms it
	$second = $storage->get($queued->id);
	Tester\Assert::true($storage->beginAttempt($second, $now->modify('+10 minutes'), $lock->modify('+10 minutes')));
	Tester\Assert::same('2027-01-07 22:01:10', $storage->get($queued->id)->firstSentAt->format('Y-m-d H:i:s'));
	$second->state = Eet2\Queue\SaleState::Confirmed;
	$second->pok = '987a6be5-6af5-44f3-b4fc-987654321000-ff';
	$second->nextAttemptAt = null;
	Tester\Assert::true($storage->saveOutcome($second, $attempt($queued->id, 'uuid-b', Eet2\Queue\Attempt::Confirmed)));

	// the first process finishes late with a failure: only the audit record is kept
	$first->lastError = 'timed out';
	$first->nextAttemptAt = $now->modify('+1 hour');
	Tester\Assert::false($storage->saveOutcome($first, $attempt($queued->id, 'uuid-a', Eet2\Queue\Attempt::Failed)));
	$stored = $storage->get($queued->id);
	Tester\Assert::true($stored->isConfirmed());
	Tester\Assert::same('987a6be5-6af5-44f3-b4fc-987654321000-ff', $stored->pok);
	Tester\Assert::null($stored->lastError);
	Tester\Assert::false($storage->beginAttempt($stored, $now, $lock)); // a confirmed sale is never sent again

	// a late failure does not overwrite a newer attempt in progress, a late confirmation always wins
	$queued = $storage->add('default', createSale(), 'guard-2', $now, $now);
	$first = $storage->get($queued->id);
	$storage->beginAttempt($first, $now, $lock);
	$second = $storage->get($queued->id);
	$storage->beginAttempt($second, $now->modify('+10 minutes'), $lock->modify('+10 minutes'));
	$first->lastError = 'timed out';
	Tester\Assert::false($storage->saveOutcome($first, $attempt($queued->id, 'uuid-c', Eet2\Queue\Attempt::Failed)));
	Tester\Assert::null($storage->get($queued->id)->lastError);
	$first->lastError = null;
	$first->state = Eet2\Queue\SaleState::Confirmed;
	$first->pok = '11111111-6af5-44f3-b4fc-987654321000-ff';
	Tester\Assert::true($storage->saveOutcome($first, $attempt($queued->id, 'uuid-d', Eet2\Queue\Attempt::Confirmed)));
	$second->lastError = 'timed out';
	Tester\Assert::false($storage->saveOutcome($second, $attempt($queued->id, 'uuid-e', Eet2\Queue\Attempt::Failed)));
	Tester\Assert::same('11111111-6af5-44f3-b4fc-987654321000-ff', $storage->get($queued->id)->pok);

	// requeueing a stale copy must not reopen a sale that was confirmed meanwhile
	$queued = $storage->add('default', createSale(), 'guard-3', $now, $now);
	$storage->beginAttempt($queued, $now, $lock);
	$queued->state = Eet2\Queue\SaleState::Rejected;
	$queued->uncertainAttempts = 3;
	$queued->nextAttemptAt = null;
	$storage->saveOutcome($queued, $attempt($queued->id, 'uuid-f', Eet2\Queue\Attempt::Rejected));
	$first = $storage->get($queued->id);
	$second = $storage->get($queued->id);
	Tester\Assert::false($storage->requeue($storage->get(1), $now)); // confirmed
	Tester\Assert::true($storage->requeue($first, $now->modify('+1 day')));
	Tester\Assert::true($first->isPending());
	Tester\Assert::same(0, $storage->get($queued->id)->uncertainAttempts);
	Tester\Assert::same('2027-01-08 22:01:10', $storage->get($queued->id)->nextAttemptAt->format('Y-m-d H:i:s'));
	$storage->beginAttempt($first, $now->modify('+1 day'), $lock->modify('+1 day'));
	$first->state = Eet2\Queue\SaleState::Confirmed;
	$first->pok = '22222222-6af5-44f3-b4fc-987654321000-ff';
	$storage->saveOutcome($first, $attempt($queued->id, 'uuid-g', Eet2\Queue\Attempt::Confirmed));
	Tester\Assert::false($storage->requeue($second, $now->modify('+2 days')));
	Tester\Assert::true($storage->get($queued->id)->isConfirmed());
	Tester\Assert::same('22222222-6af5-44f3-b4fc-987654321000-ff', $storage->get($queued->id)->pok);

	// a late confirmation wins but keeps the newer number of attempts and time of the last one
	$queued = $storage->add('default', createSale(), 'guard-4', $now, $now);
	$first = $storage->get($queued->id);
	$storage->beginAttempt($first, $now, $lock);
	$second = $storage->get($queued->id);
	$storage->beginAttempt($second, $now->modify('+10 minutes'), $lock->modify('+10 minutes'));
	$first->state = Eet2\Queue\SaleState::Confirmed;
	$first->pok = '33333333-6af5-44f3-b4fc-987654321000-ff';
	Tester\Assert::true($storage->saveOutcome($first, $attempt($queued->id, 'uuid-h', Eet2\Queue\Attempt::Confirmed)));
	Tester\Assert::same(2, $storage->get($queued->id)->attempts);
	Tester\Assert::same('2027-01-07 22:11:10', $storage->get($queued->id)->lastAttemptAt->format('Y-m-d H:i:s'));

	// the lock holds through the hour repeated when daylight saving ends (02:58 CEST + 5 min = 02:03 CET)
	foreach ($storage->findByState(Eet2\Queue\SaleState::Pending) as $pending) {
		$pending->state = Eet2\Queue\SaleState::Rejected;
		$storage->update($pending);
	}

	$start = new DateTimeImmutable('2026-10-25T02:58:00+02:00');
	$queued = $storage->add('default', createSale(), 'guard-5', $start, $start);
	Tester\Assert::true($storage->beginAttempt($queued, $start, Eet2\DateTimeFormat::addSeconds($start, 300)));
	Tester\Assert::same('2026-10-25T02:03:00+01:00', Eet2\DateTimeFormat::format($storage->get($queued->id)->nextAttemptAt));
	Tester\Assert::null($storage->claimNext(Eet2\DateTimeFormat::addSeconds($start, 1), Eet2\DateTimeFormat::addSeconds($start, 301)));
	Tester\Assert::null($storage->claimNext(Eet2\DateTimeFormat::addSeconds($start, 299), Eet2\DateTimeFormat::addSeconds($start, 599)));
	Tester\Assert::same($queued->id, $storage->claimNext(Eet2\DateTimeFormat::addSeconds($start, 301), Eet2\DateTimeFormat::addSeconds($start, 601))?->id);
}
