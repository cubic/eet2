<?php

declare(strict_types=1);

use Doctrine\DBAL\DriverManager;
use Doctrine\ORM\EntityManager;
use Doctrine\ORM\Configuration;
use Doctrine\ORM\Mapping\Driver\AttributeDriver;
use Doctrine\ORM\Tools\SchemaTool;
use Eet2\Amount;
use Eet2\Bridges\Doctrine\DoctrineStorage;
use Eet2\ConfiguredClients;
use Eet2\Dispatcher;
use Eet2\Environment;
use Eet2\Queue\Attempt;
use Eet2\Queue\SaleState;
use Eet2\Registrar;
use Eet2\TransportException;
use Eet2Tests\Entity\TestEetAttempt;
use Eet2Tests\Entity\TestEetSale;
use Tester\Assert;

require __DIR__ . '/../bootstrap.php';
require __DIR__ . '/../helpers.php';

if (!class_exists(EntityManager::class)) {
	Tester\Environment::skip('Requires doctrine/orm.');
}

require __DIR__ . '/../fixtures/Entity/TestEetSale.php';
require __DIR__ . '/../fixtures/Entity/TestEetAttempt.php';


/**
 * @return array{DoctrineStorage, EntityManager}
 */
function createDoctrineStorage(): array
{
	$config = new Configuration; // built by hand: ORMSetup would require symfony/cache
	$config->setMetadataDriverImpl(new AttributeDriver([__DIR__ . '/../fixtures/Entity']));
	$config->setProxyDir(sys_get_temp_dir());
	$config->setProxyNamespace('Eet2Tests\\Proxy');
	if (PHP_VERSION_ID >= 80400) {
		$config->enableNativeLazyObjects(true);
	} else {
		$config->setAutoGenerateProxyClasses(true);
	}

	$entityManager = new EntityManager(DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true]), $config);
	(new SchemaTool($entityManager))->createSchema($entityManager->getMetadataFactory()->getAllMetadata());
	return [new DoctrineStorage($entityManager, TestEetSale::class, TestEetAttempt::class), $entityManager];
}


test('maps the inherited columns and indexes into the application tables', function () {
	[, $entityManager] = createDoctrineStorage();
	$schema = $entityManager->getConnection()->createSchemaManager();
	$columns = array_map(fn($column) => $column->getName(), $schema->listTableColumns('eet_sale'));
	Assert::contains('sequence_number', $columns);
	Assert::contains('next_attempt_at', $columns);
	Assert::contains('is_test', $columns);
	Assert::contains('note', $columns); // column added by the application entity
	Assert::count(3, $schema->listTableIndexes('eet_sale')); // primary + two inherited
	Assert::count(3, $schema->listTableIndexes('eet_attempt'));
});


test('stores a sale and restores it identically', function () {
	[$storage, $entityManager] = createDoctrineStorage();
	$now = new DateTimeImmutable('2027-01-07 21:01:10.123456', new DateTimeZone('UTC'));
	$sale = createSale([
		'eic' => 'CZ00000019',
		'delegatingEic' => 'CZ8551015704',
		'multipleTaxpayers' => true,
		'prepaidAmount' => Amount::fromString('100.00'),
		'redeemedAmount' => Amount::fromString('-0.50'),
		'totalAmount' => Amount::fromString('99999999.99'),
	]);
	$added = $storage->add('default', $sale, 'order-15', $now, $now->modify('+5 minutes'));
	Assert::same(1, $added->id);
	$entityManager->clear();

	$loaded = $storage->get($added->id);
	Assert::same($sale->getUniqueKey(), $loaded->sale->getUniqueKey());
	Assert::same($sale->toAttributes(), $loaded->sale->toAttributes());
	Assert::same('order-15', $loaded->reference);
	Assert::same('2027-01-07 22:01:10', $loaded->createdAt->format('Y-m-d H:i:s')); // local time
	Assert::same('2027-01-07 22:06:10', $loaded->nextAttemptAt->format('Y-m-d H:i:s'));
	Assert::null($storage->get(99));
	Assert::count(1, $storage->findByReference('order-15'));
	Assert::type(TestEetSale::class, $storage->getEntity($added->id));
	Assert::same('99999999.99', $storage->getEntity($added->id)->getTotalAmount()->format());

	$loaded->state = SaleState::Confirmed;
	$loaded->pok = '987a6be5-6af5-44f3-b4fc-987654321000-ff';
	$loaded->nextAttemptAt = null;
	$loaded->warnings = [['code' => 1, 'message' => 'EIC nesouhlasi']];
	$loaded->lastError = str_repeat('ž', 600);
	$storage->update($loaded);
	$entityManager->clear();

	$loaded = $storage->get($added->id);
	Assert::true($loaded->isConfirmed());
	Assert::same([['code' => 1, 'message' => 'EIC nesouhlasi']], $loaded->warnings);
	Assert::same(500, mb_strlen($loaded->lastError));
	Assert::same(['pending' => 0, 'confirmed' => 1, 'rejected' => 0], $storage->countByState());
	Assert::count(1, $storage->findByState(SaleState::Confirmed));
});


test('claims due sales only once and counts overdue ones', function () {
	[$storage] = createDoctrineStorage();
	$now = new DateTimeImmutable('2027-01-07 22:01:10', new DateTimeZone('Europe/Prague'));
	$later = $storage->add('default', createSale(['eic' => 'CZ00000019', 'sequenceNumber' => 'B']), null, $now, $now->modify('+10 seconds'));
	$sooner = $storage->add('default', createSale(['eic' => 'CZ00000019', 'sequenceNumber' => 'A']), null, $now, $now);
	$storage->add('default', createSale(['eic' => 'CZ00000019', 'sequenceNumber' => 'C']), null, $now, $now->modify('+1 hour'));

	$at = $now->modify('+1 minute')->setTimezone(new DateTimeZone('UTC')); // zone of the argument does not matter
	$lock = $at->modify('+5 minutes');
	Assert::same($sooner->id, $storage->claimNext($at, $lock)->id);
	$claimed = $storage->claimNext($at, $lock);
	Assert::same($later->id, $claimed->id);
	Assert::same($lock->getTimestamp(), $claimed->nextAttemptAt->getTimestamp());
	Assert::null($storage->claimNext($at, $lock));
	Assert::same($later->id, $storage->claimNext($lock, $lock->modify('+5 minutes'))->id);

	Assert::same(0, $storage->countOverdue($now->modify('+47 hours')));
	Assert::same(3, $storage->countOverdue($now->modify('+49 hours')));
});


test('keeps the audit trail and trims old XML', function () {
	[$storage, $entityManager] = createDoctrineStorage();
	$now = new DateTimeImmutable('2027-01-07 22:01:10');
	$queued = $storage->add('default', createSale(['eic' => 'CZ00000019']), null, $now, $now);
	$storage->addAttempt(new Attempt($queued->id, 'uuid-1', $now, true, Attempt::Failed, message: 'timed out'));
	$storage->addAttempt(new Attempt($queued->id, 'uuid-2', $now->modify('+1 day'), false, Attempt::Confirmed, null, null, 'tx1', 200, 0.153, '<req/>', '<res/>'));
	$entityManager->clear();

	$attempts = $storage->getAttempts($queued->id);
	Assert::count(2, $attempts);
	Assert::same('timed out', $attempts[0]->message);
	Assert::same('<req/>', $attempts[1]->requestXml);
	Assert::same(0.153, $attempts[1]->duration);
	Assert::same(0, $storage->purgeAttemptXml($now));
	Assert::same(1, $storage->purgeAttemptXml($now->modify('+2 days')));
	$entityManager->clear();
	Assert::null($storage->getAttempts($queued->id)[1]->requestXml);
});


test('works with the registrar and the dispatcher', function () {
	[$storage, $entityManager] = createDoctrineStorage();
	$transport = new ScriptedTransport(new TransportException('timed out', timeout: true), confirmationResponse());
	$clients = new ConfiguredClients(
		['default' => ['certificate' => FIXTURES_DIR . '/CA_EET-Playground-CZ00000019.p12', 'password' => PLAYGROUND_P12_PASSWORD]],
		Environment::Playground,
		$transport,
	);
	$clock = new TestClock;
	$registrar = new Registrar($clients, $storage, clock: $clock->toClosure());

	$queued = $registrar->register(createSale(), 'receipt-1');
	Assert::true($queued->isPending());
	Assert::same(0, (new Dispatcher($registrar))->run()->getTotal());

	$clock->advance('+2 minutes');
	Assert::same(1, (new Dispatcher($registrar))->run()->confirmed);
	$entityManager->clear();
	$entity = $storage->getEntity($queued->id);
	Assert::same(SaleState::Confirmed, $entity->getState());
	Assert::same('987a6be5-6af5-44f3-b4fc-987654321000-ff', $entity->getPok());
	Assert::same(2, $entity->getAttempts());
	Assert::same('CZ00000019', $entity->getSale()->eic);
	Assert::same([Attempt::Failed, Attempt::Confirmed], array_map(fn($a) => $a->result, $storage->getAttempts($queued->id)));
});


test('rejects classes that are not the expected entities', function () {
	[, $entityManager] = createDoctrineStorage();
	Assert::exception(
		fn() => new DoctrineStorage($entityManager, TestEetAttempt::class, TestEetAttempt::class),
		Eet2\InvalidArgumentException::class,
		'Class Eet2Tests\Entity\TestEetAttempt must extend Eet2\Bridges\Doctrine\SaleEntity.',
	);
});


test('guards the sale against concurrent processes and keeps the whole audit trail', function () {
	[$storage] = createDoctrineStorage();
	assertConcurrencyGuards($storage);
	Assert::same(['uuid-b', 'uuid-a'], array_map(fn($a) => $a->uuid, $storage->getAttempts(1)));
	Assert::same(['uuid-c', 'uuid-d', 'uuid-e'], array_map(fn($a) => $a->uuid, $storage->getAttempts(2)));
});


test('reads the stored UTC values back as the same instants around daylight-saving changes', function () {
	[$storage, $entityManager] = createDoctrineStorage();
	// 02:15 UTC on the day the clocks go forward does not exist as Czech local time; 00:58 UTC in autumn is ambiguous
	foreach (['2026-03-29T02:15:00+00:00', '2026-03-29T00:59:59+00:00', '2026-10-25T00:58:00+00:00', '2026-10-25T01:30:00+00:00'] as $value) {
		$instant = new DateTimeImmutable($value);
		$queued = $storage->add('default', createSale(), null, $instant, $instant);
		$storage->addAttempt(new Attempt($queued->id, 'uuid', $instant, true, Attempt::Failed));
		$entityManager->clear(); // forces hydration from the database
		$loaded = $storage->get($queued->id);
		Assert::same($instant->getTimestamp(), $loaded->createdAt->getTimestamp(), $value);
		Assert::same($instant->getTimestamp(), $loaded->nextAttemptAt->getTimestamp(), $value);
		Assert::same('Europe/Prague', $loaded->createdAt->getTimezone()->getName());
		Assert::same($instant->getTimestamp(), $storage->getAttempts($queued->id)[0]->sentAt->getTimestamp(), $value);
		Assert::same(
			$instant->format('Y-m-d H:i:s'),
			$entityManager->getConnection()->fetchOne('SELECT created_at FROM eet_sale WHERE id = ?', [$queued->id]),
		);
	}
});
