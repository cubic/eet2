<?php

declare(strict_types=1);

/**
 * Integration test against the public Playground. Run with: EET2_PLAYGROUND=1 php tests/cases/Playground.phpt
 */

use Eet2\Amount;
use Eet2\Client;
use Eet2\Environment;
use Eet2\Response\Confirmation;
use Eet2\Response\ErrorCode;
use Eet2\Response\Rejection;
use Eet2\Response\WarningCode;
use Eet2\Sale;
use Eet2\Transport\CurlTransport;
use Tester\Assert;
use Tester\Environment as TesterEnvironment;

require __DIR__ . '/../bootstrap.php';

if (!getenv('EET2_PLAYGROUND')) {
	TesterEnvironment::skip('Set EET2_PLAYGROUND=1 to run the Playground integration test.');
}

$client = new Client(loadPlaygroundCertificate('CZ00000019'), Environment::Playground, new CurlTransport(timeout: 15.0, connectTimeout: 5.0));


test('a sale in verification mode is processed', function () use ($client) {
	$sale = new Sale('TEST-' . time(), new DateTimeImmutable, Amount::fromString('100.00'), 303, 'PHPUNIT');
	$response = $client->send($sale, verificationMode: true);
	Assert::type(Rejection::class, $response);
	Assert::same(ErrorCode::VerificationSuccess, $response->getErrorCode());
	Assert::true($response->test);
	Assert::notNull($response->exchange->transactionId);
});


test('a sale is confirmed with a fictitious POK', function () use ($client) {
	$sale = new Sale('TEST-' . time(), new DateTimeImmutable, Amount::fromString('188580.00'), 303, 'PHPUNIT');
	$response = $client->send($sale);
	Assert::type(Confirmation::class, $response);
	Assert::true($response->isFictitiousPok());
	Assert::true($response->test);
	Assert::match('~^[0-9a-f]{8}-[0-9a-f]{4}-4[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}-ff$~i', $response->pok);
	Assert::same([], $response->warnings);
});


test('a sale with mismatched EIC is confirmed with warning 1', function () use ($client) {
	$sale = new Sale('TEST-' . time(), new DateTimeImmutable, Amount::fromString('10.00'), 303, 'PHPUNIT', eic: 'CZ8551015704');
	$response = $client->send($sale);
	Assert::type(Confirmation::class, $response);
	Assert::same(WarningCode::EicMismatch, $response->warnings[0]->getWarningCode());
});


test('a repeated submission of the same sale is accepted', function () use ($client) {
	$sale = new Sale('TEST-REPEAT-' . time(), new DateTimeImmutable, Amount::fromString('42.00'), 303, 'PHPUNIT');
	$first = $client->send($sale);
	$second = $client->send($sale, firstAttempt: false);
	Assert::type(Confirmation::class, $first);
	Assert::type(Confirmation::class, $second);
	Assert::notSame($first->pok, $second->pok);
});


test('a cancellation with a negative amount is confirmed', function () use ($client) {
	$sale = new Sale('TEST-S-' . time(), new DateTimeImmutable, Amount::fromString('-42.00'), 303, 'PHPUNIT');
	Assert::type(Confirmation::class, $client->send($sale));
});


test('the registrar stores and confirms a sale, the dispatcher finishes a queued one', function () {
	require_once __DIR__ . '/../helpers.php';
	$clients = new Eet2\ConfiguredClients(
		['default' => ['certificate' => FIXTURES_DIR . '/CA_EET-Playground-CZ00000019.p12', 'password' => PLAYGROUND_P12_PASSWORD]],
		Environment::Playground,
		new CurlTransport(timeout: 15.0, connectTimeout: 5.0),
	);
	$storage = createStorage();

	$queued = (new Eet2\Registrar($clients, $storage))->register(new Sale('TEST-R-' . time(), new DateTimeImmutable, Amount::fromString('15.00'), 303, 'PHPUNIT'), 'order-1');
	Assert::true($queued->isConfirmed());
	Assert::match('%h%-%h%-%h%-%h%-%h%-ff', $queued->pok);
	Assert::notNull($storage->getAttempts($queued->id)[0]->transactionId);

	$registrar = new Eet2\Registrar($clients, $storage, queueOnly: true);
	$waiting = $registrar->register(new Sale('TEST-Q-' . time(), new DateTimeImmutable, Amount::fromString('16.00'), 303, 'PHPUNIT'));
	Assert::true($waiting->isPending());
	Assert::same(1, (new Eet2\Dispatcher($registrar))->run()->confirmed);
	Assert::true($storage->get($waiting->id)->isConfirmed());
});
