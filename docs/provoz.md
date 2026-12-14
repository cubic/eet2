# Provoz

[← README](../README.md)

## Cron

```
* * * * *   php bin/console eet2:dispatch
15 3 * * *  php bin/console eet2:cert:renew
*/15 * * * * php bin/console eet2:status || <upozornění správci>
```

- **`eet2:dispatch`** každou minutu doeviduje tržby z fronty. Jeden běh trvá nejvýše asi 50 sekund, takže se běhy
  nepřekrývají; kdyby se překryly, nevadí to – tržby jsou zamykané.
- **`eet2:cert:renew`** jednou denně obnoví certifikáty, kterým zbývá méně než 21 dní.
- **`eet2:status`** vrací kód 1, když něco vyžaduje zásah. Napojte ho na dohled, který máte.

Bez symfony/console zavolejte z vlastního skriptu `Dispatcher::run()` a `CertificateRenewer::renewFile()`.

## Co hlídat

| signál | kde | význam |
|---|---|---|
| zamítnutá tržba | `eet2:status`, událost `onRejected`, log `error` | nutný zásah, viz [chybové stavy](chybove-stavy.md) |
| tržba po lhůtě 48 h | `eet2:status`, událost `onOverdue` | dlouhý výpadek nebo neběžící cron |
| rostoucí počet čekajících | `eet2:status` | EET je nedostupné nebo neběží dispatcher |
| certifikát končí do 21 dnů | `eet2:status` | obnova neproběhla |
| log `critical` | PSR-3 logger | výsledek pokusu se nepodařilo uložit do úložiště |

## Odezva při placení

Ve výchozím nastavení `register()` na odpověď EET čeká – nejdéle `connectTimeout` + `timeout`
(výchozí 2 + 5 sekund). Když odpověď nepřijde, tržba zůstane ve frontě a požadavek pokračuje. Pokud nechcete,
aby platba na EET čekala vůbec, zapněte `queueOnly` a odesílání nechte jen na dispatcheru.

Účtenka není ze zákona povinná a POK se na ni tisknout nemusí; knihovna ho ukládá jako doklad o zaevidování.

## Obnova certifikátu

Pokladní certifikát má omezenou platnost. Dokud je platný, lze ho obnovit přes API CA EET bez přihlášení do
DIS+:

```php
$renewer = new Eet2\Certificate\CertificateRenewer;   // produkční CA EET
$new = $renewer->renewFile('/secrets/eet.p12', $password, before: new DateInterval('P21D'));
// null = obnova ještě není potřeba
```

Co `renewFile()` udělá:

1. Požádá o obnovu (žádost podepíše stávajícím certifikátem) a počká na vydání.
2. Ověří, že nový certifikát je **nástupcem** stávajícího: stejné EIČ, jiný certifikát, platný a s delší platností.
3. Soubor nahradí novým ve formátu PEM s klíčem zašifrovaným **stejným heslem** – cesta i heslo v konfiguraci
   zůstávají.
4. Zkusí nový soubor načíst a teprve potom stažení potvrdí certifikační autoritě.

Vedle certifikátu zůstane záloha původního souboru (`.bak-<datum>`) a trvale i prázdný soubor `.lock`, který
brání souběžným běhům. Když cokoli selže, vrátí se původní soubory, stažení se nepotvrdí a další běh nabídne
stejný certifikát znovu. Proces webového serveru nebo cronu proto potřebuje do adresáře s certifikátem zápis.

Běžící procesy si výměny souboru všimnou samy, restart není potřeba.

**Propadlý certifikát** přes API obnovit nejde – je potřeba vydat nový v DIS+ a nahrát ho ručně. Tržby se mezitím
neztratí: zůstávají ve frontě a po nahrání certifikátu se doevidují.

Obnova je otestovaná proti napodobenině API podle jeho specifikace, proti skutečné CA EET zatím ne. První ostrou
obnovu proto raději hlídejte.

## Údržba dat

- **XML v auditu** zabírají místo (dvě zprávy po několika kB na pokus). Promazávejte je například jednou týdně:
  `$storage->purgeAttemptXml(new DateTimeImmutable('-90 days'))`. Ostatní údaje o pokusech zůstanou.
- **Potvrzené tržby** nemažte, POK je jediný doklad o zaevidování.
- Časy ve frontě jsou v UTC, okamžik tržby (`sale_time`) v českém čase s posunem.

## Kontrolní seznam před spuštěním

1. V DIS+ je založená evidenční jednotka a vydaný pokladní certifikát.
2. Certifikát a heslo jsou na serveru mimo webový kořen a mimo repozitář; proces má do adresáře zápis.
3. Na Playgroundu prošla zkušební tržba včetně storna (`environment: playground`, testovací certifikáty jsou
   v `tests/fixtures`).
4. Existují tabulky fronty (migrace nebo `resources/sql/mysql.sql`).
5. Konfigurace je přepnutá na `environment: production` s ostrým certifikátem.
6. `eet2:verify <id_jednotky> <id_pokl>` skončil hláškou OK a **bez varování 6** (špatné číslo jednotky).
7. V cronu běží `eet2:dispatch` a `eet2:cert:renew`, `eet2:status` je napojený na dohled.
8. Aplikace registruje tržbu až po uložení dokladu a ke každé platbě jen jednou (`reference`).

Podpora Finanční správy: `epodpora@fs.gov.cz`; při dotazu uvádějte hodnotu `X-Global-Transaction-Id`
z auditu (`eet_attempt.transaction_id`).
