# EET 2.0 – klient pro PHP

🇨🇿 Česky | [🇬🇧 English](README.en.md)

Knihovna pro datové rozhraní **EET 2.0** (evidence tržeb, rozhraní v4) Finanční správy ČR. Sestaví datovou zprávu,
podepíše ji pokladním certifikátem (WS-Security), odešle ji a vyhodnotí odpověď. K tomu přidává to, co je potřeba
v provozu: frontu s opakovaným odesíláním, auditní stopu, obnovu certifikátů a integraci do Nette a Doctrine.

- **Jádro bez závislostí na frameworku** – `Client`, `Sale`, `Amount`, `Certificate`.
- **Spolehlivá evidence** – `Registrar` tržbu nejdřív uloží a pak odešle; co neprojde, doeviduje `Dispatcher` z cronu.
- **Úložiště fronty** přes PDO (MySQL/MariaDB, SQLite), Doctrine ORM, nebo vlastní.
- **Certifikáty z CA EET** načte i na OpenSSL 3 bez legacy provideru a umí je obnovovat přes API CA EET.
- **Volitelné mosty**: rozšíření pro Nette DI, příkazy pro symfony/console, entity pro Doctrine.

Knihovna řeší technickou stránku evidence. Neurčuje, které platby jsou evidovanou tržbou – to je věc aplikace
a účetního.

> **Stav:** knihovna je ověřená proti Playgroundu Finanční správy. Proti produkčnímu prostředí a proti skutečné
> CA EET (obnova certifikátu) zatím ověřená není.

## Požadavky

- PHP 8.1 nebo novější (mosty pro Nette, Doctrine a symfony/console jsou testované od PHP 8.2)
- rozšíření `dom`, `libxml`, `openssl`, `curl`, `mbstring`
- volitelně `pdo` nebo `doctrine/orm` (fronta), `nette/di`, `symfony/console`

## Instalace

```
composer require eet2/client
```

Dokud balíček není na Packagistu, přidejte do `composer.json` aplikace repozitář typu `vcs` (nebo `path`)
ukazující na zdrojáky knihovny.

## Rychlý start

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
	sequenceNumber: 'D2027-000123',              // porad_cis – typicky číslo dokladu
	dateTime: new DateTimeImmutable,             // dat_trzby – okamžik přijetí platby
	totalAmount: Amount::fromString('1 234,50'), // celk_trzba
	unitId: 24,                                  // id_jednotky – číslo evidenční jednotky z DIS+
	registerId: 'POS-1',                         // id_pokl – označení pokladny, volí poplatník
);

try {
	$response = $client->send($sale);
	if ($response instanceof Confirmation) {
		$pok = $response->pok;                   // potvrzovací kód
	} else {
		// tržba nebyla přijata: $response->code, $response->message, $response->isRetryable()
	}
} catch (Eet2\TransportException $e) {
	// odpověď nedorazila – tržba může i nemusí být zaevidována;
	// pošlete ji znovu se stejnými daty: $client->send($sale, firstAttempt: false)
}
```

`Client::send()` je jeden pokus. V ostrém provozu použijte raději `Registrar`, který se o opakování stará sám:

```php
$clients = new Eet2\ConfiguredClients(
	['default' => ['certificate' => '/secrets/eet.p12', 'password' => $password]],
	Eet2\Environment::Production,
);
$storage = new Eet2\Queue\PdoStorage($pdo);      // tabulky: resources/sql/mysql.sql
$registrar = new Eet2\Registrar($clients, $storage);

$queued = $registrar->register($sale, reference: 'order-123');
$queued->isConfirmed();  // potvrzeno, $queued->pok
$queued->isPending();    // čeká ve frontě, doeviduje ji dispatcher
$queued->isRejected();   // trvalá chyba, je potřeba zásah

(new Eet2\Dispatcher($registrar))->run();        // z cronu každou minutu
```

## Tržba a částky

| vlastnost `Sale` | XML atribut | význam |
|---|---|---|
| `sequenceNumber` | `porad_cis` | pořadové číslo tržby, 1–25 znaků `0-9 a-z A-Z . , : ; / # - _` a mezera |
| `dateTime` | `dat_trzby` | okamžik přijetí platby; převádí se na český čas |
| `totalAmount` | `celk_trzba` | celková částka tržby v Kč |
| `unitId` | `id_jednotky` | číslo evidenční jednotky přidělené v DIS+ |
| `registerId` | `id_pokl` | označení pokladny, 1–20 znaků |
| `eic` | `eic_popl` | EIČ poplatníka; když chybí, vezme se z certifikátu |
| `delegatingEic` | `eic_poverujiciho` | EIČ pověřujícího poplatníka |
| `multipleTaxpayers` | `povereni_vice_popl` | tržba náleží více poplatníkům |
| `prepaidAmount` | `urceno_cerp_zuct` | část určená k následnému čerpání nebo zúčtování |
| `redeemedAmount` | `cerp_zuct` | část, která je čerpáním nebo zúčtováním dřívější platby |

**Částky** drží `Amount` v haléřích. Předávejte je pokud možno přesně:

```php
Amount::fromHalere(123450);      // 1 234,50 Kč
Amount::fromString('1 234,50');  // i "1234.50"; nejvýše dvě desetinná místa
Amount::fromFloat(1234.5);       // zaokrouhlí na haléře od nuly (1.005 → 1,01)
```

`fromFloat()` zaokrouhluje podle desítkového zápisu čísla a odmítne `NAN`, `INF` i hodnoty mimo rozsah
(±99 999 999,99 Kč).

**Storno a vratka** je nová tržba se zápornou částkou a aktuálním časem; na původní tržbu se v EET 2.0 neodkazuje:

```php
$client->send($sale->storno('D2027-000123-S'));
```

**Ověřovací mód** nic neeviduje a vrací `Rejection` s kódem 0 (`$response->isVerificationSuccess()`):

```php
$client->send($sale, verificationMode: true);
```

## Certifikát

`Certificate::fromFile($file, $password, $privateKeyFile)` načte PKCS#12 i PEM a formát pozná podle obsahu.
Soubory `.p12` z CA EET jsou šifrované RC2-40 a 3DES, které OpenSSL 3 bez legacy provideru neotevře – knihovna
je proto umí přečíst sama, bez zásahu do konfigurace serveru. Při načtení se kontroluje, že soukromý klíč patří
k certifikátu.

## Prostředí

| `Environment` | adresa | poznámka |
|---|---|---|
| `Playground` | `pg.trzbyeet.gov.cz` | zkušební prostředí; POK končí `-ff` a nic se neeviduje |
| `Production` | `trzbyeet.gov.cz` | ostrý provoz; odpověď musí být podepsaná Finanční správou |

Produkční klient nepřijme testovací potvrzení (příznak `test` nebo POK končící `-ff`), ani když je správně
podepsané. Pro Playground jsou v `tests/fixtures` veřejné testovací certifikáty vydané Finanční správou.

## Podrobná dokumentace

- [Fronta a úložiště](docs/fronta.md) – `Registrar`, `Dispatcher`, pravidla opakování, PDO, Doctrine, vlastní úložiště
- [Konfigurace](docs/konfigurace.md) – Nette DI, čisté PHP, všechny volby, console příkazy, více poplatníků
- [Chybové stavy](docs/chybove-stavy.md) – kódy chyb a varování, výjimky, co dělat se zamítnutou tržbou
- [Provoz](docs/provoz.md) – cron, dohled, obnova certifikátu, kontrolní seznam před spuštěním

## Vývoj a testy

```
composer install
vendor/bin/tester tests -s -C
vendor/bin/phpstan
EET2_PLAYGROUND=1 php tests/cases/Playground.phpt   # živý test proti Playgroundu
```

Návrhová rozhodnutí a průběh vývoje jsou v [KONCEPT.md](KONCEPT.md).

## Licence

[MIT](LICENSE)
