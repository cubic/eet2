# EET 2.0 – PHP client

[🇨🇿 Česky](README.md) | 🇬🇧 English

A PHP library for **EET 2.0**, the Czech electronic registration of sales (*evidence tržeb*, interface v4) run by
the Financial Administration of the Czech Republic. It builds the data message, signs it with the cash-register
certificate (WS-Security), sends it and evaluates the reply. On top of that it covers what production use needs:
a queue with retries, an audit trail, certificate renewal, and integration with Nette and Doctrine.

This page is an overview. The detailed documentation is in Czech, because the subject is Czech law and the
official terms have no settled English names: see [README.md](README.md) and the [docs](docs) folder.
The source code, its comments and all exception and log messages are in English.

- **Framework-free core** – `Client`, `Sale`, `Amount`, `Certificate`.
- **Reliable registration** – `Registrar` stores the sale first and sends it afterwards; `Dispatcher`, run from
  cron, registers whatever did not get through.
- **Queue storage** over PDO (MySQL/MariaDB, SQLite), Doctrine ORM, or your own.
- **Certificates issued by CA EET** load on OpenSSL 3 without the legacy provider and can be renewed through
  the CA EET API.
- **Optional bridges**: Nette DI extension, symfony/console commands, Doctrine entities.

> **Status:** verified against the Playground of the Financial Administration. Not yet verified against the
> production endpoint or the real CA EET (certificate renewal).

## Requirements

- PHP 8.1 or newer (the Nette, Doctrine and symfony/console bridges are tested from PHP 8.2)
- extensions `dom`, `libxml`, `openssl`, `curl`, `mbstring`
- optionally `pdo` or `doctrine/orm` (queue), `nette/di`, `symfony/console`

## Quick start

```php
use Eet2\Amount;
use Eet2\Certificate\Certificate;
use Eet2\Client;
use Eet2\Environment;
use Eet2\Response\Confirmation;
use Eet2\Sale;

$certificate = Certificate::fromFile('/secrets/eet/CZ12345678.p12', $password);
$client = new Client($certificate, Environment::Production);

$sale = new Sale(
	sequenceNumber: 'D2027-000123',              // porad_cis – usually the receipt number
	dateTime: new DateTimeImmutable,             // dat_trzby – the moment the payment was received
	totalAmount: Amount::fromString('1234.50'),  // celk_trzba, in CZK
	unitId: 24,                                  // id_jednotky – evidence unit number from the DIS+ portal
	registerId: 'POS-1',                         // id_pokl – cash register label chosen by the taxpayer
);

try {
	$response = $client->send($sale);
	if ($response instanceof Confirmation) {
		$pok = $response->pok;                   // confirmation code
	} else {
		// not accepted: $response->code, $response->message, $response->isRetryable()
	}
} catch (Eet2\TransportException $e) {
	// no reply – the sale may or may not have been registered;
	// send it again with the same data: $client->send($sale, firstAttempt: false)
}
```

`Client::send()` is a single attempt. In production use `Registrar`, which takes care of retries:

```php
$clients = new Eet2\ConfiguredClients(
	['default' => ['certificate' => '/secrets/eet.p12', 'password' => $password]],
	Eet2\Environment::Production,
);
$registrar = new Eet2\Registrar($clients, new Eet2\Queue\PdoStorage($pdo));

$queued = $registrar->register($sale, reference: 'order-123');
$queued->isConfirmed();  // registered, $queued->pok
$queued->isPending();    // waiting in the queue, the dispatcher will register it
$queued->isRejected();   // permanent error, needs attention

(new Eet2\Dispatcher($registrar))->run();        // from cron every minute
```

## Glossary

| term | meaning |
|---|---|
| EET | *evidence tržeb* – registration of sales with the tax administration |
| EIČ (`eic_popl`) | taxpayer identifier used in EET, taken from the certificate |
| POK | confirmation code returned for a registered sale |
| DIS+ | tax administration portal where evidence units and certificates are managed |
| CA EET | certification authority issuing cash-register certificates |
| Playground | public test environment; its confirmation codes end with `-ff` |
| storno | cancellation or refund: a new sale with a negative amount |

## Detailed documentation (in Czech)

- [Queue and storage](docs/fronta.md) – `Registrar`, `Dispatcher`, retry rules, PDO, Doctrine, custom storage
- [Configuration](docs/konfigurace.md) – Nette DI, plain PHP, all options, console commands, multiple taxpayers
- [Errors](docs/chybove-stavy.md) – error and warning codes, exceptions, handling a rejected sale
- [Operations](docs/provoz.md) – cron, monitoring, certificate renewal, go-live checklist

## Development

```
composer install
vendor/bin/tester tests -s -C
vendor/bin/phpstan
EET2_PLAYGROUND=1 php tests/cases/Playground.phpt   # live test against the Playground
```

## License

[MIT](LICENSE)
