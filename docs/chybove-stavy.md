# Chybové stavy

[← README](../README.md)

## Odpověď serveru

`Client::send()` vrací `Confirmation` (tržba je zaevidovaná, `$response->pok`) nebo `Rejection`
(`$response->code`, `$response->message`, `$response->isRetryable()`).

### Kódy chyb (`Eet2\Response\ErrorCode`)

| kód | význam | opakovat? | co s tím |
|---:|---|:---:|---|
| −1 | dočasná chyba zpracování | ano | počkat, pošle se znovu |
| 0 | zpráva v ověřovacím módu byla v pořádku | – | není to chyba |
| 2 | neplatné kódování XML | ne | chyba v datech nebo v knihovně |
| 3 | zpráva nevyhověla XML schématu | ne | zkontrolovat hodnoty tržby |
| 4 | neplatný podpis zprávy | ne | špatný, cizí nebo zneplatněný certifikát |
| 6 | chybná struktura EIČ | ne | opravit EIČ |
| 7 | zpráva je větší než 12 kB | ne | – |
| 8 | zpráva nebyla zpracována kvůli technické chybě nebo chybě dat | ano | po třech výskytech se tržba zamítne |

Ostatní kódy jsou rezervované; `$response->getErrorCode()` pro ně vrací `null` a tržba se bere jako trvale
odmítnutá.

### Varování (`Eet2\Response\WarningCode`)

Varování přichází spolu s potvrzením – **tržba je zaevidovaná**, ale něco v ní nesedí. Najdete je
v `$response->warnings` a u fronty v `$queued->warnings`.

| kód | význam |
|---:|---|
| 1 | EIČ ve zprávě se liší od EIČ v certifikátu |
| 2 | neplatný formát EIČ pověřujícího poplatníka |
| 4 | datum a čas tržby je o více než 2 hodiny v budoucnosti |
| 5 | datum a čas tržby je starší než 2 roky nebo před začátkem evidence |
| 6 | číslo evidenční jednotky neodpovídá formátu z DIS+ |
| 7 | EIČ pověřujícího je stejné jako EIČ poplatníka |

Varování 6 obvykle znamená překlep v čísle jednotky – vyplatí se ho hlídat.

## Výjimky

Všechny výjimky knihovny implementují `Eet2\Exception`.

| výjimka | kdy | byla tržba odeslána? |
|---|---|---|
| `InvalidArgumentException` | neplatná data tržby nebo konfigurace | ne |
| `CertificateException` | certifikát nejde načíst, propadl nebo k němu nepatří klíč | ne |
| `SigningException` | zprávu se nepodařilo sestavit nebo podepsat | ne |
| `TransportException` | odpověď nedorazila (timeout, síť, HTTP 5xx) | **možná** |
| `ResponseException` | odpověď nejde přečíst nebo ověřit | **možná** |
| `SoapFaultException` | server odpověděl SOAP chybou | **možná** |
| `StorageException` | selhalo úložiště fronty | podle situace |
| `RenewalException` | selhala obnova certifikátu | – |

U výjimek označených „možná" tržbu **pošlete znovu se stejnými daty** a s `firstAttempt: false`. Server ji
pozná podle klíče `eic_popl|id_jednotky|id_pokl|porad_cis|dat_trzby|celk_trzba` a nezaeviduje ji dvakrát.
Proto se při opakování nesmí změnit čas ani částka.

`TransportException` a `ResponseException` nesou vlastnost `exchange` s tím, co je o výměně známo (odeslané XML,
doba, HTTP status, `X-Global-Transaction-Id`). `ResponseException::$response` obsahuje potvrzení, pokud přišlo,
ale nešlo ověřit – jeho POK neberte jako platný.

Při použití `Registrar` tyto výjimky řešit nemusíte: převede je na stav tržby ve frontě.

## Zamítnutá tržba ve frontě

Tržba ve stavu `rejected` se sama znovu neposílá. Najdete ji příkazem `eet2:status` nebo
`$storage->findByState(SaleState::Rejected)`; důvod je v `lastErrorCode` a `lastError`, celá historie v auditu
(`$storage->getAttempts($id)` u dodávaných úložišť).

| příčina | řešení |
|---|---|
| kód 4 – neplatný podpis | nahrát správný certifikát, pak tržbu vrátit do fronty |
| kód 8 nebo SOAP fault třikrát po sobě | ověřit u podpory Finanční správy (uveďte `X-Global-Transaction-Id`), pak vrátit do fronty |
| „Confirmation not verified" | odpověď neměla platný podpis nebo patřila jiné zprávě; zjistit příčinu, pak vrátit do fronty |
| kód 3, 6 – chyba v datech | data tržby jsou neměnná; vrácení do fronty nepomůže, tržbu je potřeba zaevidovat znovu se správnými údaji |

Vrácení do fronty:

```php
$registrar->requeue($queued);
```

Tržba se pošle při nejbližším běhu dispatcheru jako opakovaná. `requeue()` projde jen u tržby, která je stále
zamítnutá; pokud ji mezitím jiný proces potvrdil, vrátí její aktuální stav a nic nezmění.

## Tržba po lhůtě

Když se tržbu nepodaří zaevidovat do 48 hodin od přijetí platby, registrátor zavolá `onOverdue`, zapíše chybu
do logu a `eet2:status` začne vracet kód 1. Odesílání ale pokračuje dál.
