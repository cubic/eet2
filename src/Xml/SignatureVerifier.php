<?php

declare(strict_types=1);

namespace Eet2\Xml;

use Eet2\ResponseException;
use function base64_decode, chunk_split, explode, hash, is_array, openssl_verify, openssl_x509_checkpurpose,
	openssl_x509_parse, preg_split, substr, trim;


/**
 * Verifies the WS-Security XML signature of a SOAP envelope (confirmation messages signed by
 * the tax administration, or data messages signed by a cash register).
 */
final class SignatureVerifier
{
	private const SignaturePath = '/soapenv:Envelope/soapenv:Header/wsse:Security/ds:Signature';


	/**
	 * @param  string[]  $trustedCertificateFiles  PEM files of trusted CAs; when empty, the chain is not checked
	 * @param  ?string  $expectedOrganization  required value of the "O" attribute of the signing certificate subject
	 */
	public function __construct(
		private readonly array $trustedCertificateFiles = [],
		private readonly ?string $expectedOrganization = null,
	) {
	}


	/**
	 * Returns true when the envelope carries a WS-Security signature.
	 */
	public function isSigned(\DOMDocument $document): bool
	{
		$nodes = $this->createXPath($document)->query(self::SignaturePath);
		return $nodes !== false && $nodes->length > 0;
	}


	/**
	 * Verifies the signature and returns the parsed signing certificate (see openssl_x509_parse()).
	 * @return array<string, mixed>
	 * @throws ResponseException
	 */
	public function verify(\DOMDocument $document): array
	{
		$xpath = $this->createXPath($document);
		$signature = $this->single($xpath, self::SignaturePath, 'The message is not signed.');
		$signedInfo = $this->single($xpath, 'ds:SignedInfo', 'SignedInfo is missing.', $signature);

		$c14nAlgorithm = $this->single($xpath, 'ds:CanonicalizationMethod', 'CanonicalizationMethod is missing.', $signedInfo)->getAttribute('Algorithm');
		$signatureAlgorithm = $this->single($xpath, 'ds:SignatureMethod', 'SignatureMethod is missing.', $signedInfo)->getAttribute('Algorithm');
		if ($c14nAlgorithm !== Signer::ExcC14N || $signatureAlgorithm !== Signer::RsaSha256) {
			throw new ResponseException("Unsupported signature algorithms ($c14nAlgorithm, $signatureAlgorithm).");
		}

		$references = $xpath->query('ds:Reference', $signedInfo);
		if ($references === false || $references->length !== 1) {
			throw new ResponseException('Exactly one signed reference is expected.');
		}

		$reference = $references->item(0);
		if (!$reference instanceof \DOMElement) {
			throw new ResponseException('Invalid reference.');
		}

		$this->verifyReference($xpath, $reference);

		$certificatePem = $this->extractCertificate($xpath, $signature);
		$signatureValue = base64_decode(trim($this->single($xpath, 'ds:SignatureValue', 'SignatureValue is missing.', $signature)->textContent), strict: true);
		$canonical = $signedInfo->C14N(exclusive: true, withComments: false, xpath: null, nsPrefixes: $this->inclusivePrefixes($xpath, $signedInfo->getElementsByTagNameNS(Signer::DsNamespace, 'CanonicalizationMethod')->item(0)));
		if ($signatureValue === false || openssl_verify($canonical, $signatureValue, $certificatePem, OPENSSL_ALGO_SHA256) !== 1) {
			throw new ResponseException('The XML signature is not valid.');
		}

		$info = openssl_x509_parse($certificatePem);
		if (!is_array($info)) {
			throw new ResponseException('Failed to parse the signing certificate.');
		}

		if ($this->expectedOrganization !== null && ($info['subject']['O'] ?? null) !== $this->expectedOrganization) {
			throw new ResponseException("The signing certificate was not issued to '{$this->expectedOrganization}'.");
		}

		if ($this->trustedCertificateFiles && openssl_x509_checkpurpose($certificatePem, X509_PURPOSE_ANY, $this->trustedCertificateFiles) !== true) {
			throw new ResponseException('The signing certificate is not issued by a trusted authority.');
		}

		return $info;
	}


	private function verifyReference(\DOMXPath $xpath, \DOMElement $reference): void
	{
		$uri = $reference->getAttribute('URI');
		if (!str_starts_with($uri, '#')) {
			throw new ResponseException("Unsupported reference URI '$uri'.");
		}

		$id = substr($uri, 1);
		$targets = $xpath->query('//*[@wsu:Id=' . $this->quote($id) . ' or @Id=' . $this->quote($id) . ']');
		if ($targets === false || $targets->length !== 1 || !$targets->item(0) instanceof \DOMElement) {
			throw new ResponseException("Signed element '$id' not found.");
		}

		// the reply is read from the SOAP body, so the signature has to cover exactly that element
		$target = $targets->item(0);
		$bodies = $xpath->query('//soapenv:Body');
		$body = $xpath->query('/soapenv:Envelope/soapenv:Body');
		$body = $body === false ? null : $body->item(0);
		if ($bodies === false || $bodies->length !== 1 || !$body instanceof \DOMElement || !$target->isSameNode($body)) {
			throw new ResponseException('The signature does not cover the SOAP body of the message.');
		}
		$digestMethod = $this->single($xpath, 'ds:DigestMethod', 'DigestMethod is missing.', $reference)->getAttribute('Algorithm');
		if ($digestMethod !== Signer::Sha256) {
			throw new ResponseException("Unsupported digest algorithm '$digestMethod'.");
		}

		$prefixes = [];
		foreach ($xpath->query('ds:Transforms/ds:Transform', $reference) ?: [] as $transform) {
			if (!$transform instanceof \DOMElement || $transform->getAttribute('Algorithm') !== Signer::ExcC14N) {
				throw new ResponseException('Unsupported transform.');
			}

			$prefixes = $this->inclusivePrefixes($xpath, $transform);
		}

		$expected = trim($this->single($xpath, 'ds:DigestValue', 'DigestValue is missing.', $reference)->textContent);
		$actual = base64_encode(hash('sha256', $target->C14N(exclusive: true, withComments: false, xpath: null, nsPrefixes: $prefixes), binary: true));
		if ($expected !== $actual) {
			throw new ResponseException('The digest of the signed element does not match; the message was modified.');
		}
	}


	private function extractCertificate(\DOMXPath $xpath, \DOMElement $signature): string
	{
		$tokenReference = $xpath->query('ds:KeyInfo/wsse:SecurityTokenReference/wsse:Reference', $signature);
		$uri = $tokenReference && $tokenReference->item(0) instanceof \DOMElement
			? $tokenReference->item(0)->getAttribute('URI')
			: '';
		$token = $uri !== ''
			? $xpath->query('//wsse:BinarySecurityToken[@wsu:Id=' . $this->quote(substr($uri, 1)) . ']')
			: $xpath->query('//wsse:BinarySecurityToken');
		if ($token === false || !$token->item(0) instanceof \DOMElement) {
			throw new ResponseException('The signing certificate (BinarySecurityToken) is missing.');
		}

		$base64 = preg_replace('~\s~', '', $token->item(0)->textContent) ?? '';
		return "-----BEGIN CERTIFICATE-----\n" . chunk_split($base64, 64, "\n") . "-----END CERTIFICATE-----\n";
	}


	/** @return string[] */
	private function inclusivePrefixes(\DOMXPath $xpath, ?\DOMNode $context): array
	{
		if ($context === null) {
			return [];
		}

		$element = $xpath->query('ec:InclusiveNamespaces', $context);
		if ($element === false || !$element->item(0) instanceof \DOMElement) {
			return [];
		}

		$list = trim($element->item(0)->getAttribute('PrefixList'));
		return $list === '' ? [] : (preg_split('~\s+~', $list) ?: []);
	}


	private function createXPath(\DOMDocument $document): \DOMXPath
	{
		$xpath = new \DOMXPath($document);
		$xpath->registerNamespace('soapenv', MessageBuilder::SoapNamespace);
		$xpath->registerNamespace('wsse', Signer::WsseNamespace);
		$xpath->registerNamespace('wsu', Signer::WsuNamespace);
		$xpath->registerNamespace('ds', Signer::DsNamespace);
		$xpath->registerNamespace('ec', Signer::ExcC14N);
		return $xpath;
	}


	private function single(\DOMXPath $xpath, string $query, string $error, ?\DOMNode $context = null): \DOMElement
	{
		$nodes = $xpath->query($query, $context);
		$node = $nodes === false ? null : $nodes->item(0);
		if (!$node instanceof \DOMElement) {
			throw new ResponseException($error);
		}

		return $node;
	}


	private function quote(string $value): string
	{
		return "'" . str_replace("'", "''", $value) . "'";
	}
}
