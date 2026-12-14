<?php

declare(strict_types=1);

namespace Eet2\Xml;

use Eet2\Certificate\Certificate;
use Eet2\SigningException;
use function base64_encode, bin2hex, hash, implode, openssl_sign, random_bytes, strtoupper;


/**
 * Signs the SOAP body with WS-Security / XML Signature as required by the EET interface:
 * exclusive C14N, SHA-256 digest, RSA-SHA256 signature, certificate in BinarySecurityToken.
 */
final class Signer
{
	public const WsseNamespace = 'http://docs.oasis-open.org/wss/2004/01/oasis-200401-wss-wssecurity-secext-1.0.xsd';
	public const WsuNamespace = 'http://docs.oasis-open.org/wss/2004/01/oasis-200401-wss-wssecurity-utility-1.0.xsd';
	public const DsNamespace = 'http://www.w3.org/2000/09/xmldsig#';
	public const ExcC14N = 'http://www.w3.org/2001/10/xml-exc-c14n#';
	public const RsaSha256 = 'http://www.w3.org/2001/04/xmldsig-more#rsa-sha256';
	public const Sha256 = 'http://www.w3.org/2001/04/xmlenc#sha256';
	public const TokenEncoding = 'http://docs.oasis-open.org/wss/2004/01/oasis-200401-wss-soap-message-security-1.0#Base64Binary';
	public const TokenType = 'http://docs.oasis-open.org/wss/2004/01/oasis-200401-wss-x509-token-profile-1.0#X509v3';

	/** prefixes listed in InclusiveNamespaces when canonicalizing the body */
	private const BodyPrefixes = ['v4'];

	/** prefixes listed in InclusiveNamespaces when canonicalizing SignedInfo */
	private const SignedInfoPrefixes = ['soapenv', 'v4'];


	/**
	 * Adds the WS-Security header with the signature of soap:Body. Modifies the document in place.
	 */
	public function sign(\DOMDocument $document, Certificate $certificate): \DOMDocument
	{
		$envelope = $document->documentElement;
		if ($envelope === null || $envelope->namespaceURI !== MessageBuilder::SoapNamespace) {
			throw new SigningException('The document is not a SOAP envelope.');
		}

		$body = $document->getElementsByTagNameNS(MessageBuilder::SoapNamespace, 'Body')->item(0);
		if ($body === null) {
			throw new SigningException('The envelope does not contain a Body element.');
		}

		$header = $document->getElementsByTagNameNS(MessageBuilder::SoapNamespace, 'Header')->item(0);
		if ($header === null) {
			$header = $document->createElementNS(MessageBuilder::SoapNamespace, 'soapenv:Header');
			$envelope->insertBefore($header, $body);
		}

		$suffix = strtoupper(bin2hex(random_bytes(16)));
		$bodyId = 'id-' . $suffix;
		$tokenId = 'X509-' . $suffix;
		$body->setAttributeNS(self::WsuNamespace, 'wsu:Id', $bodyId);

		// elements are attached top-down before their children are created, otherwise
		// PHP DOM duplicates namespace declarations on every level
		$security = $this->append($header, self::WsseNamespace, 'wsse:Security');
		$security->setAttributeNS('http://www.w3.org/2000/xmlns/', 'xmlns:wsu', self::WsuNamespace);

		$token = $this->append($security, self::WsseNamespace, 'wsse:BinarySecurityToken', $certificate->getDerBase64());
		$token->setAttribute('EncodingType', self::TokenEncoding);
		$token->setAttribute('ValueType', self::TokenType);
		$token->setAttributeNS(self::WsuNamespace, 'wsu:Id', $tokenId);

		$signature = $this->append($security, self::DsNamespace, 'ds:Signature');
		$signature->setAttribute('Id', 'SIG-' . $suffix);

		$signedInfo = $this->append($signature, self::DsNamespace, 'ds:SignedInfo');

		$c14nMethod = $this->append($signedInfo, self::DsNamespace, 'ds:CanonicalizationMethod');
		$c14nMethod->setAttribute('Algorithm', self::ExcC14N);
		$this->appendInclusiveNamespaces($c14nMethod, self::SignedInfoPrefixes);

		$signatureMethod = $this->append($signedInfo, self::DsNamespace, 'ds:SignatureMethod');
		$signatureMethod->setAttribute('Algorithm', self::RsaSha256);

		$reference = $this->append($signedInfo, self::DsNamespace, 'ds:Reference');
		$reference->setAttribute('URI', '#' . $bodyId);

		$transforms = $this->append($reference, self::DsNamespace, 'ds:Transforms');
		$transform = $this->append($transforms, self::DsNamespace, 'ds:Transform');
		$transform->setAttribute('Algorithm', self::ExcC14N);
		$this->appendInclusiveNamespaces($transform, self::BodyPrefixes);

		$digestMethod = $this->append($reference, self::DsNamespace, 'ds:DigestMethod');
		$digestMethod->setAttribute('Algorithm', self::Sha256);

		$digest = base64_encode(hash('sha256', $body->C14N(exclusive: true, withComments: false, xpath: null, nsPrefixes: self::BodyPrefixes), binary: true));
		$this->append($reference, self::DsNamespace, 'ds:DigestValue', $digest);

		$signatureValue = $this->append($signature, self::DsNamespace, 'ds:SignatureValue');

		$keyInfo = $this->append($signature, self::DsNamespace, 'ds:KeyInfo');
		$keyInfo->setAttribute('Id', 'KI-' . $suffix);
		$tokenReference = $this->append($keyInfo, self::WsseNamespace, 'wsse:SecurityTokenReference');
		$tokenReference->setAttributeNS(self::WsuNamespace, 'wsu:Id', 'STR-' . $suffix);
		$tokenPointer = $this->append($tokenReference, self::WsseNamespace, 'wsse:Reference');
		$tokenPointer->setAttribute('URI', '#' . $tokenId);
		$tokenPointer->setAttribute('ValueType', self::TokenType);

		$canonicalSignedInfo = $signedInfo->C14N(exclusive: true, withComments: false, xpath: null, nsPrefixes: self::SignedInfoPrefixes);
		if (!openssl_sign($canonicalSignedInfo, $rawSignature, $certificate->getPrivateKey(), OPENSSL_ALGO_SHA256)) {
			throw new SigningException('Failed to create the RSA-SHA256 signature.');
		}

		$signatureValue->textContent = base64_encode($rawSignature);
		return $document;
	}


	private function append(\DOMElement $parent, string $namespace, string $qualifiedName, ?string $text = null): \DOMElement
	{
		$document = $parent->ownerDocument ?? throw new SigningException('Detached element.');
		$element = $document->createElementNS($namespace, $qualifiedName);
		$parent->appendChild($element);
		if ($text !== null) {
			$element->textContent = $text;
		}

		return $element;
	}


	/** @param  string[]  $prefixes */
	private function appendInclusiveNamespaces(\DOMElement $parent, array $prefixes): void
	{
		$element = $this->append($parent, self::ExcC14N, 'ec:InclusiveNamespaces');
		$element->setAttribute('PrefixList', implode(' ', $prefixes));
	}
}
