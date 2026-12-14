<?php

declare(strict_types=1);

use Eet2\Amount;
use Eet2\InvalidArgumentException;
use Eet2\Xml\MessageBuilder;
use Tester\Assert;

require __DIR__ . '/../bootstrap.php';


test('builds the envelope matching the documented example', function () {
	$sale = createSale([
		'eic' => 'CZ8551015704',
		'delegatingEic' => 'CZ00000019',
		'multipleTaxpayers' => true,
		'prepaidAmount' => Amount::fromString('343.00'),
		'redeemedAmount' => Amount::fromString('237.00'),
	]);
	$builder = new MessageBuilder;
	$document = $builder->build(
		$sale,
		'e23e5a5a-08d7-4a08-844d-2b6c6b60621d',
		new DateTimeImmutable('2027-01-08 21:19:40', new DateTimeZone('Europe/Prague')),
	);

	Assert::same(
		'<?xml version="1.0" encoding="UTF-8"?>' . "\n"
		. '<soapenv:Envelope xmlns:soapenv="http://schemas.xmlsoap.org/soap/envelope/" xmlns:v4="http://fs.gov.cz/eet/schema/v4">'
		. '<soapenv:Header/>'
		. '<soapenv:Body>'
		. '<v4:Trzba>'
		. '<v4:Hlavicka uuid_zpravy="e23e5a5a-08d7-4a08-844d-2b6c6b60621d" dat_odesl="2027-01-08T21:19:40+01:00" prvni_zaslani="true"/>'
		. '<v4:Data eic_popl="CZ8551015704" eic_poverujiciho="CZ00000019" povereni_vice_popl="true" id_jednotky="181" id_pokl="00/2535/CN58" porad_cis="#25/c-12/1A_2/2027" dat_trzby="2027-01-07T22:01:00+01:00" celk_trzba="87988.00" urceno_cerp_zuct="343.00" cerp_zuct="237.00"/>'
		. '</v4:Trzba>'
		. '</soapenv:Body>'
		. '</soapenv:Envelope>' . "\n",
		$document->saveXML(),
	);
	Assert::noError(fn() => $builder->validateSchema($document));
});


test('sets repeat and verification flags', function () {
	$document = (new MessageBuilder)->build(
		createSale(['eic' => 'CZ00000019']),
		MessageBuilder::generateUuid(),
		new DateTimeImmutable,
		firstAttempt: false,
		verificationMode: true,
	);
	$header = $document->getElementsByTagNameNS(MessageBuilder::Namespace, 'Hlavicka')->item(0);
	Assert::same('false', $header->getAttribute('prvni_zaslani'));
	Assert::same('true', $header->getAttribute('overeni'));
});


test('rejects invalid UUID', function () {
	Assert::exception(
		fn() => (new MessageBuilder)->build(createSale(['eic' => 'CZ00000019']), 'not-a-uuid', new DateTimeImmutable),
		InvalidArgumentException::class,
		"Message UUID 'not-a-uuid' is not a valid UUID.",
	);
});


test('generates RFC 4122 version 4 UUIDs accepted by the schema', function () {
	for ($i = 0; $i < 50; $i++) {
		$uuid = MessageBuilder::generateUuid();
		Assert::match('~^[0-9a-f]{8}-[0-9a-f]{4}-4[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$~', $uuid);
	}

	Assert::notSame(MessageBuilder::generateUuid(), MessageBuilder::generateUuid());
});


test('schema validation reports violations', function () {
	$document = (new MessageBuilder)->build(createSale(['eic' => 'CZ00000019']), MessageBuilder::generateUuid(), new DateTimeImmutable);
	$data = $document->getElementsByTagNameNS(MessageBuilder::Namespace, 'Data')->item(0);
	$data->setAttribute('celk_trzba', '020.45');
	Assert::exception(
		fn() => (new MessageBuilder)->validateSchema($document),
		InvalidArgumentException::class,
		'The data message does not conform to the XML schema:%a%',
	);

	$data->removeAttribute('celk_trzba');
	Assert::exception(fn() => (new MessageBuilder)->validateSchema($document), InvalidArgumentException::class);

	Assert::exception(fn() => (new MessageBuilder)->validateSchema(new DOMDocument), InvalidArgumentException::class, 'The envelope does not contain a Trzba element.');
});
