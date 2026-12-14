<?php

declare(strict_types=1);

require __DIR__ . '/../vendor/autoload.php';

// optional autoloader with packages needed by the bridges when they are not installed here
if (getenv('EET2_EXTRA_AUTOLOAD')) {
	require getenv('EET2_EXTRA_AUTOLOAD');
}

Tester\Environment::setup();
Tester\Environment::setupFunctions();
date_default_timezone_set('Europe/Prague');

// OpenSSL needs a writable file for its random state when keys are generated in tests
putenv('RANDFILE=' . sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'eet2-tests.rnd');

define('FIXTURES_DIR', __DIR__ . '/fixtures');
define('SAMPLES_DIR', __DIR__ . '/../resources/samples');

/** password of the public Playground test certificates */
define('PLAYGROUND_P12_PASSWORD', trim(file_get_contents(FIXTURES_DIR . '/password_pokladni_cert_playground.txt')));


function loadPlaygroundCertificate(string $eic = 'CZ00000019'): Eet2\Certificate\Certificate
{
	return Eet2\Certificate\Certificate::fromPkcs12File(FIXTURES_DIR . "/CA_EET-Playground-$eic.p12", PLAYGROUND_P12_PASSWORD);
}


function createSale(array $overrides = []): Eet2\Sale
{
	$args = $overrides + [
		'sequenceNumber' => '#25/c-12/1A_2/2027',
		'dateTime' => new DateTimeImmutable('2027-01-07 22:01:00', new DateTimeZone('Europe/Prague')),
		'totalAmount' => Eet2\Amount::fromString('87988.00'),
		'unitId' => 181,
		'registerId' => '00/2535/CN58',
	];
	return new Eet2\Sale(...$args);
}
