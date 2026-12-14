# Konfigurace

[← README](../README.md)

## Nette DI

```neon
extensions:
	eet2: Eet2\Bridges\NetteDI\Eet2Extension

eet2:
	environment: production
	profiles:
		default:
			certificate: %appDir%/../secrets/eet.p12
			password: %eetPassword%
	storage: Eet2\Queue\PdoStorage(@pdo)
```

### Všechny volby

| volba | výchozí | význam |
|---|---|---|
| `environment` | `production` | `production` nebo `playground` |
| `profiles` | – | poplatníci a jejich certifikáty, viz níže |
| `storage` | `null` | služba úložiště fronty; bez ní se zaregistruje jen `ClientProvider` a obnova certifikátů |
| `timeout` | `5.0` | limit na odpověď EET v sekundách |
| `connectTimeout` | `2.0` | limit na navázání spojení v sekundách |
| `verifyResponseSignature` | `true` | ověřování podpisu potvrzení; vypínejte jen pro ladění |
| `logger` | `null` | služba `Psr\Log\LoggerInterface` |
| `retry.initialDelay` | `60` | sekundy před druhým pokusem; s každým dalším se zdvojnásobí |
| `retry.maxDelay` | `1800` | nejdelší rozestup mezi pokusy v sekundách |
| `retry.uncertainLimit` | `3` | po kolika nejednoznačných odpovědích se tržba zamítne |
| `queueOnly` | `false` | `register()` tržbu jen uloží, odesílá až dispatcher |
| `storeXml` | `true` | ukládání odeslaného a přijatého XML do auditu |
| `certificateAuthorityUrl` | podle prostředí | adresa API CA EET pro obnovu certifikátů |
| `commands` | `true` | registrace console příkazů |

### Profily

Profil je jeden poplatník s jedním certifikátem. Stačí cesta, nebo struktura s heslem a případně odděleným klíčem:

```neon
eet2:
	profiles:
		default: %appDir%/../secrets/eet.pem               # PEM s nešifrovaným klíčem
		firmaB:
			certificate: %appDir%/../secrets/firma-b.p12   # PKCS#12 nebo PEM
			password: %eetPasswordB%
		firmaC:
			certificate: %appDir%/../secrets/firma-c.crt
			privateKey: %appDir%/../secrets/firma-c.key    # klíč v samostatném souboru
			password: %eetPasswordC%                       # heslo ke klíči
```

Profil se volí při registraci: `$registrar->register($sale, 'order-1', profile: 'firmaB')`. Certifikát se čte
až při prvním použití profilu, takže chybějící soubor neshodí start aplikace. Soubory s certifikáty a hesla
držte mimo webový kořen a mimo repozitář.

### Úložiště

```neon
eet2:
	storage: Eet2\Queue\PdoStorage(@pdo)
	# nebo
	storage: Eet2\Bridges\Doctrine\DoctrineStorage(saleClass: App\Entity\EetSale, attemptClass: App\Entity\EetAttempt)
```

U Doctrine s Nettrine nezapomeňte na mapování nadtříd knihovny:

```neon
nettrine.orm:
	managers:
		default:
			mapping:
				Eet2:
					directories: [%appDir%/../vendor/eet2/client/src/Bridges/Doctrine]
					namespace: Eet2\Bridges\Doctrine
```

### Registrované služby

`Eet2\ClientProvider` (`ConfiguredClients`), `Eet2\Certificate\CertificateRenewer` a s úložištěm také
`Eet2\Queue\SaleStorage`, `Eet2\Registrar` a `Eet2\Dispatcher`. Všechny jdou získat autowiringem.

## Console příkazy

Vyžadují `symfony/console`; v Nette je zpřístupní například `contributte/console`.

| příkaz | účel |
|---|---|
| `eet2:dispatch` | odešle čekající tržby; do cronu každou minutu |
| `eet2:status` | stav fronty a certifikátů |
| `eet2:verify <id_jednotky> [id_pokl]` | zkušební zpráva v ověřovacím módu, nic se neeviduje |
| `eet2:cert:renew` | obnoví certifikáty, kterým brzy skončí platnost; do cronu jednou denně |

- `eet2:dispatch --limit=100 --time=50` – nejvyšší počet tržeb v jednom běhu a čas v sekundách, po kterém se už
  nezačíná další. Výchozí hodnoty odpovídají spouštění každou minutu.
- `eet2:status` končí kódem 1, když je ve frontě zamítnutá tržba, tržba po lhůtě 48 hodin, certifikát končí
  do 21 dnů nebo nejde načíst. Hodí se pro dohled.
- `eet2:verify 24 POS-1 --profile=firmaB` – ověří certifikát, spojení i číslo jednotky.
- `eet2:cert:renew --days=21 --profile=firmaB`

## Bez frameworku

```php
$clients = new Eet2\ConfiguredClients(
	[
		'default' => ['certificate' => '/secrets/eet.p12', 'password' => $password],
		'firmaB' => '/secrets/firma-b.pem',
	],
	Eet2\Environment::Production,
	new Eet2\Transport\CurlTransport(timeout: 5.0, connectTimeout: 2.0),
	$logger,                                  // Psr\Log\LoggerInterface, volitelně
);

$registrar = new Eet2\Registrar(
	$clients,
	new Eet2\Queue\PdoStorage($pdo),
	initialDelay: 60,
	maxDelay: 1800,
	uncertainLimit: 3,
	queueOnly: false,
	logger: $logger,
	storeXml: true,
);
```

Cron skript pak jen zavolá `(new Eet2\Dispatcher($registrar))->run()`.

## Pověření a více poplatníků

- **Evidence v pověření:** tržbu posílá pověřený poplatník svým certifikátem a v `Sale` uvede
  `delegatingEic` – EIČ toho, komu tržba náleží.
- **Tržba náležející více poplatníkům:** `multipleTaxpayers: true`.
- **Více poplatníků v jedné aplikaci:** každý má vlastní profil s vlastním certifikátem.

## Vlastní transport

Odesílání jde přes rozhraní `Eet2\Transport\Transport` s jedinou metodou `post()`. Vlastní implementací
napojíte jiného HTTP klienta nebo proxy; když odpověď nedorazí, musí vyhodit `Eet2\TransportException`.
Stejně tak `CertificateRenewer` přijímá vlastní `Eet2\Transport\HttpClient`.

## Logování

Knihovna loguje přes PSR-3: potvrzení na úrovni `info`, zamítnutí `warning`, výpadky a neplatné odpovědi
`error`, a když se nepodaří uložit výsledek pokusu, `critical`. Do logu jde číslo dokladu, UUID zprávy,
POK a identifikátor transakce; osobní údaje zákazníků knihovna nezpracovává.
