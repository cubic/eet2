# Fronta a úložiště

[← README](../README.md)

`Client::send()` je jeden pokus o odeslání. Zákon ale ukládá tržbu zaevidovat i tehdy, když server zrovna
neodpovídá – nejpozději do 48 hodin. O to se stará `Registrar` s frontou.

## Jak to funguje

1. `Registrar::register()` tržbu **nejdřív uloží** do úložiště.
2. Zapíše zahájení pokusu a tržbu odešle.
3. Když dostane potvrzovací kód (POK), uloží ho a tržba je hotová.
4. Když ne, tržba zůstane ve frontě a `Dispatcher` ji posílá znovu **se stejnými daty**, s novým UUID
   a s příznakem `prvni_zaslani="false"`. Server opakované zaslání pozná a tržbu nezaeviduje dvakrát.

```php
$registrar = new Eet2\Registrar($clients, $storage);

$queued = $registrar->register($sale, reference: 'order-123', profile: 'default');

if ($queued->isConfirmed()) {
	$queued->pok;            // potvrzovací kód
	$queued->confirmedAt;
	$queued->warnings;       // varování serveru, tržba je i tak zaevidovaná
} elseif ($queued->isPending()) {
	$queued->nextAttemptAt;  // kdy to dispatcher zkusí znovu
	$queued->lastError;
} else {                     // isRejected()
	$queued->lastErrorCode;
	$queued->lastError;
}
```

`reference` je libovolný identifikátor z aplikace (číslo objednávky, dokladu, pokladního záznamu). Podle něj
tržbu později najdete: `$storage->findByReference('order-123')`. Hodí se i k tomu, aby aplikace neposlala tutéž
platbu dvakrát.

`register()` nevyhazuje výjimku kvůli výpadku EET – ten skončí stavem „čeká". Výjimku `StorageException`
vyhodí jen tehdy, když se tržbu nepodaří uložit (pak se ani nic neodeslalo).

## Stavy tržby

| stav | význam | co se děje dál |
|---|---|---|
| `pending` | čeká na zaevidování | dispatcher ji posílá, dokud neuspěje |
| `confirmed` | zaevidováno, POK je uložený | nic; potvrzenou tržbu už nic nepřepíše |
| `rejected` | trvalá chyba | čeká na zásah člověka, viz [chybové stavy](chybove-stavy.md) |

## Pravidla opakování

- Rozestupy pokusů: 60 s, 120 s, 240 s … nejvýše 30 minut. Počet pokusů není omezený – povinnost evidovat
  trvá i po uplynutí 48 hodin.
- **Výpadky** (timeout, nedostupný server, HTTP 5xx, nedostupný certifikát) tržbu nikdy nezamítnou.
- **Chyby dat** (kódy 2–7) zamítnou tržbu hned, opakování by nepomohlo.
- **Nejednoznačné odpovědi** (kód 8, SOAP fault, nečitelná odpověď, potvrzení, které nejde ověřit) se počítají
  zvlášť; po třech takových skončí tržba jako zamítnutá.
- **Potvrzení, které nejde ověřit** (chybí nebo nesedí podpis, cizí UUID, testovací potvrzení v produkci) tržbu
  nepotvrdí. Neověřený POK je jen v `lastError` a v auditu.
- Zahájení pokusu se ukládá **před** odesláním. Když proces spadne, další pokus už jde jako opakovaný.

Rozestupy a limit se nastavují v konstruktoru `Registrar` (`initialDelay`, `maxDelay`, `uncertainLimit`).
S volbou `queueOnly: true` registrátor tržbu jen uloží a veškeré odesílání nechá na dispatcheru – požadavek
uživatele pak na EET vůbec nečeká.

## Dispatcher

```php
$result = (new Eet2\Dispatcher($registrar))->run(limit: 100, timeBudget: 50.0);
$result->confirmed;  $result->rejected;  $result->postponed;
```

Pouštějte ho z cronu každou minutu (příkaz `eet2:dispatch`, viz [konfigurace](konfigurace.md)). Může běžet
ve více procesech najednou: každou tržbu si proces zamkne na 5 minut. Po třech neúspěších v řadě běh skončí,
aby při výpadku zbytečně nezkoušel celou frontu.

## Události

```php
$registrar->onConfirmed[] = function (Eet2\Queue\QueuedSale $sale) { /* POK je znám */ };
$registrar->onQueued[]    = function (Eet2\Queue\QueuedSale $sale) { /* první pokus nevyšel */ };
$registrar->onRejected[]  = function (Eet2\Queue\QueuedSale $sale) { /* nutný zásah */ };
$registrar->onOverdue[]   = function (Eet2\Queue\QueuedSale $sale) { /* neodesláno po 48 hodinách */ };
```

Výjimka v obsluze události se zaloguje a evidenci nepřeruší.

## Auditní stopa

Každý pokus se zapisuje do tabulky `eet_attempt`: čas, UUID zprávy, výsledek, kód a text chyby, HTTP status,
doba odezvy, `X-Global-Transaction-Id` (podle něj dohledá požadavek podpora Finanční správy) a odeslané
i přijaté XML. Ukládání XML vypíná volba `storeXml: false`; stará XML promaže
`$storage->purgeAttemptXml(new DateTimeImmutable('-90 days'))`.

## Úložiště PDO

```php
$storage = new Eet2\Queue\PdoStorage($pdo);            // tabulky eet_sale a eet_attempt
$storage = new Eet2\Queue\PdoStorage($pdo, 'my_sale', 'my_attempt');
$storage->createTables();                              // nebo resources/sql/mysql.sql, sqlite.sql
```

Podporuje MySQL/MariaDB a SQLite. Časy ukládá v UTC. Když aplikace volá registrátor uvnitř vlastní transakce,
použije úložiště savepoint, aby se výsledek a auditní záznam uložily společně.

## Úložiště v Doctrine ORM

Frontu lze držet v entitách aplikace. Knihovna dodává mapování jako `MappedSuperclass`, aplikace si vytvoří
dvě třídy a může do nich přidat vlastní sloupce a vazby:

```php
#[ORM\Entity]
#[ORM\Table(name: 'eet_sale')]
class EetSale extends Eet2\Bridges\Doctrine\SaleEntity {}

#[ORM\Entity]
#[ORM\Table(name: 'eet_attempt')]
class EetAttempt extends Eet2\Bridges\Doctrine\AttemptEntity {}
```

```php
$storage = new Eet2\Bridges\Doctrine\DoctrineStorage($entityManager, EetSale::class, EetAttempt::class);
```

Tabulky vzniknou běžnou migrací aplikace. Na co si dát pozor:

- **Mapování nadtříd.** Pokud aplikace mapuje entity po jmenných prostorech (např. Nettrine `mapping:`),
  přidejte do mapování i adresář `src/Bridges/Doctrine` s prostorem `Eet2\Bridges\Doctrine`. Jinak se sloupce
  sice namapují, ale indexy z nadtříd se do tabulek nezdědí.
- **`flush()`.** Úložiště po každém zápisu volá `EntityManager::flush()`, protože vydaný POK se nesmí ztratit.
  Tím se zapíší i jiné rozpracované změny aplikace – tržbu proto registrujte až po uložení dokladu.
- **Časy v UTC.** Sloupce `created_at`, `next_attempt_at`, `sent_at` a další používají vlastní typ
  `UtcDateTimeType` (v databázi běžný `DATETIME`), který se zaregistruje sám. Místní čas se při změně času
  opakuje nebo neexistuje a zámky fronty by přestaly platit. Okamžik tržby je ve sloupci `sale_time` i s posunem.
- **Vazba pokusu na tržbu.** `AttemptEntity` drží `sale_id` jako obyčejný sloupec bez cizího klíče; vazbu si
  můžete doplnit ve své entitě.

## Vlastní úložiště

Implementujte `Eet2\Queue\SaleStorage`. Kromě čtení a zápisu má tři metody, které musí být **atomické** – na nich
stojí bezpečnost při souběhu:

| metoda | co zaručuje |
|---|---|
| `claimNext()` | tutéž tržbu nedostanou dva dispatchery |
| `beginAttempt()` | pokus se zapíše před odesláním; uspěje jen, když se mezitím nezměnil počet pokusů a tržba není potvrzená |
| `saveOutcome()` | výsledek a auditní záznam v jedné transakci; neúspěch nepřepíše novější pokus ani potvrzení, potvrzení vyhrává vždy |
| `requeue()` | vrátí do fronty jen tržbu, která je stále zamítnutá |

Správnost ověřte sdíleným scénářem `assertConcurrencyGuards()` z `tests/helpers.php`, kterým procházejí obě
dodávaná úložiště.
