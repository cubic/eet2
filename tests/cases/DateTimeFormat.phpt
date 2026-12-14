<?php

declare(strict_types=1);

use Eet2\DateTimeFormat;
use Eet2\InvalidArgumentException;
use Tester\Assert;

require __DIR__ . '/../bootstrap.php';


test('formats Czech winter and summer time with the proper offset', function () {
	$winter = new DateTimeImmutable('2027-01-09 04:25:28', new DateTimeZone('Europe/Prague'));
	Assert::same('2027-01-09T04:25:28+01:00', DateTimeFormat::format($winter));

	$summer = new DateTimeImmutable('2027-06-09 05:25:28', new DateTimeZone('Europe/Prague'));
	Assert::same('2027-06-09T05:25:28+02:00', DateTimeFormat::format($summer));
});


test('normalizes UTC and foreign zones to Czech local time and drops microseconds', function () {
	$utc = new DateTimeImmutable('2027-01-09 03:25:28.123456', new DateTimeZone('UTC'));
	$normalized = DateTimeFormat::normalize($utc);
	Assert::same('2027-01-09T04:25:28+01:00', DateTimeFormat::format($normalized));
	Assert::same('000000', $normalized->format('u'));

	$mutable = new DateTime('2027-06-09 03:25:28', new DateTimeZone('UTC'));
	Assert::same('2027-06-09T05:25:28+02:00', DateTimeFormat::format(DateTimeFormat::normalize($mutable)));
});


test('normalization across the DST transition keeps the instant', function () {
	$beforeSwitch = new DateTimeImmutable('2027-03-28 00:59:59', new DateTimeZone('UTC'));
	Assert::same('2027-03-28T01:59:59+01:00', DateTimeFormat::format(DateTimeFormat::normalize($beforeSwitch)));
	$afterSwitch = $beforeSwitch->modify('+1 second');
	Assert::same('2027-03-28T03:00:00+02:00', DateTimeFormat::format(DateTimeFormat::normalize($afterSwitch)));
});


test('parses values returned by the server', function () {
	$parsed = DateTimeFormat::parse('2027-03-04T18:25:21+01:00');
	Assert::same('2027-03-04T18:25:21+01:00', DateTimeFormat::format($parsed));
	Assert::same('2026-07-01T09:02:18+00:00', DateTimeFormat::format(DateTimeFormat::parse('2026-07-01T09:02:18Z')));
	Assert::exception(fn() => DateTimeFormat::parse('2027-03-04 18:25:21'), InvalidArgumentException::class);
	Assert::exception(fn() => DateTimeFormat::parse('2027-03-04T18:25:21'), InvalidArgumentException::class);
});


test('refuses well-formed but impossible values', function () {
	Assert::exception(fn() => DateTimeFormat::parse('2026-99-99T12:00:00+01:00'), InvalidArgumentException::class, "Invalid date-time '2026-99-99T12:00:00+01:00'.");
});


test('refuses dates and times that do not exist', function () {
	Assert::exception(fn() => DateTimeFormat::parse('2026-02-31T12:00:00+01:00'), InvalidArgumentException::class, "Invalid date-time '2026-02-31T12:00:00+01:00'.");
	Assert::exception(fn() => DateTimeFormat::parse('2026-01-01T24:00:00+01:00'), InvalidArgumentException::class);
	Assert::exception(fn() => DateTimeFormat::parse('2026-01-01T12:60:00Z'), InvalidArgumentException::class);
	Assert::same('2028-02-29T23:59:59+01:00', DateTimeFormat::format(DateTimeFormat::parse('2028-02-29T23:59:59+01:00')));
});
