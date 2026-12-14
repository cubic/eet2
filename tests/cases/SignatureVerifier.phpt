<?php

declare(strict_types=1);

use Eet2\ResponseException;
use Eet2\Xml\SignatureVerifier;
use Tester\Assert;

require __DIR__ . '/../bootstrap.php';


function loadSample(string $eic): DOMDocument
{
	$document = new DOMDocument;
	$document->preserveWhiteSpace = false;
	$document->load(SAMPLES_DIR . "/$eic.eet.v4.req.xml");
	return $document;
}


test('verifies the official sample requests signed by the Playground certificates', function () {
	foreach (['CZ00000019', 'CZ683555118', 'CZ8551015704'] as $eic) {
		$info = (new SignatureVerifier)->verify(loadSample($eic));
		Assert::same($eic, $info['subject']['CN']);
	}
});


test('verifies a real Playground confirmation signed by the tax administration', function () {
	$document = new DOMDocument;
	$document->load(FIXTURES_DIR . '/playground-confirmation.xml');
	$verifier = new SignatureVerifier(Eet2\Client::ConfirmationTrustedCertificates, Eet2\Client::ConfirmationSignerOrganization);
	Assert::true($verifier->isSigned($document));
	$info = $verifier->verify($document);
	Assert::same('NEOSTRE - playground prostredi EET', $info['subject']['CN']);
	Assert::same('I.CA Public CA/RSA 06/2022', $info['issuer']['CN']);

	Assert::exception(
		fn() => (new SignatureVerifier([__DIR__ . '/../../resources/ca/ca_eet-root_prod.pem']))->verify($document),
		ResponseException::class,
		'The signing certificate is not issued by a trusted authority.',
	);

	$stripped = new DOMDocument;
	$stripped->preserveWhiteSpace = false;
	$stripped->load(FIXTURES_DIR . '/playground-confirmation.xml');
	Assert::exception(fn() => $verifier->verify($stripped), ResponseException::class, 'The XML signature is not valid.');
});


test('detects modification of the signed body', function () {
	$document = loadSample('CZ00000019');
	$data = $document->getElementsByTagNameNS('http://fs.gov.cz/eet/schema/v4', 'Data')->item(0);
	$data->setAttribute('celk_trzba', '1.00');
	Assert::exception(
		fn() => (new SignatureVerifier)->verify($document),
		ResponseException::class,
		'The digest of the signed element does not match; the message was modified.',
	);
});


test('detects a tampered signature value', function () {
	$document = loadSample('CZ00000019');
	$value = $document->getElementsByTagNameNS('http://www.w3.org/2000/09/xmldsig#', 'SignatureValue')->item(0);
	$value->textContent = base64_encode(str_repeat("\0", 256));
	Assert::exception(fn() => (new SignatureVerifier)->verify($document), ResponseException::class, 'The XML signature is not valid.');
});


test('detects a swapped certificate', function () {
	$document = loadSample('CZ00000019');
	$token = $document->getElementsByTagNameNS('http://docs.oasis-open.org/wss/2004/01/oasis-200401-wss-wssecurity-secext-1.0.xsd', 'BinarySecurityToken')->item(0);
	$token->textContent = loadPlaygroundCertificate('CZ683555118')->getDerBase64();
	Assert::exception(fn() => (new SignatureVerifier)->verify($document), ResponseException::class, 'The XML signature is not valid.');
});


test('reports unsigned messages', function () {
	$document = new DOMDocument;
	$document->loadXML('<soapenv:Envelope xmlns:soapenv="http://schemas.xmlsoap.org/soap/envelope/"><soapenv:Body/></soapenv:Envelope>');
	Assert::exception(fn() => (new SignatureVerifier)->verify($document), ResponseException::class, 'The message is not signed.');
});


test('refuses a signature that does not cover the SOAP body being read (wrapping attack)', function () {
	$document = new DOMDocument;
	$document->preserveWhiteSpace = true;
	$document->load(FIXTURES_DIR . '/playground-confirmation.xml');
	$soap = 'http://schemas.xmlsoap.org/soap/envelope/';
	$signedBody = $document->getElementsByTagNameNS($soap, 'Body')->item(0);
	$header = $document->getElementsByTagNameNS($soap, 'Header')->item(0);

	// the genuine signed body is hidden in the header and a forged one takes its place
	$forged = $signedBody->cloneNode(true);
	$forged->removeAttributeNS('http://docs.oasis-open.org/wss/2004/01/oasis-200401-wss-wssecurity-utility-1.0.xsd', 'Id');
	$forged->getElementsByTagNameNS('http://fs.gov.cz/eet/schema/v4', 'Potvrzeni')->item(0)->setAttribute('pok', '11111111-1111-4111-8111-111111111111-01');
	$document->documentElement->replaceChild($forged, $signedBody);
	$wrapper = $document->createElement('wrapper');
	$wrapper->appendChild($signedBody);
	$header->appendChild($wrapper);

	Assert::exception(fn() => (new SignatureVerifier)->verify($document), ResponseException::class, 'The signature does not cover the SOAP body of the message.');
	Assert::exception(
		fn() => (new Eet2\Xml\ResponseParser)->parse($document->saveXML()),
		ResponseException::class,
		'The response contains more than one SOAP body or Odpoved element.',
	);
});
