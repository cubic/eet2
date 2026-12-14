<?php

declare(strict_types=1);

use Eet2\CertificateException;
use Eet2\Client;
use Eet2\Environment;
use Eet2\Response\Confirmation;
use Eet2\Response\Rejection;
use Eet2\ResponseException;
use Eet2\Transport\HttpResponse;
use Eet2\Transport\Transport;
use Eet2\TransportException;
use Eet2\Xml\MessageBuilder;
use Eet2\Xml\SignatureVerifier;
use Psr\Log\AbstractLogger;
use Tester\Assert;

require __DIR__ . '/../bootstrap.php';


final class FakeTransport implements Transport
{
	public ?string $url = null;
	public ?string $body = null;
	public array $headers = [];


	public function __construct(
		private HttpResponse|TransportException $result,
	) {
	}


	public function post(string $url, string $body, array $headers): HttpResponse
	{
		[$this->url, $this->body, $this->headers] = [$url, $body, $headers];
		if ($this->result instanceof TransportException) {
			throw $this->result;
		}

		// replies prepared with EchoUuid answer with the UUID of the request
		return preg_match('~uuid_zpravy="([^"]+)"~', $body, $m)
			? new HttpResponse($this->result->statusCode, $this->result->headers, str_replace(EchoUuid, $m[1], $this->result->body))
			: $this->result;
	}
}

const EchoUuid = '00000000-0000-4000-8000-000000000000';


final class MemoryLogger extends AbstractLogger
{
	public array $records = [];


	public function log($level, string|Stringable $message, array $context = []): void
	{
		$this->records[] = [$level, (string) $message, $context];
	}
}


function confirmationXml(string $uuid, string $pok = '987a6be5-6af5-44f3-b4fc-987654321000-ff', bool $test = true): string
{
	return '<?xml version="1.0" encoding="UTF-8"?><soapenv:Envelope xmlns:soapenv="http://schemas.xmlsoap.org/soap/envelope/"><soapenv:Header/><soapenv:Body>'
		. '<tns:Odpoved xmlns:tns="http://fs.gov.cz/eet/schema/v4">'
		. "<tns:Hlavicka uuid_zpravy=\"$uuid\" dat_prij=\"2027-03-04T18:25:21+01:00\"/>"
		. "<tns:Potvrzeni pok=\"$pok\"" . ($test ? ' test="true"' : '') . '/>'
		. '</tns:Odpoved></soapenv:Body></soapenv:Envelope>';
}


test('sends a signed message with the proper headers and returns the confirmation', function () {
	$uuid = '03965780-6457-4842-bd80-5f9195c0b8c8';
	$transport = new FakeTransport(new HttpResponse(200, ['x-global-transaction-id' => 'abc123'], confirmationXml($uuid)));
	$logger = new MemoryLogger;
	$client = new Client(loadPlaygroundCertificate(), Environment::Playground, $transport, $logger);

	$response = $client->send(createSale(), uuid: $uuid);

	Assert::type(Confirmation::class, $response);
	Assert::same('https://pg.trzbyeet.gov.cz/eet/services/EETServiceSOAP/v4', $transport->url);
	Assert::same(['Content-Type' => 'text/xml; charset=utf-8', 'SOAPAction' => 'http://fs.gov.cz/eet/OdeslaniTrzby'], $transport->headers);
	Assert::match('%A%eic_popl="CZ00000019"%A%', $transport->body);
	Assert::match('%A%uuid_zpravy="' . $uuid . '"%A%', $transport->body);
	Assert::same('abc123', $response->exchange->transactionId);
	Assert::same($transport->body, $response->exchange->requestXml);
	Assert::same(200, $response->exchange->httpStatus);
	Assert::true($response->isFictitiousPok());

	$confirmed = $logger->records[1]; // [0] is the notice about the unsigned Playground reply
	Assert::same('info', $confirmed[0]);
	Assert::same('EET sale confirmed', $confirmed[1]);
	Assert::same('abc123', $confirmed[2]['transactionId']);
});


test('fills in EIC from the certificate but keeps an explicit one', function () {
	$transport = new FakeTransport(new HttpResponse(200, [], confirmationXml(EchoUuid)));
	$client = new Client(loadPlaygroundCertificate('CZ8551015704'), Environment::Playground, $transport);
	$client->send(createSale(['eic' => 'CZ00000019']));
	Assert::match('%A%eic_popl="CZ00000019"%A%', $transport->body);

	$client->send(createSale());
	Assert::match('%A%eic_popl="CZ8551015704"%A%', $transport->body);
});


test('marks repeated attempts and verification mode', function () {
	$transport = new FakeTransport(new HttpResponse(200, [], confirmationXml(EchoUuid)));
	$client = new Client(loadPlaygroundCertificate(), Environment::Playground, $transport);
	$client->send(createSale(), firstAttempt: false, verificationMode: true);
	Assert::match('%A%prvni_zaslani="false" overeni="true"%A%', $transport->body);
});


test('returns rejections and logs them', function () {
	$xml = '<?xml version="1.0"?><soapenv:Envelope xmlns:soapenv="http://schemas.xmlsoap.org/soap/envelope/"><soapenv:Body>'
		. '<tns:Odpoved xmlns:tns="http://fs.gov.cz/eet/schema/v4"><tns:Hlavicka dat_odmit="2027-03-04T18:25:21+01:00"/><tns:Chyba kod="-1">Docasna technicka chyba</tns:Chyba></tns:Odpoved>'
		. '</soapenv:Body></soapenv:Envelope>';
	$logger = new MemoryLogger;
	$client = new Client(loadPlaygroundCertificate(), Environment::Playground, new FakeTransport(new HttpResponse(200, [], $xml)), $logger);
	$response = $client->send(createSale());
	Assert::type(Rejection::class, $response);
	Assert::true($response->isRetryable());
	Assert::same('warning', $logger->records[0][0]);
	Assert::same('EET sale rejected: -1 Docasna technicka chyba', $logger->records[0][1]);
});


test('propagates transport failures', function () {
	$logger = new MemoryLogger;
	$client = new Client(loadPlaygroundCertificate(), Environment::Playground, new FakeTransport(new TransportException('timed out', timeout: true)), $logger);
	$e = Assert::exception(fn() => $client->send(createSale()), TransportException::class, 'timed out');
	Assert::true($e->isTimeout());
	Assert::same('error', $logger->records[0][0]);
});


test('turns HTTP 5xx without a SOAP body into a transport failure', function () {
	$client = new Client(loadPlaygroundCertificate(), Environment::Playground, new FakeTransport(new HttpResponse(503, [], '<html>Service Unavailable</html>')));
	$e = Assert::exception(fn() => $client->send(createSale()), TransportException::class, 'The EET server responded with HTTP 503.');
	Assert::same(503, $e->getCode());
	Assert::type(ResponseException::class, $e->getPrevious());
});


test('reports SOAP faults as response exceptions', function () {
	$fault = '<?xml version="1.0"?><soapenv:Envelope xmlns:soapenv="http://schemas.xmlsoap.org/soap/envelope/"><soapenv:Body><soapenv:Fault><faultstring>Bad signature</faultstring></soapenv:Fault></soapenv:Body></soapenv:Envelope>';
	$client = new Client(loadPlaygroundCertificate(), Environment::Playground, new FakeTransport(new HttpResponse(500, [], $fault)));
	$e = Assert::exception(fn() => $client->send(createSale()), Eet2\SoapFaultException::class, 'SOAP fault: Bad signature');
	Assert::same('Bad signature', $e->faultString);
});


test('requires a signed confirmation in production and exposes the POK on failure', function () {
	$uuid = MessageBuilder::generateUuid();
	$transport = new FakeTransport(new HttpResponse(200, [], confirmationXml($uuid)));
	$client = new Client(loadPlaygroundCertificate(), Environment::Production, $transport);
	$e = Assert::exception(fn() => $client->send(createSale(), uuid: $uuid), ResponseException::class, 'The confirmation is not signed.');
	Assert::type(Confirmation::class, $e->response);
	Assert::same($uuid, $e->response->uuid);

	$real = new FakeTransport(new HttpResponse(200, [], confirmationXml($uuid, '987a6be5-6af5-44f3-b4fc-987654321000-01', test: false)));
	$lenient = new Client(loadPlaygroundCertificate(), Environment::Production, $real, verifyResponseSignature: false);
	Assert::type(Confirmation::class, $lenient->send(createSale(), uuid: $uuid));
});


test('refuses a test confirmation in production even when it is properly signed', function () {
	// a real reply of the Playground, signed by the tax administration with its non-production certificate
	$xml = file_get_contents(FIXTURES_DIR . '/playground-confirmation.xml');
	$uuid = '38302610-775c-48c5-b610-bc716bb4172c';
	$verifier = new Eet2\Xml\SignatureVerifier; // accepts the Playground signer
	$client = new Client(loadPlaygroundCertificate(), Environment::Production, new FakeTransport(new HttpResponse(200, ['x-global-transaction-id' => 'tx1'], $xml)), verifier: $verifier);
	$e = Assert::exception(fn() => $client->send(createSale(), uuid: $uuid), ResponseException::class, 'The production environment returned a test confirmation.');
	Assert::type(Confirmation::class, $e->response);
	Assert::same('tx1', $e->exchange->transactionId);
	Assert::same(200, $e->exchange->httpStatus);

	// the test flag alone or the fictitious POK alone is enough
	foreach ([['987a6be5-6af5-44f3-b4fc-987654321000-01', true], ['987a6be5-6af5-44f3-b4fc-987654321000-ff', false]] as [$pok, $test]) {
		$client = new Client(loadPlaygroundCertificate(), Environment::Production, new FakeTransport(new HttpResponse(200, [], confirmationXml($uuid, $pok, $test))), verifyResponseSignature: false);
		Assert::exception(fn() => $client->send(createSale(), uuid: $uuid), ResponseException::class, 'The production environment returned a test confirmation.');
	}
});


test('failures carry what is known about the exchange', function () {
	$client = new Client(loadPlaygroundCertificate(), Environment::Playground, new FakeTransport(new TransportException('timed out', timeout: true)));
	$e = Assert::exception(fn() => $client->send(createSale()), TransportException::class);
	Assert::contains('porad_cis=', $e->exchange->requestXml);
	Assert::same(0, $e->exchange->httpStatus);

	$client = new Client(loadPlaygroundCertificate(), Environment::Playground, new FakeTransport(new HttpResponse(200, ['x-global-transaction-id' => 'tx2'], '<html>oops')));
	$e = Assert::exception(fn() => $client->send(createSale()), ResponseException::class);
	Assert::same('tx2', $e->exchange->transactionId);
	Assert::same('<html>oops', $e->exchange->responseXml);
});


test('tolerates an unsigned confirmation on the Playground but logs it', function () {
	$logger = new MemoryLogger;
	$client = new Client(loadPlaygroundCertificate(), Environment::Playground, new FakeTransport(new HttpResponse(200, [], confirmationXml(EchoUuid))), $logger);
	Assert::type(Confirmation::class, $client->send(createSale()));
	Assert::same('notice', $logger->records[0][0]);
});


test('verifies a real Playground confirmation against the bundled I.CA chain', function () {
	$xml = file_get_contents(FIXTURES_DIR . '/playground-confirmation.xml');
	$logger = new MemoryLogger;
	$client = new Client(loadPlaygroundCertificate(), Environment::Playground, new FakeTransport(new HttpResponse(200, [], $xml)), $logger);
	$response = $client->send(createSale(), uuid: '38302610-775c-48c5-b610-bc716bb4172c'); // UUID of the recorded exchange
	Assert::type(Confirmation::class, $response);
	Assert::same('6a1a075d-7643-4b39-914a-986a62bc31b7-ff', $response->pok);
	Assert::same('debug', $logger->records[0][0]);
	Assert::same('NEOSTRE - playground prostredi EET', $logger->records[0][2]['signer']);
});


test('accepts a signed confirmation from a trusted signer', function () {
	$uuid = MessageBuilder::generateUuid();
	$certificate = loadPlaygroundCertificate('CZ683555118');
	$document = new DOMDocument;
	$document->loadXML(confirmationXml($uuid, '987a6be5-6af5-44f3-b4fc-987654321000-01', test: false));
	(new Eet2\Xml\Signer)->sign($document, $certificate);
	$signedXml = $document->saveXML();

	$verifier = new SignatureVerifier([__DIR__ . '/../../resources/ca/ca_eet-root_cert-playground.crt', __DIR__ . '/../../resources/ca/ca_eet-sub_cert-playground.crt']);
	$client = new Client(loadPlaygroundCertificate(), Environment::Production, new FakeTransport(new HttpResponse(200, [], $signedXml)), verifier: $verifier);
	Assert::type(Confirmation::class, $client->send(createSale(), uuid: $uuid));

	$strict = new Client(loadPlaygroundCertificate(), Environment::Production, new FakeTransport(new HttpResponse(200, [], $signedXml)));
	Assert::exception(fn() => $strict->send(createSale(), uuid: $uuid), ResponseException::class, "The signing certificate was not issued to 'Generální finanční ředitelství'.");
});


test('refuses to send with an expired certificate', function () {
	$client = new Client(loadPlaygroundCertificate(), Environment::Playground, new FakeTransport(new HttpResponse(200, [], '')));
	Assert::exception(
		fn() => $client->send(createSale(), sentAt: new DateTimeImmutable('2028-01-01')),
		CertificateException::class,
		'The cash-register certificate CZ00000019 is not valid (expires 2027-05-14).',
	);
});


test('builds requests for inspection without sending', function () {
	$client = new Client(loadPlaygroundCertificate(), Environment::Playground, new FakeTransport(new TransportException('must not be called')));
	$xml = $client->buildRequest(createSale());
	Assert::match('%A%<ds:SignatureValue>%A%', $xml);
	$document = new DOMDocument;
	$document->loadXML($xml);
	Assert::noError(fn() => (new SignatureVerifier)->verify($document));
});


test('refuses a reply that belongs to another message', function () {
	$transport = new FakeTransport(new HttpResponse(200, [], confirmationXml('11111111-6457-4842-bd80-5f9195c0b8c8')));
	$client = new Client(loadPlaygroundCertificate(), Environment::Playground, $transport);
	$e = Assert::exception(
		fn() => $client->send(createSale(), uuid: '03965780-6457-4842-bd80-5f9195c0b8c8'),
		ResponseException::class,
		"The response UUID '11111111-6457-4842-bd80-5f9195c0b8c8' does not match the UUID of the sent message.",
	);
	Assert::null($e->response);

	// letter case does not matter and the UUID may be missing (it is optional in the reply)
	$transport = new FakeTransport(new HttpResponse(200, [], confirmationXml('03965780-6457-4842-BD80-5F9195C0B8C8')));
	$client = new Client(loadPlaygroundCertificate(), Environment::Playground, $transport);
	Assert::type(Eet2\Response\Confirmation::class, $client->send(createSale(), uuid: '03965780-6457-4842-bd80-5f9195c0b8c8'));
});
