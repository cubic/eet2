<?php

declare(strict_types=1);

use Eet2\Amount;
use Eet2\Queue\Attempt;
use Eet2\Queue\PdoStorage;
use Eet2\Queue\SaleState;
use Tester\Assert;

require __DIR__ . '/../bootstrap.php';
require __DIR__ . '/../helpers.php';


test('stores a sale and restores it identically', function () {
	$storage = createStorage();
	$now = new DateTimeImmutable('2027-01-07 22:01:10.123456', new DateTimeZone('Europe/Prague'));
	$sale = createSale([
		'eic' => 'CZ00000019',
		'delegatingEic' => 'CZ8551015704',
		'multipleTaxpayers' => true,
		'prepaidAmount' => Amount::fromString('100.00'),
		'redeemedAmount' => Amount::fromString('-0.50'),
	]);
	$added = $storage->add('default', $sale, 'order-15', $now, $now->modify('+5 minutes'));
	Assert::same(1, $added->id);
	Assert::true($added->isPending());

	$loaded = $storage->get($added->id);
	Assert::same($sale->getUniqueKey(), $loaded->sale->getUniqueKey());
	Assert::same($sale->toAttributes(), $loaded->sale->toAttributes());
	Assert::same('default', $loaded->profile);
	Assert::same('order-15', $loaded->reference);
	Assert::same('2027-01-07 22:01:10', $loaded->createdAt->format('Y-m-d H:i:s'));
	Assert::same('2027-01-07 22:06:10', $loaded->nextAttemptAt->format('Y-m-d H:i:s'));
	Assert::same('2027-01-09 22:01:00', $loaded->getDeadline()->format('Y-m-d H:i:s'));
	Assert::null($storage->get(99));
	Assert::count(1, $storage->findByReference('order-15'));
	Assert::same([], $storage->findByReference('other'));
});


test('saves the progress', function () {
	$storage = createStorage();
	$now = new DateTimeImmutable('2027-01-07 22:01:10');
	$queued = $storage->add('default', createSale(['eic' => 'CZ00000019']), null, $now, $now);
	$queued->state = SaleState::Confirmed;
	$queued->attempts = 2;
	$queued->pok = '987a6be5-6af5-44f3-b4fc-987654321000-ff';
	$queued->test = true;
	$queued->confirmedAt = $now;
	$queued->nextAttemptAt = null;
	$queued->warnings = [['code' => 1, 'message' => 'EIC nesouhlasi']];
	$queued->lastError = str_repeat('ž', 600);
	$storage->update($queued);

	$loaded = $storage->get($queued->id);
	Assert::true($loaded->isConfirmed());
	Assert::same(2, $loaded->attempts);
	Assert::same($queued->pok, $loaded->pok);
	Assert::true($loaded->test);
	Assert::null($loaded->nextAttemptAt);
	Assert::same($queued->warnings, $loaded->warnings);
	Assert::same(500, mb_strlen($loaded->lastError));
	Assert::same(['pending' => 0, 'confirmed' => 1, 'rejected' => 0], $storage->countByState());
	Assert::count(1, $storage->findByState(SaleState::Confirmed));
});


test('claims due sales one by one and only once', function () {
	$storage = createStorage();
	$now = new DateTimeImmutable('2027-01-07 22:01:10');
	$later = $storage->add('default', createSale(['eic' => 'CZ00000019', 'sequenceNumber' => 'B']), null, $now, $now->modify('+10 seconds'));
	$sooner = $storage->add('default', createSale(['eic' => 'CZ00000019', 'sequenceNumber' => 'A']), null, $now, $now);
	$future = $storage->add('default', createSale(['eic' => 'CZ00000019', 'sequenceNumber' => 'C']), null, $now, $now->modify('+1 hour'));

	$at = $now->modify('+1 minute');
	$lock = $at->modify('+5 minutes');
	Assert::same($sooner->id, $storage->claimNext($at, $lock)->id);
	$claimed = $storage->claimNext($at, $lock);
	Assert::same($later->id, $claimed->id);
	Assert::equal($lock, $claimed->nextAttemptAt);
	Assert::null($storage->claimNext($at, $lock));

	// the lock expires; rejected sales are never claimed
	$future->state = SaleState::Rejected;
	$storage->update($future);
	$at = $now->modify('+2 hours');
	Assert::same($later->id, $storage->claimNext($at, $at->modify('+5 minutes'))->id);
	Assert::same($sooner->id, $storage->claimNext($at, $at->modify('+5 minutes'))->id);
	Assert::null($storage->claimNext($at, $at->modify('+5 minutes')));
});


test('counts overdue sales', function () {
	$storage = createStorage();
	$now = new DateTimeImmutable('2027-01-07 22:01:10', new DateTimeZone('Europe/Prague'));
	$queued = $storage->add('default', createSale(['eic' => 'CZ00000019']), null, $now, $now);
	Assert::same(0, $storage->countOverdue($now->modify('+47 hours')));
	Assert::same(1, $storage->countOverdue($now->modify('+49 hours')));
	$queued->state = SaleState::Confirmed;
	$storage->update($queued);
	Assert::same(0, $storage->countOverdue($now->modify('+49 hours')));
});


test('keeps the audit trail and trims old XML', function () {
	$storage = createStorage();
	$now = new DateTimeImmutable('2027-01-07 22:01:10');
	$queued = $storage->add('default', createSale(['eic' => 'CZ00000019']), null, $now, $now);
	$storage->addAttempt(new Attempt($queued->id, 'uuid-1', $now, true, Attempt::Failed, message: 'timed out'));
	$storage->addAttempt(new Attempt($queued->id, 'uuid-2', $now->modify('+1 day'), false, Attempt::Confirmed, null, null, 'tx1', 200, 0.153, '<req/>', '<res/>'));

	$attempts = $storage->getAttempts($queued->id);
	Assert::count(2, $attempts);
	Assert::same('timed out', $attempts[0]->message);
	Assert::true($attempts[0]->firstAttempt);
	Assert::same('<req/>', $attempts[1]->requestXml);
	Assert::same(0.153, $attempts[1]->duration);
	Assert::same(200, $attempts[1]->httpStatus);

	Assert::same(0, $storage->purgeAttemptXml($now));
	Assert::same(1, $storage->purgeAttemptXml($now->modify('+2 days')));
	Assert::null($storage->getAttempts($queued->id)[1]->requestXml);
});


test('uses custom table names', function () {
	$pdo = new PDO('sqlite::memory:');
	$storage = new PdoStorage($pdo, 'shop_eet_sale', 'shop_eet_attempt');
	$storage->createTables();
	$now = new DateTimeImmutable;
	$storage->add('default', createSale(['eic' => 'CZ00000019']), null, $now, $now);
	Assert::same(1, (int) $pdo->query('SELECT COUNT(*) FROM shop_eet_sale')->fetchColumn());
	Assert::exception(fn() => new PdoStorage($pdo, 'eet sale'), Eet2\InvalidArgumentException::class, "Invalid table name 'eet sale'.");
});


test('guards the sale against concurrent processes and keeps the whole audit trail', function () {
	$storage = createStorage();
	assertConcurrencyGuards($storage);
	Assert::same(['uuid-b', 'uuid-a'], array_map(fn($a) => $a->uuid, $storage->getAttempts(1)));
	Assert::same(['uuid-c', 'uuid-d', 'uuid-e'], array_map(fn($a) => $a->uuid, $storage->getAttempts(2)));
});


test('stores the number of uncertain replies', function () {
	$storage = createStorage();
	$now = new DateTimeImmutable('2027-01-07 22:01:10');
	$queued = $storage->add('default', createSale(), null, $now, $now);
	$queued->uncertainAttempts = 2;
	$storage->update($queued);
	Assert::same(2, $storage->get($queued->id)->uncertainAttempts);
});


test('counts the 48-hour deadline in elapsed time across daylight-saving changes', function () {
	$storage = createStorage();
	foreach (['2027-03-27 12:00:00' => '2027-03-29 13:00:00', '2027-10-30 12:00:00' => '2027-11-01 11:00:00', '2027-01-07 12:00:00' => '2027-01-09 12:00:00'] as $from => $deadline) {
		$time = new DateTimeImmutable($from, new DateTimeZone('Europe/Prague'));
		$queued = $storage->add('default', createSale(['dateTime' => $time]), null, $time, $time);
		Assert::same($deadline, $storage->get($queued->id)->getDeadline()->format('Y-m-d H:i:s'));
		Assert::same(48 * 3600, $queued->getDeadline()->getTimestamp() - $time->getTimestamp());
	}
});


test('keeps the outcome atomic inside a transaction of the application', function () {
	$pdo = new PDO('sqlite::memory:');
	$pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
	$storage = new PdoStorage($pdo);
	$storage->createTables();
	$now = new DateTimeImmutable('2027-01-07 22:01:10');
	$queued = $storage->add('default', createSale(), null, $now, $now);
	$storage->beginAttempt($queued, $now, $now->modify('+5 minutes'));

	$pdo->beginTransaction();
	$pdo->exec('DROP TABLE eet_attempt'); // makes the audit record fail
	$queued->state = SaleState::Confirmed;
	$queued->pok = '987a6be5-6af5-44f3-b4fc-987654321000-01';
	Assert::exception(fn() => $storage->saveOutcome($queued, new Attempt($queued->id, 'uuid-1', $now, true, Attempt::Confirmed)), PDOException::class);
	Assert::true($pdo->inTransaction()); // the outer transaction is left to the application
	$pdo->commit();
	Assert::true($storage->get($queued->id)->isPending()); // the confirmation was not half-saved
	Assert::null($storage->get($queued->id)->pok);
});
