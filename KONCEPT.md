# EET 2.0 – shrnutí a koncept knihovny pro PHP / Nette

Stav k 8. 10. 2026. Zdroje: https://eet.gov.cz (sekce Pro vývojáře, Začínám s EET, Koho se EET týká),
dokument „Popis datového rozhraní v1.2“ (25. 8. 2026), XSD/WSDL verze 4.1, přístupové a provozní informace
pro Playground (v1.1) a produkci (v1.1), „Postupy získání pokladního certifikátu v2“, OpenAPI `caeetapi_jwt.yml`,
prezentace ze semináře pro vývojáře (23. 6. 2026).

---

## Část A – Shrnutí EET 2.0 z pohledu vývojáře

### A.1 Co to je a kdy

| Datum | Událost |
|---|---|
| 5. 6. 2026 | zveřejněna technická specifikace |
| 1. 7. 2026 | spuštěn Playground (testovací prostředí) |
| 17. 9. 2026 | prezident podepsal zákon o evidenci tržeb (vyhlášení ve Sbírce se očekává říjen/listopad 2026) |
| 1. 11. 2026 | DIS+ (MOJE daně): aktivace EET, evidenční jednotky, generování pokladních certifikátů; produkční endpoint v „přechodném režimu“ |
| 1. 12. 2026 | aplikace MOJE eet pro drobné podnikatele |
| 1. 1. 2027 | povinnost evidovat pro všechny (žádné fázování), leden 2027 označován jako „pilotní“ provoz |

Zásadní změny oproti EET 1.0 (2016–2020):

- **Žádné účtenky.** Zákon nevyžaduje tisk ani předání účtenky, POK se nikam tisknout nemusí.
- **Minimum údajů.** Vypuštěny všechny položky DPH, BKP, PKP, FIK, režim běžný/zjednodušený, DIČ pověřujícího se mění na EIČ.
- **Nový identifikátor EIČ** (evidenční identifikační číslo) = DIČ; u FO bez DIČ „CZ“ + rodné číslo, u cizinců „CZ“ + VČP (vlastní číslo poplatníka přidělené v DIS+).
- **Evidenční jednotka** (nástupce „provozovny“) se zakládá v DIS+, dostává číselné označení (`id_jednotky`), které musí být v každé zprávě. Není k tomu žádné API, pouze ruční správa / import souboru v DIS+.
- **Nové certifikáty.** Certifikáty z EET 1.0 nelze použít. Vydává nová CA EET (přes DIS+), platnost 366 dní, RSA 2048, CN = EIČ. Existuje REST API pro automatickou obnovu.
- **Odpověď je POK** (potvrzovací kód, 39 znaků, UUID + 2hex id zařízení). Nahrazuje FIK.
- **Otevřený systém.** Žádná certifikace pokladních systémů, žádné výběrové řízení, veřejný Playground, podporováno dokonce volání přímo z prohlížeče (CORS).
- **Předmětem jsou pouze „kontaktní platby“** (hotovost vždy; karta, QR, převod, inkaso, šeky, poukazy, stravenky, krypto, pokud proběhly v osobním kontaktu / v provozovně / ve vozidle). Platby přes e-shop bez osobního kontaktu se neevidují. Výjimka: dobírka přes licencovaného poštovního operátora se neeviduje.
- **EET OFF**: OSVČ v 1. pásmu paušálního režimu s příjmy do 1 mil. Kč se mohou z evidence vyvázat přirážkou 1 400 Kč k paušální dani.

### A.2 Technický protokol (rozhraní v4.1)

- **SOAP 1.1, document/literal, jedna operace `OdeslaniTrzby`**, `SOAPAction: http://fs.gov.cz/eet/OdeslaniTrzby`
- Namespace `http://fs.gov.cz/eet/schema/v4`, XSD verze 4.1 (vedlejší verze 4.x nemění implementaci, hlavní verze 5 by měnila i URL `/v5`)
- Endpointy:
  - Playground: `https://pg.trzbyeet.gov.cz/eet/services/EETServiceSOAP/v4`
  - Produkce: `https://trzbyeet.gov.cz/eet/services/EETServiceSOAP/v4`
- HTTPS povinné, TLS 1.2+, bez klientských TLS certifikátů (DigiCert EV serverový certifikát). HTTP/1.1 povinné. Produkce používá DNS balancing: **nikdy nepinovat IP**, respektovat TTL, resolvovat při každém spojení.
- `Content-Type: text/xml; charset=utf-8`, pouze ASCII znaky 9, 10, 13, 32–126 ve všech položkách.
- **Podpis zprávy: WS-Security 1.1 + XML-DSig**, podepisuje se **pouze `soap:Body`**, exclusive C14N, digest SHA-256, podpis RSA-SHA256, certifikát jako `BinarySecurityToken` (X509v3, Base64Binary). Žádný Timestamp, žádný WS-Addressing. **Celá zpráva max 12 kB**, jinak chyba 7.
- Odpověď potvrzení (produkce, ostrý mód) je podepsána systémovým certifikátem vydaným **I.CA Public CA/RSA 06/2022** (O = GFŘ). Chybové odpovědi a všechny odpovědi z Playgroundu podepsané nejsou.
- HTTP hlavička `X-Global-Transaction-Id` (max 64 znaků) v každé odpovědi – nutné logovat pro řešení problémů s podporou (`epodpora@fs.gov.cz`).
- Provoz: produkce 24×7, dostupnost 99,99 %, servisní okno čtvrtek 20:00–06:00; Playground 99,5 %, totéž okno.

### A.3 Datová zpráva `Trzba` (request)

Element `Hlavicka`:

| atribut | povinné | formát | poznámka |
|---|---|---|---|
| `uuid_zpravy` | ano | UUID v1–v5, doporučeno v4 | identifikuje **zprávu**, ne tržbu; při opakovaném zaslání vždy nové |
| `dat_odesl` | ano | `YYYY-MM-DDThh:mm:ss±hh:mm` (nebo `Z`) | okamžik odeslání; v ČR povinně +01:00 / +02:00 dle období |
| `prvni_zaslani` | ano | boolean | `true` při prvním pokusu, `false` při opakování |
| `overeni` | ne | boolean | `true` = ověřovací mód (nevzniká evidence, vrací se „chyba“ s kódem 0) |

Element `Data`:

| atribut | povinné | formát | poznámka |
|---|---|---|---|
| `eic_popl` | ano | `CZ[0-9]{8,10}` | musí odpovídat CN certifikátu (jinak varování 1) |
| `eic_poverujiciho` | ne | `CZ[0-9]{8,10}` | evidence v pověření za jiného poplatníka |
| `povereni_vice_popl` | ne | boolean | tržba plyne více poplatníkům (sdružení, spoluvlastnictví) |
| `id_jednotky` | ano | int 1–999 999 999 | číslo evidenční jednotky z DIS+ (obvykle ≥ 2 cifry, poslední 1–4) |
| `id_pokl` | ano | `[0-9a-zA-Z.,:;/#\-_ ]{1,20}` | označení pokladního zařízení, volí poplatník |
| `porad_cis` | ano | `[0-9a-zA-Z.,:;/#\-_ ]{1,25}` | pořadové číslo tržby (typicky číslo dokladu) |
| `dat_trzby` | ano | dateTime s offsetem | okamžik přijetí platby (nebo vydání příkazu k platbě, byl-li dřív) |
| `celk_trzba` | ano | `^((0\|-?[1-9]\d{0,7})\.\d\d\|-0\.(0[1-9]\|[1-9]\d))$` | Kč, přesně 2 desetinná místa, bez vedoucích nul, bez `-0.00`, |x| < 100 mil. |
| `urceno_cerp_zuct` | ne | částka | nabití (voucher, čip, předplacená karta) |
| `cerp_zuct` | ne | částka | čerpání dříve nabité částky |

Prázdné atributy (`eic_poverujiciho=""`) jsou kritická chyba – nepovinné položky se buď uvedou s hodnotou, nebo vůbec.

**Unikátnost tržby** určuje server podle šestice `eic_popl | id_jednotky | id_pokl | porad_cis | dat_trzby | celk_trzba`. Shodná šestice = opakované zaslání téže tržby (duplicitu server označí a nezapočítá). Z toho plyne, že **opakovaný pokus musí mít stejné `Data`** a liší se jen `uuid_zpravy`, `dat_odesl`, `prvni_zaslani=false`.

### A.4 Odpověď `Odpoved`

- `Hlavicka`: `uuid_zpravy` (echo), `dat_prij` (přijetí) nebo `dat_odmit` (odmítnutí)
- **`Potvrzeni`**: `pok` (39 znaků; z Playgroundu končí `-ff` a není platný), `test="true"` pokud neprodukční prostředí
- **`Chyba`**: `kod` (-999..999), text bez diakritiky (max 100 zn.), `test`
- **`Varovani`** 0–10×: `kod_varov` + text; vrací se spolu s POK (propustné chyby POK neblokují) nebo s chybou kód 0 v ověřovacím módu

Chybové kódy (kritické – POK se nevydá):

| kód | význam | reakce klienta |
|---|---|---|
| -1 | Dočasná technická chyba zpracování – odeslete později | **opakovat** |
| 0 | Zprávu v ověřovacím módu se podařilo zpracovat | úspěch testu |
| 2 | Kódování XML není platné | chyba implementace, neopakovat |
| 3 | XML nevyhovělo XSD | chyba implementace / dat, neopakovat |
| 4 | Neplatný podpis SOAP zprávy | problém certifikátu/podpisu, neopakovat bez zásahu |
| 6 | EIČ poplatníka má chybnou strukturu | chyba dat |
| 7 | Datová zpráva je příliš velká (> 12 kB) | chyba implementace |
| 8 | Nezpracováno kvůli technické chybě nebo chybě dat | nejednoznačné – opakovat omezeně, pak eskalovat |

Při podezření na útok server **neodpoví vůbec** (timeout).

Varování (propustné):

| kód | význam |
|---|---|
| 1 | EIČ ve zprávě se neshoduje s EIČ v certifikátu |
| 2 | Chybný formát EIČ pověřujícího |
| 4 | Datum tržby je > 2 h v budoucnosti vůči přijetí |
| 5 | Datum tržby je > 2 roky v minulosti nebo před minimálním datem prostředí (PG 1. 7. 2026, prod 1. 11. 2026 / 1. 1. 2027) |
| 6 | `id_jednotky` neodpovídá formátu přidělovanému v DIS+ |
| 7 | EIČ pověřujícího se shoduje s EIČ poplatníka |

### A.5 Provozní pravidla, která musí knihovna umět

- **Mezní doba odezvy**: poplatník si nastaví, minimálně 2 s. Pokud POK do té doby nedorazí, může pokladna pokračovat a tržbu doevidovat později.
- **Výpadek**: odeslat bezodkladně po obnovení spojení, nejpozději do **48 h** od tržby; povinnost trvá i po uplynutí 48 h. Opakovat do získání POK.
- **Storno / oprava**: nová zpráva se **zápornou částkou**, **aktuálním** `dat_trzby`, novým `porad_cis`, novým UUID. Na původní tržbu se nijak neodkazuje. Oprava = storno + správná zpráva, nebo jedna „rozdílová“ zpráva.
- **Zaokrouhlení, slevy, kombinace plateb**: eviduje se skutečně přijatá částka. Platba 1 000 Kč zčásti stravenkou a zčásti kartou = jedna zpráva na 1 000 Kč. Záloha a doplatek = dvě nezávislé zprávy.
- **Kauce**: složení ani vrácení se neeviduje, započtení ano.
- **Nabití/čerpání**: obě transakce se evidují, s vyplněnými `urceno_cerp_zuct` resp. `cerp_zuct`. Dárkový poukaz na konkrétní službu je obyčejná tržba při prodeji, uplatnění se neeviduje.
- **Zastoupení a pověření**: viz tabulka ve specifikaci; knihovna musí umožnit vyplnit `eic_poverujiciho` a `povereni_vice_popl` a podepsat **vlastním** certifikátem evidujícího.
- **POK se nemusí uchovávat** ze zákona, ale je jediným dokladem o zaevidování – knihovna ho ukládá.
- **Hromadné doevidování** je možné jen po dohodě se správcem daně – knihovna neřeší.

### A.6 Certifikáty a CA EET

- Hierarchie: Root CA EET (RSA 4096, 10 let) → SubCA (RSA 2048, 4 roky) → pokladní certifikát (RSA 2048, **366 dní**, CN = EIČ, volitelně `description` max 64 zn., KeyUsage digitalSignature + nonRepudiation).
- Jeden poplatník může mít libovolný počet certifikátů; jeden certifikát lze použít pro více pokladen.
- Vydání: ručně v DIS+ → „Správa pokladních certifikátů EET“ → stažení `.p12` + 8znakové heslo (velká, malá, číslice). Klíčový pár generuje CA, ne klient. Soubor lze stáhnout do 30 dnů / do potvrzení stažení.
- **`.p12` je v legacy formátu (3DES-CBC)** – na OpenSSL 3 selže `openssl_pkcs12_read()` bez legacy provideru. Doporučeno po stažení převést do PEM / moderního PKCS#12 nebo uložit do vaultu.
- CRL produkce: `https://caeet.gov.cz/crldp`, vydání každých 8 h a do 1 min po revokaci. Playground CRL nevydává.
- **Automatická obnova – REST API CA EET** (`caeetapi_jwt.yml`):
  - servery: `https://ca.test.caeet.gov.cz/api`, `https://ca.zkus.caeet.gov.cz/api`, `https://ca.caeet.gov.cz/api`
  - autentizace: `Authorization: Bearer <JWT>`, JWS compact, `alg=RS256`, hlavička `x5t#S256` = base64url(SHA-256(DER cert)), payload musí mít `iat`, `exp` (exp − iat ≤ 5 min), podepsáno **obnovovaným (ještě platným)** certifikátem
  - sekvence: `POST /request/renew` → `reqId`; polling `GET /request/{reqId}/status` (stavy INPROCESS / ISSUED / DELIVERING / FINISHED / REJECTED, respektovat `pollAfterSeconds` / `Retry-After`); `POST /request/{reqId}/claim-download` → `{pkcs12 (base64), password, certificate{sn, validFrom, validTo, state}}`; po uložení `POST /request/{reqId}/ack-download` (204); `GET /request/not-finished` pro obnovu rozpracovaných žádostí
  - doporučeno obnovovat 2–3 týdny před expirací; expirovaný nebo revokovaný certifikát obnovit nelze
- Testovací certifikáty pro Playground (sdílené, veřejné): `CZ00000019` (PO), `CZ8551015704` (FO s RČ), `CZ683555118` (VČP), heslo `aaaa1111`, soubor `CAEET_Playground_2026_v1.zip`.

### A.7 Co pro podnikatele leží mimo pokladní software

Aktivace EET v DIS+, založení evidenčních jednotek (druh, adresa / SPZ / URL, převažující činnost, zda se v ní evidují tržby, zda eviduje v nepřímém zastoupení; změny hlásit do 15 dnů), první vydání certifikátu, zneplatnění certifikátu, přehled součtů a CSV výpis tržeb v DIS+. Na nic z toho **neexistuje API** – knihovna to může jen dokumentovat a odkázat.

---

## Část B – Koncept knihovny

### B.1 Cíl a zásady

- Jedna knihovna nasaditelná u všech klientů (různé e-shopy s výdejnou, rezervační systémy, pokladny, fakturace s hotovostní úhradou) a zároveň publikovatelná na Packagist.
- **Jádro nezávislé na frameworku** (čisté PHP 8.2+, závislosti jen `ext-dom`, `ext-openssl`, `ext-curl`, `psr/log`, volitelně `nette/utils`), **Nette integrace jako bridge** v témže balíčku (`src/Bridges/NetteDI`, `src/Bridges/Tracy`, `src/Bridges/NetteDatabase`), stejně jak to dělá Nette samo. Jediný repozitář, jedna verze, bez závislosti jádra na `nette/di`.
- Knihovna řeší **technickou** část evidence: sestavení, podpis, odeslání, vyhodnocení, opakování, uložení výsledku, obnovu certifikátu. **Neřeší**, co je evidovaná tržba, DPH, účtenky, DIS+. To je odpovědnost aplikace / účetního.
- Multi-tenant od začátku: jedna instance aplikace může evidovat za N poplatníků s N certifikáty (SaaS scénář).
- Všechno, co může selhat v produkci (síť, certifikát, server), musí mít definované chování a být auditovatelné.

### B.2 Hranice: vstup → knihovna → výstup

```
VSTUP (aplikace)                         VÝSTUP (knihovna)
──────────────────                       ──────────────────
Profil poplatníka/pokladny               Potvrzení
  • certifikát (.p12/PEM/provider)         • POK, dat_prij, uuid_zpravy
  • EIČ (lze odvodit z CN certifikátu)     • varování [kód, text]
  • id_jednotky, id_pokl                   • příznak test, prostředí
  • prostředí (playground | production)    • X-Global-Transaction-Id, doba odezvy
  • mezní doba odezvy, limity opakování    • surové XML requestu/odpovědi (audit)

Tržba                                    Odmítnutí
  • porad_cis                              • kód + text chyby, varování (kód 0)
  • dat_trzby (s časovou zónou)            • klasifikace: trvalá / dočasná
  • celk_trzba (haléře nebo decimal)
  • volitelně: eic_poverujiciho,         Čeká ve frontě (Pending)
    povereni_vice_popl,                    • id záznamu ve frontě, počet pokusů,
    urceno_cerp_zuct, cerp_zuct              deadline 48 h, poslední chyba

Volba odeslání                           Výjimky (jen pro chyby programátora
  • ověřovací mód ano/ne                   a nenapravitelné stavy)
  • synchronně / přes frontu               • neplatná data (před odesláním)
                                           • certifikát nenalezen / expirovaný
                                           • neověřený podpis odpovědi
```

### B.3 Hlavní komponenty

1. **`Sale` (Tržba)** – neměnný value object s validací podle XSD už při konstrukci (regexy, rozsahy, formát částky, prázdné nepovinné položky). Částka jako celé číslo v haléřích nebo `string` decimal, nikdy `float`. Datum jako `DateTimeImmutable`; knihovna převádí do `Europe/Prague` a formátuje offset `+01:00`/`+02:00` dle pravidla ze specifikace, cizí zóny ponechá.
   - Factory `Sale::storno(Sale $original, string $newPoradCis, ?DateTimeImmutable $now)` → záporná částka, aktuální čas.
   - Metoda pro „jednoznačný kód tržby“ (`eic|id_jednotky|id_pokl|porad_cis|dat_trzby|celk_trzba`) pro deduplikaci na straně aplikace.

2. **`Taxpayer` / `CashRegister` profil** – EIČ + certifikát + výchozí `id_jednotky`/`id_pokl` + prostředí. Z něj se vytváří `Client`. `CertificateProvider` jako rozhraní (soubor, DB, vault, callback), aby SaaS mohl držet certifikáty klientů šifrovaně mimo filesystem.

3. **`Certificate`** – načtení PKCS#12 i PEM, čtení CN (EIČ), `notBefore`/`notAfter`, sériové číslo, otisk `x5t#S256`. Řešení legacy 3DES: pokus přes `openssl_pkcs12_read`, při selhání čitelná výjimka s návodem; CLI příkaz pro převod `.p12` → PEM / moderní `.p12` (volání `openssl pkcs12 -legacy` jen jako explicitní nástroj, ne za běhu v requestu). Metoda `expiresWithin(interval)` pro monitoring.

4. **`MessageBuilder`** – sestaví `soap:Envelope` s `Trzba` podle XSD v4.1 (DOM, žádné šablonování stringů), generuje UUID v4, `dat_odesl`, přepíná `prvni_zaslani`/`overeni`. Kontrola velikosti < 12 kB.

5. **`Signer`** – WS-Security: `BinarySecurityToken`, `wsu:Id` na Body, `ds:Signature` (exc-c14n s `InclusiveNamespaces`, SHA-256, RSA-SHA256, `SecurityTokenReference`). Struktura 1:1 s oficiálním vzorem `CZ00000019.eet.v4.req.xml`. Oddělené od transportu, aby šlo testovat offline a aby šlo podepisovat klíčem z HSM/vaultu (rozhraní `PrivateKeySigner`).

6. **`Transport`** – cURL (ne `ext-soap`, protože WS-Security si stavíme sami a `SoapClient` by jen překážel). HTTP/1.1, TLS ≥ 1.2, ověření peer + hostname, bez IP pinningu, `connect_timeout` + `timeout` (výchozí 2 s připojení / 5 s odpověď, konfigurovatelné), čte `X-Global-Transaction-Id`. Rozhraní, aby šlo podstrčit mock nebo PSR-18 klienta.

7. **`ResponseParser` + `ResponseVerifier`** – rozlišení Potvrzeni / Chyba / Varovani, mapování kódů na enumy `ErrorCode`, `WarningCode` s metodou `isRetryable()`. Ověření XML podpisu odpovědi proti přibalenému řetězci I.CA (konfigurovatelné; výchozí **zapnuto pro produkci, vypnuto pro Playground**, kde odpovědi podepsané nejsou). Kontrola `test` příznaku vs. očekávané prostředí (ochrana proti omylem nasměrovanému Playgroundu v produkci).

8. **`Client`** – `send(Sale, SendOptions): Result` – jediný synchronní pokus. Výsledky `Confirmed`, `Rejected`, nebo výjimka `TransportException` (timeout, DNS, TLS, HTTP ≠ 200, SOAP Fault). Vždy vrátí/loguje surové XML a transakční id.

9. **`Registrar` (fasáda pro aplikaci)** – `register(Sale): Outcome`: zkusí synchronně v mezní době odezvy; při úspěchu vrátí POK; při dočasné chybě nebo timeoutu uloží do fronty a vrátí `Pending`; při trvalé chybě vrátí `Rejected` a tržbu **také uloží** se stavem „vyžaduje zásah“ (data jsou špatně, ale povinnost evidovat trvá). Volitelný režim `queueOnly` pro vysoký provoz (odesílá worker).

10. **`Queue` + `Dispatcher`** – rozhraní `SaleQueueStorage` (adaptéry: Nette Database, Doctrine DBAL, PDO, souborový pro mikro nasazení). Záznam: id, profil, serializovaná `Data`, stav (`pending`, `confirmed`, `rejected`, `needs_attention`), počet pokusů, první `dat_odesl`, poslední chyba, POK, deadline (`dat_trzby` + 48 h), transakční id. `Dispatcher::run(limit, timeBudget)` spouštěný z cronu/workeru: exponenciální backoff s horní hranicí (např. 1 min → 30 min), nikdy nekončí sám (povinnost trvá i po 48 h), eskalace přes událost/notifikaci při překročení 48 h nebo N trvalých chyb. Opakování vždy s novým UUID, `prvni_zaslani=false`, novým `dat_odesl`, **stejnými `Data`**.

11. **`CertificateRenewer`** – klient CA EET API: tvorba JWT (RS256, `x5t#S256`, `iat`/`exp` ≤ 5 min), `renew` → polling → `claim-download` → uložení přes `CertificateProvider` (atomicky, se zálohou starého) → `ack-download`; obnova rozpracovaných žádostí přes `not-finished`. Spouštěno cronem; práh obnovy výchozí 21 dní před expirací. Nikdy neloguje `pkcs12` ani heslo.

12. **Audit a logování** – PSR-3 logger pro události; rozhraní `AuditStorage` pro uložení každého pokusu (uuid, request XML, response XML, transakční id, kód, trvání). Výchozí implementace společná s frontou (jedna tabulka pokusů). Konfigurovatelná retence.

13. **Události** (`SaleConfirmed`, `SaleRejected`, `SaleQueued`, `SaleDeadlineExceeded`, `CertificateExpiring`, `CertificateRenewed`) – jednoduché callbacky / PSR-14, aby aplikace mohla posílat e-maily, zapisovat do účetnictví atd.

14. **Nette bridge**
    - DI extension `eet` (NEON): prostředí, profily (`certificates`), timeouty, úložiště fronty, verifikace odpovědí, zapnutí Tracy panelu; registruje `Registrar`, `Dispatcher`, `CertificateRenewer`, `CertificateProvider`.
    - Tracy panel: poslední odeslané zprávy v requestu, stav fronty, expirace certifikátů, prostředí (výrazně zvýrazněný Playground).
    - Console příkazy (contributte/console, volitelné): `eet:send-test` (ověřovací mód), `eet:queue:dispatch`, `eet:queue:status`, `eet:cert:info`, `eet:cert:convert`, `eet:cert:renew`.
    - Adaptéry `nette/database` pro frontu a audit, SQL migrace jako šablona.

### B.4 Konfigurace (náčrt, Nette NEON)

```neon
extensions:
    eet: Eet\Bridges\NetteDI\EetExtension

eet:
    environment: production          # production | playground
    responseTimeout: 5               # s, zákonné minimum 2
    connectTimeout: 2
    verifyResponseSignature: true    # automaticky false pro playground
    storage: @eetStorage             # SaleQueueStorage + AuditStorage
    profiles:
        default:
            certificate: %appDir%/../secrets/eet/CZ12345678.p12
            password: %env.EET_P12_PASSWORD%
            idJednotky: 24
            idPokl: POS-1
    retry:
        initialDelay: 60
        maxDelay: 1800
        escalateAfterHours: 48
    certificateRenewal:
        enabled: true
        daysBeforeExpiry: 21
    tracyPanel: %debugMode%
```

Pro SaaS se `profiles` nepoužijí a aplikace poskytne vlastní `ProfileRepository`/`CertificateProvider`.

### B.5 Použití z aplikace (náčrt API, ne finální)

```php
$sale = new Sale(
    poradCis: 'D2027-000123',
    datTrzby: new DateTimeImmutable('now', new DateTimeZone('Europe/Prague')),
    celkTrzba: Amount::fromHalere(187900),
    idJednotky: 24,            // volitelné, výchozí z profilu
    idPokl: 'POS-1',           // volitelné, výchozí z profilu
);

$outcome = $registrar->register($sale);          // profil 'default'
$outcome = $registrar->for('klientXY')->register($sale);

match (true) {
    $outcome instanceof Confirmed => $order->setPok($outcome->pok),
    $outcome instanceof Pending   => $order->setEetPending($outcome->queueId),
    $outcome instanceof Rejected  => $this->notifyAccountant($outcome),
};

$storno = Sale::storno($sale, poradCis: 'D2027-000123-S');
```

### B.6 Co knihovna záměrně nedělá

- Nerozhoduje, zda je platba evidovanou tržbou (kontaktní / distanční, výjimky, EET OFF).
- Negeneruje účtenky ani doklady (jen vystaví POK k volitelnému tisku).
- Nespravuje evidenční jednotky ani první vydání certifikátu (není API, jen DIS+).
- Neposílá z prohlížeče (CORS varianta je možný samostatný JS doplněk později).
- Nepočítá DPH, nezaokrouhluje – eviduje částku, kterou dostane.

### B.7 Testovací strategie

- Unit (Nette Tester): validace `Sale` proti všem regexům z XSD včetně hraničních částek (`0.00`, `-0.01`, `99999999.99`, zakázané `-0.00`, `020.45`); formátování offsetu kolem přechodu letního času; parsování všech variant odpovědí z dokumentace (potvrzení, chyba -1/3/7, kód 0 s varováními, `test="true"`).
- Podpis: ověření našeho podpisu nad vzorovou zprávou vlastním verifikátorem a shoda struktury s `CZ00000019.eet.v4.req.xml`; zpráva < 12 kB.
- Integrační proti Playgroundu s veřejnými testovacími certifikáty: ostrý i ověřovací mód, duplicita (stejná `Data` dvakrát → druhá označena), záporná částka, pověření, nabití/čerpání, varování 1 (EIČ ≠ CN), schválně rozbité XML → kód 3. Spouštět v CI s označením `@group playground` (servisní okno čtvrtek 20:00–06:00).
- Fronta: simulovaný výpadek (transport vyhodí timeout) → `Pending` → dispatcher → `Confirmed`; trvalá chyba → `needs_attention`.
- Obnova certifikátu: pouze proti `ca.test`/`ca.zkus`, až bude jasné, kde vývojář získá certifikát (viz otevřené otázky).

### B.8 Rizika a otevřené otázky

1. **Zákon zatím nebyl vyhlášen ve Sbírce.** Specifikace v1.2 vychází z vládního návrhu (tisk 189/0). Namespace v4 je stabilní, ale drobné změny (např. číselníky varování, minimální data) mohou přijít. Přihlásit se k vývojářskému newsletteru na eet.gov.cz.
2. **PKCS#12 legacy (3DES)** vs. OpenSSL 3 na hostingu klientů. Nutné otestovat na reálných PHP buildech (Debian, Alpine, Windows). Knihovna musí umět PEM jako primární formát a převod nabídnout jako nástroj.
3. **Ověřování podpisu odpovědi**: přibalit kořenové certifikáty I.CA a sledovat, zda se podpisový certifikát změní (dokument připouští). Při selhání verifikace nezahazovat POK, ale označit a eskalovat. *Zjištěno 8. 10. 2026:* Playground odpovědi na rozdíl od specifikace podepisuje (certifikát „NEOSTRE - playground prostredi EET“, O = GFŘ, vydaný I.CA Public CA/RSA 06/2022), takže verifikační cestu lze testovat už teď; server podepisuje `SignedInfo` včetně bílých znaků, při parsování odpovědi je nutné zachovat whitespace.
4. **Kód 8** – „technická chyba nebo chyba dat“ – není jasné, zda opakovat. Návrh: opakovat max. 3×, pak `needs_attention`. Ověřit u podpory.
5. **Testování obnovy certifikátu**: Playground CA neběží, certifikáty z Playgroundu nejsou vydané `ca.test` ani `ca.zkus`. Je třeba zjistit (epodpora@fs.gov.cz, předmět „Registrace vývojáře EET“), jak získat certifikát pro `ca.test.caeet.gov.cz`.
6. **Rate limity** nejsou publikovány (CA API vrací 429, EET endpoint neuvádí). Dispatcher musí limitovat souběh.
7. **Ochrana privátního klíče** u SaaS: klíče klientů šifrovat v DB (např. libsodium s klíčem aplikace) nebo vault; nikdy nelogovat `.p12`, hesla, JWT.
8. **Časové zóny**: servery často běží v UTC; `dat_trzby` se musí formátovat s offsetem ČR, jinak se správně zaeviduje, ale bude vypadat jinak než v dokladu. Dohodnout pravidlo (knihovna vždy převede do `Europe/Prague`).
9. **Zastoupení a pověření** – knihovna poskytne pole, ale aplikace musí vědět, který certifikát použít (vždy evidujícího). Dokumentovat tabulkou ze semináře.
10. **Rozhraní v5** někdy v budoucnu: držet URL/verzi jako konfiguraci, XSD přibalit s verzí v názvu.

### B.9 Navržené fáze

| fáze | obsah | výstup |
|---|---|---|
| 0 | tato specifikace, rozhodnutí o názvu balíčku a licenci (MIT), repozitář | `README`, `KONCEPT.md` |
| 1 | jádro: `Sale`, `Certificate`, `MessageBuilder`, `Signer`, `Transport`, `ResponseParser`, `Client`; unit testy; první úspěšný POK z Playgroundu | tag `0.1` |
| 2 | `Registrar`, fronta + dispatcher, audit, události, PDO/Nette Database úložiště | `0.2` |
| 3 | Nette DI extension, Tracy panel, console příkazy, dokumentace | `0.3` |
| 4 | `CertificateRenewer` (CA EET API), monitoring expirace | `0.4` |
| 5 | ověření proti produkci v přechodném režimu (od 1. 11. 2026) s reálným certifikátem jednoho klienta, ladění timeoutů | `1.0` před 1. 1. 2027 |

### B.10 Odkazy na oficiální soubory

Všechny na `https://eet.gov.cz/assets/cs/cmsmedia/pro-vyvojare/`:

- `EET_popis_rozhrani_v1.2.pdf` (CZ), `EET_popis_rozhrani_v1.2a_EN.pdf`
- `EETXMLSchema.xsd`, `EETServiceSOAP.wsdl`
- vzorové podepsané requesty `CZ00000019.eet.v4.req.xml`, `CZ683555118.eet.v4.req.xml`, `CZ8551015704.eet.v4.req.xml`
- `EET_pristupove_provozni_informace_playgr-3.pdf`, `EET_pristupove_provozni_informace_produk-3.pdf`
- `CAEET_Playground_2026_v1.zip` (testovací .p12 + CA), `ca_eet-root_cert-playground.crt`, `ca_eet-sub_cert-playground.crt`
- `ca_eet-root_prod.pem`, `ca_eet-sub_prod.pem`, `ca_eet-root_test.pem`, `ca_eet-sub_test.pem`, `ca_eet-root_zkus.pem`, `ca_eet-sub_zkus.pem`
- `CAEET_postupy_zadost_certifikat_v2.pdf`, `CAEET_postupy_instalace_certifikatu_v1.pdf`, `CAEET_certifikacni_politika_v1.pdf`, `CAEET_napoveda_webove_aplikace_v2.pdf`
- `caeetapi_jwt.zip` (OpenAPI 3.1 pro obnovu certifikátů)
- `EET2_Prezentace_Seminar_pro_vyvojare_23-.pdf`

Podpora: `epodpora@fs.gov.cz`, kontaktní formulář na eet.gov.cz, Playground i produkce.

---

## Stav implementace

- **8. 10. 2026 – fáze 1 hotová.** Jádro (`Sale`, `Amount`, `Certificate`, `MessageBuilder`, `Signer`, `SignatureVerifier`, `ResponseParser`, `CurlTransport`, `Client`), unit testy (Nette Tester), PHPStan level 8. Playground potvrdil ostrý i ověřovací mód, varování 1, opakované zaslání i storno. Názvy v API jsou anglické, mapování na XML atributy je v README.
- **12. 12. 2026 – fáze 2–4 hotové.** Načítání legacy PKCS#12 (RC2-40 + 3DES) v čistém PHP – OpenSSL 3 bez legacy provideru je neotevře (potvrzeno na PHP 8.4 / OpenSSL 3.0.16); `Registrar`, `Dispatcher`, `PdoStorage` (MySQL/MariaDB, SQLite) s auditem pokusů; `Eet2Extension` pro Nette DI; console příkazy `eet2:dispatch`, `eet2:status`, `eet2:verify`, `eet2:cert:renew`; `CertificateRenewer`. Playground potvrdil i průchod přes Registrar a Dispatcher. Proti návrhu chybí Tracy panel a PSR-14 události (jsou jen callbacky). **Neověřeno:** obnova certifikátu proti skutečné CA EET (jen proti simulované podle OpenAPI), `mysql.sql` na skutečné databázi, produkční endpoint s ostrým certifikátem (fáze 5).
- **12. 12. 2026 – Doctrine most.** `Eet2\Bridges\Doctrine`: `SaleEntity` a `AttemptEntity` jako `MappedSuperclass`, konkrétní entity si vytvoří aplikace ve svém adresáři; `DoctrineStorage` implementuje `SaleStorage` nad EntityManagerem (rezervace tržby jedním DQL UPDATE). Ověřeno proti ORM 3.6 na SQLite včetně průchodu Registrar → Dispatcher.
- **13. 12. 2026 – opravy po code review.** Parser odmítá odpovědi mimo schéma (potvrzení bez platného POK, chyba bez kódu, obojí zároveň) a vadné datum hlásí jako `ResponseException`; klient porovnává `uuid_zpravy` odpovědi s odeslaným. Neověřitelné potvrzení už tržbu nepotvrdí. Fronta: `SaleStorage::beginAttempt()` (zápis pokusu před odesláním, počet pokusů slouží jako verze záznamu) a `saveOutcome()` (výsledek + audit v jedné transakci, se zámkem řádku); nový sloupec `uncertain_attempts`. Lhůta 48 h se počítá v uplynulém čase. Existující instalace: `ALTER TABLE eet_sale ADD uncertain_attempts INT UNSIGNED NOT NULL DEFAULT 0`.
- **13. 12. 2026 – druhé kolo review.** `requeue()` jde přes novou atomickou `SaleStorage::requeue()` (jen ze stavu `rejected` a při nezměněném počtu pokusů), takže zastaralá kopie už neotevře potvrzenou tržbu. `DateTimeFormat::parse()` odmítá neexistující data a časy (31. února, 24:00), které PHP jinak tiše přepočítá.
- **13. 12. 2026 – třetí kolo review.** `Amount::fromFloat()` zaokrouhluje v desítkovém zápisu a odmítá nečísla; produkční klient odmítá testovací potvrzení; `Certificate` kontroluje shodu klíče s certifikátem; obnova přijme jen nástupce (stejné EIČ, delší platnost) a soubory mění atomicky pod zámkem s návratem při chybě; Doctrine most ukládá provozní časy v UTC (dřívější řádky jsou v místním čase); ověření podpisu je svázané s jediným SOAP Body; `saveOutcome()` používá savepoint ve vnější transakci a pozdní potvrzení nesnižuje počet pokusů; výjimky nesou `Exchange` pro audit; `ConfiguredClients` znovu načte vyměněný certifikát; přidán `ext-mbstring`. Testy procházejí na PHP 8.2–8.4; na 8.1 jen jádro (vývojové závislosti mostů vyžadují 8.2), opravena syntaxe entity nekompatibilní s 8.1.
- **13. 12. 2026 – čtvrté kolo review.** Doctrine most má vlastní typ sloupce `Eet2\Bridges\Doctrine\UtcDateTimeType` (registruje se sám při načtení entit), který UTC hodnotu čte přímo jako UTC – stock typ ji četl v místní zóně a při jarním přechodu posouval o hodinu. Soubor `.lock` u obnovy certifikátu se už nemaže. `ConfiguredClients` pozná výměnu certifikátu podle otisku obsahu. Testy nastavují `RANDFILE` pro generování klíčů.
