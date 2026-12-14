<?php

declare(strict_types=1);

use Eet2\Amount;
use Eet2\InvalidArgumentException;
use Tester\Assert;

require __DIR__ . '/../bootstrap.php';


test('formats amounts according to the schema mask', function () {
	Assert::same('250.00', Amount::fromHalere(25000)->format());
	Assert::same('-187.20', Amount::fromHalere(-18720)->format());
	Assert::same('0.56', Amount::fromHalere(56)->format());
	Assert::same('0.00', Amount::fromHalere(0)->format());
	Assert::same('-0.01', Amount::fromHalere(-1)->format());
	Assert::same('99999999.99', Amount::fromHalere(9_999_999_999)->format());
	Assert::same('-99999999.99', Amount::fromHalere(-9_999_999_999)->format());
	Assert::same('20.45', (string) Amount::fromHalere(2045));
});


test('parses decimal strings in Czech and English notation', function () {
	Assert::same(2045, Amount::fromString('20.45')->toHalere());
	Assert::same(2045, Amount::fromString('20,45')->toHalere());
	Assert::same(123_456_00, Amount::fromString('123 456,00')->toHalere());
	Assert::same(123_456_00, Amount::fromString("123\u{A0}456.00")->toHalere());
	Assert::same(20, Amount::fromString('0.20')->toHalere());
	Assert::same(1050, Amount::fromString('10.5')->toHalere());
	Assert::same(-10000, Amount::fromString('-100')->toHalere());
	Assert::same(0, Amount::fromString('-0.00')->toHalere());
	Assert::same('0.00', Amount::fromString('-0.00')->format());
	Assert::same('20.45', Amount::fromString('020.45')->format());
});


test('rejects malformed strings and values out of range', function () {
	Assert::exception(fn() => Amount::fromString('.20'), InvalidArgumentException::class);
	Assert::exception(fn() => Amount::fromString('1.234'), InvalidArgumentException::class);
	Assert::exception(fn() => Amount::fromString('abc'), InvalidArgumentException::class);
	Assert::exception(fn() => Amount::fromString('100000000.00'), InvalidArgumentException::class);
	Assert::exception(fn() => Amount::fromHalere(10_000_000_000), InvalidArgumentException::class);
});


test('converts from float and generic values', function () {
	Assert::same(1999, Amount::fromFloat(19.99)->toHalere());
	Assert::same(1, Amount::fromFloat(0.005)->toHalere());
	Assert::same(-1, Amount::fromFloat(-0.005)->toHalere());
	Assert::same(50000, Amount::from(500)->toHalere());
	Assert::same(5050, Amount::from(50.5)->toHalere());
	Assert::same(5050, Amount::from('50,50')->toHalere());
	$amount = Amount::fromHalere(1);
	Assert::same($amount, Amount::from($amount));
});


test('negates and classifies amounts', function () {
	$amount = Amount::fromHalere(12345);
	Assert::same(-12345, $amount->negate()->toHalere());
	Assert::true($amount->negate()->isNegative());
	Assert::false($amount->isNegative());
	Assert::true(Amount::fromHalere(0)->isZero());
	Assert::same(123.45, $amount->toFloat());
});


test('rounds floats in their decimal notation, half away from zero', function () {
	$cases = [
		'1.01' => 1.005, '10.08' => 10.075, '-1.01' => -1.005, '2.68' => 2.675, '20.00' => 19.995, '0.29' => 0.285,
		'1.00' => 1.0049, '0.30' => 0.1 + 0.2, '99999999.99' => 99999999.99, '99999999.01' => 99999999.005, '-0.01' => -0.005,
		'0.00' => 0.004, '1234.57' => 1234.565, '8.16' => 8.155,
	];
	foreach ($cases as $expected => $value) {
		Assert::same((string) $expected, Amount::fromFloat($value)->format(), "value $value");
	}
});


test('refuses numbers that are not amounts', function () {
	foreach ([NAN, INF, -INF, 1e40, -1e40, 100_000_000.0, 99999999.999] as $value) {
		Assert::exception(fn() => Amount::fromFloat($value), InvalidArgumentException::class);
		Assert::exception(fn() => Amount::from($value), InvalidArgumentException::class);
	}

	Assert::exception(fn() => Amount::from(100_000_000), InvalidArgumentException::class);
	Assert::exception(fn() => Amount::from(PHP_INT_MAX), InvalidArgumentException::class);
	Assert::exception(fn() => Amount::from(PHP_INT_MIN), InvalidArgumentException::class);
	Assert::exception(fn() => Amount::fromString('99999999999999999999999999.00'), InvalidArgumentException::class);
	Assert::exception(fn() => Amount::fromString('100000000.00'), InvalidArgumentException::class);
	Assert::same('99999999.99', Amount::fromString('0099999999.99')->format());
	Assert::same('99999999.00', Amount::from(99_999_999)->format());
});
