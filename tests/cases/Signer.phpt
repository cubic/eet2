<?php

declare(strict_types=1);

use Eet2\ResponseException;
use Eet2\SigningException;
use Eet2\Xml\MessageBuilder;
use Eet2\Xml\SignatureVerifier;
use Eet2\Xml\Signer;
use Tester\Assert;

require __DIR__ . '/../bootstrap.php';


function buildSignedDocument(): DOMDocument
{
	$document = (new MessageBuilder)->build(
		createSale(['eic' => 'CZ00000019']),
		'03965780-6457-4842-bd80-5f9195c0b8c8',
		new DateTimeImmutable('2026-07-01 11:02:18', new DateTimeZone('Europe/Prague')),
	);
	return (new Signer)->sign($document, loadPlaygroundCertificate('CZ00000019'));
}


test('produces the structure of the official sample request', function () {
	$xml = buildSignedDocument()->saveXML();
	$token = loadPlaygroundCertificate('CZ00000019')->getDerBase64();

	Assert::match(
		'<?xml version="1.0" encoding="UTF-8"?>' . "\n"
		. '<soapenv:Envelope xmlns:soapenv="http://schemas.xmlsoap.org/soap/envelope/" xmlns:v4="http://fs.gov.cz/eet/schema/v4">'
		. '<soapenv:Header>'
		. '<wsse:Security xmlns:wsse="http://docs.oasis-open.org/wss/2004/01/oasis-200401-wss-wssecurity-secext-1.0.xsd" xmlns:wsu="http://docs.oasis-open.org/wss/2004/01/oasis-200401-wss-wssecurity-utility-1.0.xsd">'
		. '<wsse:BinarySecurityToken EncodingType="http://docs.oasis-open.org/wss/2004/01/oasis-200401-wss-soap-message-security-1.0#Base64Binary" ValueType="http://docs.oasis-open.org/wss/2004/01/oasis-200401-wss-x509-token-profile-1.0#X509v3" wsu:Id="X509-%h%">' . $token . '</wsse:BinarySecurityToken>'
		. '<ds:Signature xmlns:ds="http://www.w3.org/2000/09/xmldsig#" Id="SIG-%h%">'
		. '<ds:SignedInfo>'
		. '<ds:CanonicalizationMethod Algorithm="http://www.w3.org/2001/10/xml-exc-c14n#"><ec:InclusiveNamespaces xmlns:ec="http://www.w3.org/2001/10/xml-exc-c14n#" PrefixList="soapenv v4"/></ds:CanonicalizationMethod>'
		. '<ds:SignatureMethod Algorithm="http://www.w3.org/2001/04/xmldsig-more#rsa-sha256"/>'
		. '<ds:Reference URI="#id-%h%">'
		. '<ds:Transforms><ds:Transform Algorithm="http://www.w3.org/2001/10/xml-exc-c14n#"><ec:InclusiveNamespaces xmlns:ec="http://www.w3.org/2001/10/xml-exc-c14n#" PrefixList="v4"/></ds:Transform></ds:Transforms>'
		. '<ds:DigestMethod Algorithm="http://www.w3.org/2001/04/xmlenc#sha256"/>'
		. '<ds:DigestValue>%S%</ds:DigestValue>'
		. '</ds:Reference>'
		. '</ds:SignedInfo>'
		. '<ds:SignatureValue>%S%</ds:SignatureValue>'
		. '<ds:KeyInfo Id="KI-%h%"><wsse:SecurityTokenReference wsu:Id="STR-%h%"><wsse:Reference URI="#X509-%h%" ValueType="http://docs.oasis-open.org/wss/2004/01/oasis-200401-wss-x509-token-profile-1.0#X509v3"/></wsse:SecurityTokenReference></ds:KeyInfo>'
		. '</ds:Signature>'
		. '</wsse:Security>'
		. '</soapenv:Header>'
		. '<soapenv:Body xmlns:wsu="http://docs.oasis-open.org/wss/2004/01/oasis-200401-wss-wssecurity-utility-1.0.xsd" wsu:Id="id-%h%">'
		. '<v4:Trzba>'
		. '<v4:Hlavicka uuid_zpravy="03965780-6457-4842-bd80-5f9195c0b8c8" dat_odesl="2026-07-01T11:02:18+02:00" prvni_zaslani="true"/>'
		. '<v4:Data eic_popl="CZ00000019" id_jednotky="181" id_pokl="00/2535/CN58" porad_cis="#25/c-12/1A_2/2027" dat_trzby="2027-01-07T22:01:00+01:00" celk_trzba="87988.00"/>'
		. '</v4:Trzba>'
		. '</soapenv:Body>'
		. '</soapenv:Envelope>' . "\n",
		$xml,
	);
	Assert::true(strlen($xml) < 12 * 1024);
});


test('the signature verifies after serialization and re-parsing', function () {
	$xml = buildSignedDocument()->saveXML();
	$reloaded = new DOMDocument;
	$reloaded->loadXML($xml);
	$info = (new SignatureVerifier)->verify($reloaded);
	Assert::same('CZ00000019', $info['subject']['CN']);

	$playgroundChain = [__DIR__ . '/../../resources/ca/ca_eet-root_cert-playground.crt', __DIR__ . '/../../resources/ca/ca_eet-sub_cert-playground.crt'];
	Assert::noError(fn() => (new SignatureVerifier($playgroundChain))->verify($reloaded));
	Assert::exception(
		fn() => (new SignatureVerifier([__DIR__ . '/../../resources/ca/ica_root_ca_rsa_2022.pem']))->verify($reloaded),
		ResponseException::class,
		'The signing certificate is not issued by a trusted authority.',
	);
	Assert::exception(
		fn() => (new SignatureVerifier([], 'Generální finanční ředitelství'))->verify($reloaded),
		ResponseException::class,
		"The signing certificate was not issued to 'Generální finanční ředitelství'.",
	);
});


test('the same digest is produced when the body is canonicalized by the sample message rules', function () {
	$document = buildSignedDocument();
	$body = $document->getElementsByTagNameNS(MessageBuilder::SoapNamespace, 'Body')->item(0);
	$expectedDigest = base64_encode(hash('sha256', $body->C14N(true, false, null, ['v4']), true));
	$digest = $document->getElementsByTagNameNS(Signer::DsNamespace, 'DigestValue')->item(0)->textContent;
	Assert::same($expectedDigest, $digest);
});


test('refuses documents that are not SOAP envelopes', function () {
	$document = new DOMDocument;
	$document->loadXML('<foo/>');
	Assert::exception(fn() => (new Signer)->sign($document, loadPlaygroundCertificate()), SigningException::class, 'The document is not a SOAP envelope.');

	$document->loadXML('<soapenv:Envelope xmlns:soapenv="http://schemas.xmlsoap.org/soap/envelope/"/>');
	Assert::exception(fn() => (new Signer)->sign($document, loadPlaygroundCertificate()), SigningException::class, 'The envelope does not contain a Body element.');
});


test('adds a Header when missing', function () {
	$document = new DOMDocument;
	$document->loadXML('<soapenv:Envelope xmlns:soapenv="http://schemas.xmlsoap.org/soap/envelope/"><soapenv:Body><x/></soapenv:Body></soapenv:Envelope>');
	(new Signer)->sign($document, loadPlaygroundCertificate());
	Assert::same('Header', $document->documentElement->firstChild->localName);
	Assert::same('Body', $document->documentElement->lastChild->localName);
	Assert::noError(fn() => (new SignatureVerifier)->verify($document));
});
