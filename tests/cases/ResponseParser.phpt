<?php

declare(strict_types=1);

use Eet2\Response\Confirmation;
use Eet2\Response\ErrorCode;
use Eet2\Response\Exchange;
use Eet2\Response\Rejection;
use Eet2\Response\WarningCode;
use Eet2\ResponseException;
use Eet2\Xml\ResponseParser;
use Tester\Assert;

require __DIR__ . '/../bootstrap.php';


function envelope(string $body): string
{
	return '<?xml version="1.0" encoding="UTF-8"?>'
		. '<soapenv:Envelope xmlns:soapenv="http://schemas.xmlsoap.org/soap/envelope/"><soapenv:Header/><soapenv:Body>'
		. '<tns:Odpoved xmlns:tns="http://fs.gov.cz/eet/schema/v4">' . $body . '</tns:Odpoved>'
		. '</soapenv:Body></soapenv:Envelope>';
}


test('parses a production confirmation', function () {
	$exchange = new Exchange('<req/>', '<res/>', '452ba7806a71df6100036b61', 0.123, 200);
	$response = (new ResponseParser)->parse(envelope(
		'<tns:Hlavicka uuid_zpravy="123e4567-e89b-42d3-a456-426655440000" dat_prij="2027-03-04T18:25:21+01:00"/>'
		. '<tns:Potvrzeni pok="987a6be5-6af5-44f3-b4fc-987654321000-02"/>',
	), $exchange);

	Assert::type(Confirmation::class, $response);
	Assert::true($response->isConfirmed());
	Assert::same('987a6be5-6af5-44f3-b4fc-987654321000-02', $response->pok);
	Assert::false($response->isFictitiousPok());
	Assert::same('123e4567-e89b-42d3-a456-426655440000', $response->uuid);
	Assert::same('2027-03-04T18:25:21+01:00', $response->receivedAt->format(DATE_ATOM));
	Assert::false($response->test);
	Assert::false($response->hasWarnings());
	Assert::same($exchange, $response->exchange);
});


test('parses a playground confirmation with warnings', function () {
	$response = (new ResponseParser)->parse(envelope(
		'<tns:Hlavicka uuid_zpravy="123e4567-e89b-42d3-a456-426655440000" dat_prij="2027-03-04T18:25:21+01:00"/>'
		. '<tns:Potvrzeni pok="987a6be5-6af5-44f3-b4fc-987654321000-ff" test="true"/>'
		. '<tns:Varovani kod_varov="1">EIC poplatnika v datove zprave se neshoduje s EIC
		v certifikatu</tns:Varovani>'
		. '<tns:Varovani kod_varov="2">Chybny format EIC poverujiciho poplatnika</tns:Varovani>',
	));

	Assert::type(Confirmation::class, $response);
	Assert::true($response->isFictitiousPok());
	Assert::true($response->test);
	Assert::count(2, $response->warnings);
	Assert::same(1, $response->warnings[0]->code);
	Assert::same(WarningCode::EicMismatch, $response->warnings[0]->getWarningCode());
	Assert::same('EIC poplatnika v datove zprave se neshoduje s EIC v certifikatu', $response->warnings[0]->message);
	Assert::same(WarningCode::InvalidDelegatingEic, $response->warnings[1]->getWarningCode());
});


test('parses a real Playground confirmation', function () {
	$response = (new ResponseParser)->parse(file_get_contents(FIXTURES_DIR . '/playground-confirmation.xml'));
	Assert::type(Confirmation::class, $response);
	Assert::same('6a1a075d-7643-4b39-914a-986a62bc31b7-ff', $response->pok);
	Assert::true($response->test);
	Assert::same('2026-10-08T23:16:33+02:00', $response->receivedAt->format(DATE_ATOM));
	Assert::false($response->hasWarnings());
});


test('parses critical errors', function () {
	$response = (new ResponseParser)->parse(envelope(
		'<tns:Hlavicka uuid_zpravy="123e4567-e89b-42d3-a456-426655440000" dat_odmit="2027-03-04T18:25:21+01:00"/>'
		. '<tns:Chyba kod="7">Datova zprava je prilis velka</tns:Chyba>',
	));
	Assert::type(Rejection::class, $response);
	Assert::false($response->isConfirmed());
	Assert::same(7, $response->code);
	Assert::same(ErrorCode::MessageTooLarge, $response->getErrorCode());
	Assert::same('Datova zprava je prilis velka', $response->message);
	Assert::same('2027-03-04T18:25:21+01:00', $response->rejectedAt->format(DATE_ATOM));
	Assert::false($response->isRetryable());
	Assert::false($response->isVerificationSuccess());
	Assert::false($response->test);

	$response = (new ResponseParser)->parse(envelope(
		'<tns:Hlavicka dat_odmit="2027-03-04T18:25:21+01:00"/>'
		. '<tns:Chyba kod="3">XML zprava nevyhovela kontrole XML schematu</tns:Chyba>',
	));
	Assert::null($response->uuid);
	Assert::same(ErrorCode::SchemaViolation, $response->getErrorCode());
});


test('classifies temporary and unknown errors as retryable', function () {
	$response = (new ResponseParser)->parse(envelope(
		'<tns:Hlavicka dat_odmit="2027-03-04T18:25:21+01:00"/>'
		. '<tns:Chyba kod="-1">Docasna technicka chyba zpracovani - odeslete prosim
		datovou zpravu pozdeji</tns:Chyba>',
	));
	Assert::same(ErrorCode::TemporaryFailure, $response->getErrorCode());
	Assert::true($response->isRetryable());
	Assert::same('Docasna technicka chyba zpracovani - odeslete prosim datovou zpravu pozdeji', $response->message);

	$unknownNegative = (new ResponseParser)->parse(envelope('<tns:Hlavicka/><tns:Chyba kod="-42">x</tns:Chyba>'));
	Assert::null($unknownNegative->getErrorCode());
	Assert::true($unknownNegative->isRetryable());

	$unknownPositive = (new ResponseParser)->parse(envelope('<tns:Hlavicka/><tns:Chyba kod="42">x</tns:Chyba>'));
	Assert::false($unknownPositive->isRetryable());

	$processing = (new ResponseParser)->parse(envelope('<tns:Hlavicka/><tns:Chyba kod="8">x</tns:Chyba>'));
	Assert::true($processing->isRetryable());
});


test('parses verification mode success with warnings', function () {
	$response = (new ResponseParser)->parse(envelope(
		'<tns:Hlavicka uuid_zpravy="123e4567-e89b-42d3-a456-426655440000" dat_odmit="2027-03-04T18:25:21+01:00"/>'
		. '<tns:Chyba kod="0" test="true">Datovou zpravu evidovane trzby v overovacim modu se podarilo zpracovat</tns:Chyba>'
		. '<tns:Varovani kod_varov="5">id_jednotky neodpovida formatem pridelenemu c. evidencni jednotky</tns:Varovani>',
	));
	Assert::type(Rejection::class, $response);
	Assert::true($response->isVerificationSuccess());
	Assert::true($response->test);
	Assert::false($response->isRetryable());
	Assert::count(1, $response->warnings);
	Assert::same(WarningCode::SaleFarInPast, $response->warnings[0]->getWarningCode());
});


test('reports SOAP faults and malformed responses', function () {
	Assert::exception(
		fn() => (new ResponseParser)->parse('<?xml version="1.0"?><soapenv:Envelope xmlns:soapenv="http://schemas.xmlsoap.org/soap/envelope/"><soapenv:Body><soapenv:Fault><faultcode>soapenv:Client</faultcode><faultstring>Signature check failed</faultstring></soapenv:Fault></soapenv:Body></soapenv:Envelope>'),
		ResponseException::class,
		'SOAP fault: Signature check failed',
	);
	Assert::exception(fn() => (new ResponseParser)->parse('<html>502 Bad Gateway'), ResponseException::class, 'The response is not a well-formed XML document.');
	Assert::exception(fn() => (new ResponseParser)->parse(''), ResponseException::class, 'The response is not a well-formed XML document.');
	Assert::exception(fn() => (new ResponseParser)->parse('<x/>'), ResponseException::class, 'The response does not contain an Odpoved element.');
	Assert::exception(fn() => (new ResponseParser)->parse(envelope('<tns:Hlavicka/>')), ResponseException::class, 'The response contains neither Potvrzeni nor Chyba.');
});


test('refuses replies violating the schema instead of guessing', function () {
	$parser = new ResponseParser;
	$header = '<tns:Hlavicka uuid_zpravy="03965780-6457-4842-bd80-5f9195c0b8c8" dat_prij="2027-01-07T22:01:05+01:00"/>';
	$pok = '987a6be5-6af5-44f3-b4fc-987654321000-ff';
	Assert::exception(fn() => $parser->parse(envelope("$header<tns:Potvrzeni/>")), ResponseException::class, 'The confirmation does not contain a valid POK.');
	Assert::exception(fn() => $parser->parse(envelope("$header<tns:Potvrzeni pok=\"abc\"/>")), ResponseException::class, 'The confirmation does not contain a valid POK.');
	Assert::exception(fn() => $parser->parse(envelope('<tns:Hlavicka/><tns:Chyba/>')), ResponseException::class, 'The rejection does not contain a valid error code.');
	Assert::exception(fn() => $parser->parse(envelope('<tns:Hlavicka/><tns:Chyba kod="x">Chyba</tns:Chyba>')), ResponseException::class, 'The rejection does not contain a valid error code.');
	Assert::exception(
		fn() => $parser->parse(envelope("$header<tns:Potvrzeni pok=\"$pok\"/><tns:Chyba kod=\"5\">Chyba</tns:Chyba>")),
		ResponseException::class,
		'The response contains both Potvrzeni and Chyba.',
	);
});


test('reports invalid dates as a fault of the reply', function () {
	$parser = new ResponseParser;
	$pok = '987a6be5-6af5-44f3-b4fc-987654321000-ff';
	foreach (['bad', '2026-99-99T12:00:00+01:00'] as $date) {
		$e = Assert::exception(
			fn() => $parser->parse(envelope("<tns:Hlavicka dat_prij=\"$date\"/><tns:Potvrzeni pok=\"$pok\"/>")),
			ResponseException::class,
			"The response contains an invalid date-time '$date'.",
		);
		Assert::type(Eet2\InvalidArgumentException::class, $e->getPrevious());
		Assert::exception(
			fn() => $parser->parse(envelope("<tns:Hlavicka dat_odmit=\"$date\"/><tns:Chyba kod=\"5\">Chyba</tns:Chyba>")),
			ResponseException::class,
			"The response contains an invalid date-time '$date'.",
		);
	}
});
