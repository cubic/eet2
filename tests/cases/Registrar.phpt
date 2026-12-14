<?php

declare(strict_types=1);

use Eet2\ConfiguredClients;
use Eet2\Dispatcher;
use Eet2\Environment;
use Eet2\Queue\Attempt;
use Eet2\Queue\PdoStorage;
use Eet2\Queue\QueuedSale;
use Eet2\Queue\SaleState;
use Eet2\Registrar;
use Eet2\Transport\HttpResponse;
use Eet2\TransportException;
use Tester\Assert;

require __DIR__ . '/../bootstrap.php';
require __DIR__ . '/../helpers.php';


/**
 * @return array{Registrar, PdoStorage, ScriptedTransport, TestClock}
 */
function createRegistrar(HttpResponse|TransportException ...$results): array
{
	$transport = new ScriptedTransport(...$results);
	$clients = new ConfiguredClients(
		['default' => ['certificate' => FIXTURES_DIR . '/CA_EET-Playground-CZ00000019.p12', 'password' => PLAYGROUND_P12_PASSWORD]],
		Environment::Playground,
		$transport,
	);
	$storage = createStorage();
	$clock = new TestClock;
	return [new Registrar($clients, $storage, clock: $clock->toClosure()), $storage, $transport, $clock];
}


test('confirms a sale at the first attempt', function () {
	[$registrar, $storage, $transport] = createRegistrar(confirmationResponse(warnings: '<tns:Varovani kod_varov="6">Chybny format id_jednotky</tns:Varovani>'));
	$events = [];
	$registrar->onConfirmed[] = function (QueuedSale $sale) use (&$events) {
		$events[] = "confirmed {$sale->pok}";
	};
	$registrar->onQueued[] = function () use (&$events) {
		$events[] = 'queued';
	};

	$queued = $registrar->register(createSale(), 'receipt-1');

	Assert::true($queued->isConfirmed());
	Assert::same('987a6be5-6af5-44f3-b4fc-987654321000-ff', $queued->pok);
	Assert::true($queued->test);
	Assert::same('CZ00000019', $queued->sale->eic);
	Assert::same(1, $queued->attempts);
	Assert::null($queued->nextAttemptAt);
	Assert::same([['code' => 6, 'message' => 'Chybny format id_jednotky']], $queued->warnings);
	Assert::same(['confirmed 987a6be5-6af5-44f3-b4fc-987654321000-ff'], $events);
	Assert::match('%A%prvni_zaslani="true"%A%', $transport->bodies[0]);

	$stored = $storage->findByReference('receipt-1')[0];
	Assert::true($stored->isConfirmed());
	Assert::same($queued->pok, $stored->pok);
	Assert::same('2027-01-07 22:01:05', $stored->confirmedAt->format('Y-m-d H:i:s'));

	$attempt = $storage->getAttempts($queued->id)[0];
	Assert::same(Attempt::Confirmed, $attempt->result);
	Assert::same($transport->bodies[0], $attempt->requestXml);
	Assert::match('%A%Potvrzeni%A%', $attempt->responseXml);
	Assert::match('tx-%h%', $attempt->transactionId);
});


test('keeps the sale pending after an outage and the dispatcher finishes it with identical data', function () {
	[$registrar, $storage, $transport, $clock] = createRegistrar(
		new TransportException('timed out', timeout: true),
		rejectionResponse(-1, 'Docasna technicka chyba'),
		confirmationResponse(),
	);
	$queuedEvents = 0;
	$registrar->onQueued[] = function () use (&$queuedEvents) {
		$queuedEvents++;
	};

	$queued = $registrar->register(createSale());
	Assert::true($queued->isPending());
	Assert::same('timed out', $queued->lastError);
	Assert::same('2027-01-07 22:02:10', $queued->nextAttemptAt->format('Y-m-d H:i:s')); // +60 s
	Assert::same(1, $queuedEvents);

	$dispatcher = new Dispatcher($registrar);
	Assert::same(0, $dispatcher->run()->getTotal()); // not due yet

	$clock->advance('+61 seconds');
	$result = $dispatcher->run();
	Assert::same([0, 0, 1], [$result->confirmed, $result->rejected, $result->postponed]);
	$stored = $storage->get($queued->id);
	Assert::same(-1, $stored->lastErrorCode);
	Assert::same(2, $stored->attempts);
	Assert::same('2027-01-07 22:04:11', $stored->nextAttemptAt->format('Y-m-d H:i:s')); // +120 s

	$clock->advance('+3 minutes');
	Assert::same(1, $dispatcher->run()->confirmed);
	$stored = $storage->get($queued->id);
	Assert::true($stored->isConfirmed());
	Assert::null($stored->lastError);
	Assert::same(3, $stored->attempts);
	Assert::same(1, $queuedEvents);

	// repeated messages carry the same sale data and are marked as repeated
	$data = fn(string $xml) => preg_match('~<[\w:]*Data [^>]+>~', $xml, $m) ? $m[0] : null;
	Assert::notNull($data($transport->bodies[0]));
	Assert::same($data($transport->bodies[0]), $data($transport->bodies[2]));
	Assert::match('%A%prvni_zaslani="true"%A%', $transport->bodies[0]);
	Assert::match('%A%prvni_zaslani="false"%A%', $transport->bodies[1]);
	Assert::match('%A%prvni_zaslani="false"%A%', $transport->bodies[2]);
	Assert::same([Attempt::Failed, Attempt::Rejected, Attempt::Confirmed], array_map(fn($a) => $a->result, $storage->getAttempts($queued->id)));
});


test('rejects permanently on a data error and allows requeueing', function () {
	[$registrar, $storage, , $clock] = createRegistrar(rejectionResponse(3, 'XML zprava nevyhovela kontrole XML schematu'), confirmationResponse());
	$rejected = [];
	$registrar->onRejected[] = function (QueuedSale $sale) use (&$rejected) {
		$rejected[] = $sale->lastErrorCode;
	};

	$queued = $registrar->register(createSale());
	Assert::true($queued->isRejected());
	Assert::same(3, $queued->lastErrorCode);
	Assert::null($queued->nextAttemptAt);
	Assert::same([3], $rejected);

	$clock->advance('+1 day');
	Assert::same(0, (new Dispatcher($registrar))->run()->getTotal());

	$registrar->requeue($queued);
	Assert::same(1, (new Dispatcher($registrar))->run()->confirmed);
	Assert::true($storage->get($queued->id)->isConfirmed());
});


test('gives up on ambiguous errors after the limit', function () {
	[$registrar, $storage, , $clock] = createRegistrar(rejectionResponse(8, 'Nezpracovano'));
	$queued = $registrar->register(createSale());
	Assert::true($queued->isPending());
	$dispatcher = new Dispatcher($registrar);
	$clock->advance('+1 hour');
	Assert::same(1, $dispatcher->run()->postponed);
	$clock->advance('+1 hour');
	Assert::same(1, $dispatcher->run()->rejected);
	Assert::same(SaleState::Rejected, $storage->get($queued->id)->state);
});


test('never gives up on outages, caps the delay and reports the missed deadline', function () {
	[$registrar, $storage, , $clock] = createRegistrar(new TransportException('connection refused'));
	$overdue = 0;
	$registrar->onOverdue[] = function () use (&$overdue) {
		$overdue++;
	};
	$queued = $registrar->register(createSale());
	$dispatcher = new Dispatcher($registrar);
	for ($i = 0; $i < 10; $i++) {
		$clock->advance('+31 minutes');
		Assert::same(1, $dispatcher->run()->postponed);
	}

	$stored = $storage->get($queued->id);
	Assert::true($stored->isPending());
	Assert::same(11, $stored->attempts);
	Assert::same(1800, $stored->nextAttemptAt->getTimestamp() - $clock->now->getTimestamp());
	Assert::same(0, $overdue);

	$clock->advance('+2 days');
	$dispatcher->run();
	Assert::same(1, $overdue);
	Assert::same(1, $storage->countOverdue($clock->now));
});


test('the dispatcher stops during an outage and respects the limit', function () {
	[$registrar, $storage, $transport, $clock] = createRegistrar(new TransportException('connection refused'));
	$queueOnly = new Registrar(
		new ConfiguredClients(['default' => FIXTURES_DIR . '/x.p12']),
		$storage,
		queueOnly: true,
		clock: $clock->toClosure(),
	);
	for ($i = 1; $i <= 6; $i++) {
		$queued = $queueOnly->register(createSale(['sequenceNumber' => "N$i", 'eic' => 'CZ00000019']));
		Assert::true($queued->isPending());
		Assert::same(0, $queued->attempts);
	}

	Assert::count(0, $transport->bodies);
	Assert::same(3, (new Dispatcher($registrar))->run()->postponed); // three failures in a row end the run
	Assert::same(2, (new Dispatcher($registrar, maxConsecutiveFailures: 10))->run(limit: 2)->postponed);
	Assert::same(1, (new Dispatcher($registrar, maxConsecutiveFailures: 10))->run()->postponed);
	Assert::same(0, (new Dispatcher($registrar))->run(timeBudget: 0.0)->getTotal());
});


test('stores the sale even when the certificate is missing', function () {
	$storage = createStorage();
	$registrar = new Registrar(new ConfiguredClients(['default' => FIXTURES_DIR . '/missing.p12']), $storage);
	$queued = $registrar->register(createSale(), 'receipt-9');
	Assert::true($queued->isPending());
	Assert::null($queued->sale->eic);
	Assert::match("Failed to read certificate file '%a%missing.p12'.", $queued->lastError);
	Assert::count(1, $storage->findByReference('receipt-9'));

	Assert::exception(fn() => $registrar->register(createSale(), profile: 'unknown'), Eet2\InvalidArgumentException::class, "EET profile 'unknown' is not configured.");
});


test('does not confirm a sale whose confirmation cannot be verified', function () {
	$transport = new ScriptedTransport(confirmationResponse());
	$clients = new ConfiguredClients(
		['default' => ['certificate' => FIXTURES_DIR . '/CA_EET-Playground-CZ00000019.p12', 'password' => PLAYGROUND_P12_PASSWORD]],
		Environment::Production,
		$transport,
	);
	$storage = createStorage();
	$clock = new TestClock;
	$registrar = new Registrar($clients, $storage, clock: $clock->toClosure());
	$confirmed = 0;
	$registrar->onConfirmed[] = function () use (&$confirmed) {
		$confirmed++;
	};

	$queued = $registrar->register(createSale());
	Assert::true($queued->isPending());
	Assert::null($queued->pok);
	Assert::null($queued->confirmedAt);
	Assert::same('Confirmation not verified (POK 987a6be5-6af5-44f3-b4fc-987654321000-ff): The confirmation is not signed.', $queued->lastError);
	Assert::same(1, $queued->uncertainAttempts);
	$attempts = $storage->getAttempts($queued->id);
	Assert::same(Attempt::Failed, $attempts[0]->result);
	Assert::contains('987a6be5-6af5-44f3-b4fc-987654321000-ff', (string) $attempts[0]->responseXml); // kept for diagnostics

	// it is sent again and after the limit it asks for attention instead of pretending success
	$dispatcher = new Dispatcher($registrar);
	$clock->advance('+1 hour');
	Assert::same(1, $dispatcher->run()->postponed);
	$clock->advance('+1 hour');
	Assert::same(1, $dispatcher->run()->rejected);
	Assert::same(0, $confirmed);
	Assert::null($storage->get($queued->id)->pok);
	Assert::match('%A%prvni_zaslani="false"%A%', $transport->bodies[2]);
});


test('does not count outages into the limit of uncertain replies', function () {
	$timeout = new TransportException('timed out', timeout: true);
	[$registrar, $storage, , $clock] = createRegistrar($timeout, $timeout, $timeout, rejectionResponse(8, 'Nezpracovano'), rejectionResponse(8, 'Nezpracovano'), confirmationResponse());
	$queued = $registrar->register(createSale());
	$dispatcher = new Dispatcher($registrar);
	foreach ([0, 0, 1, 2] as $uncertain) { // two more outages, then two uncertain replies
		$clock->advance('+1 hour');
		Assert::same(1, $dispatcher->run()->postponed);
		Assert::same($uncertain, $storage->get($queued->id)->uncertainAttempts);
	}

	$clock->advance('+1 hour');
	Assert::same(1, $dispatcher->run()->confirmed);
	Assert::same(6, $storage->get($queued->id)->attempts);
});


test('requeueing keeps the number of attempts and clears the uncertain replies', function () {
	[$registrar, $storage, $transport, $clock] = createRegistrar(rejectionResponse(8), rejectionResponse(8), rejectionResponse(8), confirmationResponse());
	$queued = $registrar->register(createSale());
	$dispatcher = new Dispatcher($registrar);
	$clock->advance('+1 hour');
	$dispatcher->run();
	$clock->advance('+1 hour');
	Assert::same(1, $dispatcher->run()->rejected);

	$requeued = $registrar->requeue($storage->get($queued->id));
	Assert::same(3, $requeued->attempts);
	Assert::same(0, $requeued->uncertainAttempts);
	Assert::same(1, $dispatcher->run()->confirmed);
	Assert::match('%A%prvni_zaslani="false"%A%', $transport->bodies[3]);
});


test('marks the message as repeated when the previous process died before saving the outcome', function () {
	[$registrar, $storage, $transport, $clock] = createRegistrar(confirmationResponse());
	$now = $clock->now;
	$queued = $storage->add('default', createSale(), 'crash', $now, $now);
	Assert::true($storage->beginAttempt($queued, $now, $now->modify('+5 minutes'))); // sent, then the process was killed

	Assert::same(0, (new Dispatcher($registrar))->run()->getTotal()); // still locked
	$clock->advance('+6 minutes');
	Assert::same(1, (new Dispatcher($registrar))->run()->confirmed);
	Assert::match('%A%prvni_zaslani="false"%A%', $transport->bodies[0]);
	Assert::same(2, $storage->get($queued->id)->attempts);
});


test('does not send a sale another process has taken over', function () {
	[$registrar, $storage, $transport, $clock] = createRegistrar(confirmationResponse());
	$now = $clock->now;
	$queued = $storage->add('default', createSale(), null, $now, $now);
	$stale = $storage->get($queued->id);
	$storage->beginAttempt($queued, $now, $now->modify('+5 minutes'));

	$result = $registrar->attempt($stale);
	Assert::count(0, $transport->bodies);
	Assert::true($result->isPending());
	Assert::same(1, $result->attempts);
});


test('requeueing a stale copy does not reopen a confirmed sale', function () {
	[$registrar, $storage, , $clock] = createRegistrar(rejectionResponse(3, 'Chyba'), confirmationResponse());
	$queued = $registrar->register(createSale());
	$stale = $storage->get($queued->id);

	$registrar->requeue($queued);
	Assert::same(1, (new Dispatcher($registrar))->run()->confirmed);

	$result = $registrar->requeue($stale);
	Assert::true($result->isConfirmed());
	Assert::notNull($storage->get($queued->id)->pok);
	Assert::same(0, (new Dispatcher($registrar))->run()->getTotal());
});


test('the audit trail keeps the request and the duration of failed exchanges', function () {
	[$registrar, $storage] = createRegistrar(new TransportException('timed out', timeout: true), new HttpResponse(200, ['x-global-transaction-id' => 'tx9'], '<html>oops'));
	$queued = $registrar->register(createSale());
	$registrar->attempt($storage->get($queued->id));
	[$outage, $garbage] = $storage->getAttempts($queued->id);
	Assert::contains('porad_cis=', (string) $outage->requestXml);
	Assert::null($outage->responseXml);
	Assert::null($outage->httpStatus);
	Assert::notNull($outage->duration);
	Assert::contains('porad_cis=', (string) $garbage->requestXml);
	Assert::same('<html>oops', $garbage->responseXml);
	Assert::same(200, $garbage->httpStatus);
	Assert::same('tx9', $garbage->transactionId);
});
