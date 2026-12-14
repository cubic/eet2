<?php

declare(strict_types=1);

use Eet2\Amount;
use Eet2\InvalidArgumentException;
use Eet2\Sale;
use Tester\Assert;

require __DIR__ . '/../bootstrap.php';


test('builds attributes in schema order with optional items omitted', function () {
	$sale = createSale(['eic' => 'CZ8551015704']);
	Assert::same([
		'eic_popl' => 'CZ8551015704',
		'id_jednotky' => '181',
		'id_pokl' => '00/2535/CN58',
		'porad_cis' => '#25/c-12/1A_2/2027',
		'dat_trzby' => '2027-01-07T22:01:00+01:00',
		'celk_trzba' => '87988.00',
	], $sale->toAttributes());
});


test('includes delegation and prepaid amounts when given', function () {
	$sale = createSale([
		'eic' => 'CZ8551015704',
		'delegatingEic' => 'CZ00000019',
		'multipleTaxpayers' => true,
		'prepaidAmount' => Amount::fromString('343.00'),
		'redeemedAmount' => Amount::fromString('237.00'),
	]);
	Assert::same([
		'eic_popl' => 'CZ8551015704',
		'eic_poverujiciho' => 'CZ00000019',
		'povereni_vice_popl' => 'true',
		'id_jednotky' => '181',
		'id_pokl' => '00/2535/CN58',
		'porad_cis' => '#25/c-12/1A_2/2027',
		'dat_trzby' => '2027-01-07T22:01:00+01:00',
		'celk_trzba' => '87988.00',
		'urceno_cerp_zuct' => '343.00',
		'cerp_zuct' => '237.00',
	], $sale->toAttributes());
});


test('requires EIC before building attributes and can fill it in later', function () {
	$sale = createSale();
	Assert::null($sale->eic);
	Assert::exception(fn() => $sale->toAttributes(), InvalidArgumentException::class);
	Assert::exception(fn() => $sale->getUniqueKey(), InvalidArgumentException::class);

	$withEic = $sale->withEic('CZ00000019');
	Assert::same('CZ00000019', $withEic->eic);
	Assert::same($sale->sequenceNumber, $withEic->sequenceNumber);
	Assert::same($sale->dateTime->getTimestamp(), $withEic->dateTime->getTimestamp());
});


test('computes the unique key as documented', function () {
	$sale = new Sale(
		sequenceNumber: '#135433c/11/2027',
		dateTime: new DateTimeImmutable('2027-01-09 16:45:36', new DateTimeZone('Europe/Prague')),
		totalAmount: Amount::fromString('3264.50'),
		unitId: 243,
		registerId: '24/A-6/Brno_2',
		eic: 'CZ00000019',
	);
	Assert::same('CZ00000019|243|24/A-6/Brno_2|#135433c/11/2027|2027-01-09T16:45:36+01:00|3264.50', $sale->getUniqueKey());
});


test('normalizes the sale time to Czech local time', function () {
	$sale = createSale(['dateTime' => new DateTimeImmutable('2027-07-01 10:00:00', new DateTimeZone('UTC'))]);
	Assert::same('Europe/Prague', $sale->dateTime->getTimezone()->getName());
	Assert::same('2027-07-01T12:00:00+02:00', $sale->withEic('CZ00000019')->toAttributes()['dat_trzby']);
});


test('validates identifiers', function () {
	Assert::exception(fn() => createSale(['sequenceNumber' => '']), InvalidArgumentException::class, 'Sequence number%a%');
	Assert::exception(fn() => createSale(['sequenceNumber' => str_repeat('1', 26)]), InvalidArgumentException::class);
	Assert::exception(fn() => createSale(['sequenceNumber' => 'č.1']), InvalidArgumentException::class);
	Assert::exception(fn() => createSale(['registerId' => str_repeat('a', 21)]), InvalidArgumentException::class, 'Register ID%a%');
	Assert::exception(fn() => createSale(['registerId' => 'POS*1']), InvalidArgumentException::class);
	Assert::exception(fn() => createSale(['unitId' => 0]), InvalidArgumentException::class, 'Unit ID%a%');
	Assert::exception(fn() => createSale(['unitId' => 1_000_000_000]), InvalidArgumentException::class);
	Assert::exception(fn() => createSale(['eic' => '12345678']), InvalidArgumentException::class, 'EIC%a%');
	Assert::exception(fn() => createSale(['eic' => 'CZ1234567']), InvalidArgumentException::class);
	Assert::exception(fn() => createSale(['delegatingEic' => 'SK12345678']), InvalidArgumentException::class);

	Assert::noError(fn() => createSale(['sequenceNumber' => '5a/A-q/5:22d_2 .,;#', 'registerId' => '5a/A-q/5:22d_2', 'unitId' => 999_999_999]));
});


test('creates a cancellation with negated amounts and current time', function () {
	$sale = createSale([
		'eic' => 'CZ00000019',
		'prepaidAmount' => Amount::fromString('100.00'),
		'redeemedAmount' => Amount::fromString('50.00'),
	]);
	$now = new DateTimeImmutable('2027-02-01 09:00:00', new DateTimeZone('Europe/Prague'));
	$storno = $sale->storno('S-1', $now);

	Assert::same('S-1', $storno->sequenceNumber);
	Assert::same('-87988.00', $storno->totalAmount->format());
	Assert::same('-100.00', $storno->prepaidAmount->format());
	Assert::same('-50.00', $storno->redeemedAmount->format());
	Assert::same('2027-02-01T09:00:00+01:00', $storno->toAttributes()['dat_trzby']);
	Assert::same('CZ00000019', $storno->eic);
	Assert::same(181, $storno->unitId);
});
