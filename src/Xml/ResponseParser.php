<?php

declare(strict_types=1);

namespace Eet2\Xml;

use Eet2\DateTimeFormat;
use Eet2\InvalidArgumentException;
use Eet2\Response\Confirmation;
use Eet2\Response\Exchange;
use Eet2\Response\Rejection;
use Eet2\Response\Warning;
use Eet2\ResponseException as EetResponseException;
use Eet2\SoapFaultException;
use function in_array, libxml_clear_errors, libxml_use_internal_errors, preg_match, preg_replace, trim;


/**
 * Parses the <Odpoved> element of the SOAP response into a Confirmation or Rejection.
 */
final class ResponseParser
{
	public const SoapFaultNamespace = MessageBuilder::SoapNamespace;
	public const PokPattern = '~^[0-9a-f]{8}-[0-9a-f]{4}-4[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}-[0-9a-f]{2}$~Di';


	/**
	 * @throws EetResponseException  when the XML cannot be parsed or is a SOAP fault
	 */
	public function parse(string $xml, ?Exchange $exchange = null): Confirmation|Rejection
	{
		$document = $this->load($xml);
		$xpath = new \DOMXPath($document);
		$xpath->registerNamespace('soapenv', MessageBuilder::SoapNamespace);
		$xpath->registerNamespace('v4', MessageBuilder::Namespace);

		$fault = $xpath->query('/soapenv:Envelope/soapenv:Body/soapenv:Fault');
		if ($fault && $fault->length > 0) {
			throw new SoapFaultException(
				trim((string) $xpath->evaluate('string(/soapenv:Envelope/soapenv:Body/soapenv:Fault/faultcode)')),
				trim((string) $xpath->evaluate('string(/soapenv:Envelope/soapenv:Body/soapenv:Fault/faultstring)')),
				$xml,
			);
		}

		$odpoved = $xpath->query('/soapenv:Envelope/soapenv:Body/v4:Odpoved');
		if (!$odpoved || !$odpoved->item(0) instanceof \DOMElement) {
			throw new EetResponseException('The response does not contain an Odpoved element.', $xml);
		}

		// an ambiguous structure could make the parser read something else than what the signature covers
		$bodies = $xpath->query('//soapenv:Body');
		$replies = $xpath->query('//v4:Odpoved');
		if (!$bodies || !$replies || $bodies->length !== 1 || $replies->length !== 1) {
			throw new EetResponseException('The response contains more than one SOAP body or Odpoved element.', $xml);
		}

		$root = $odpoved->item(0);
		$header = $this->first($xpath, 'v4:Hlavicka', $root);
		$uuid = $header?->hasAttribute('uuid_zpravy') ? $header->getAttribute('uuid_zpravy') : null;

		$warnings = [];
		foreach ($xpath->query('v4:Varovani', $root) ?: [] as $element) {
			if ($element instanceof \DOMElement) {
				$warnings[] = new Warning((int) $element->getAttribute('kod_varov'), $this->normalizeText($element->textContent));
			}
		}

		$confirmation = $this->first($xpath, 'v4:Potvrzeni', $root);
		$error = $this->first($xpath, 'v4:Chyba', $root);
		if ($confirmation !== null && $error !== null) {
			throw new EetResponseException('The response contains both Potvrzeni and Chyba.', $xml);
		}

		if ($confirmation !== null) {
			$pok = $confirmation->getAttribute('pok');
			if (!preg_match(self::PokPattern, $pok)) {
				throw new EetResponseException('The confirmation does not contain a valid POK.', $xml);
			}

			return new Confirmation(
				pok: $pok,
				receivedAt: $this->parseDate($header?->getAttribute('dat_prij') ?? '', $xml) ?? new \DateTimeImmutable,
				uuid: $uuid,
				test: $this->isTrue($confirmation->getAttribute('test')),
				warnings: $warnings,
				exchange: $exchange,
			);
		}

		if ($error !== null) {
			$code = $error->getAttribute('kod');
			if (!preg_match('~^-?\d{1,3}$~D', $code)) { // a missing code would read as 0, the success of the verification mode
				throw new EetResponseException('The rejection does not contain a valid error code.', $xml);
			}

			return new Rejection(
				code: (int) $code,
				message: $this->normalizeText($error->textContent),
				rejectedAt: $this->parseDate($header?->getAttribute('dat_odmit') ?? '', $xml),
				uuid: $uuid,
				test: $this->isTrue($error->getAttribute('test')),
				warnings: $warnings,
				exchange: $exchange,
			);
		}

		throw new EetResponseException('The response contains neither Potvrzeni nor Chyba.', $xml);
	}


	/**
	 * Loads the response XML; whitespace is preserved because the server signs SignedInfo including its formatting.
	 * @throws EetResponseException
	 */
	public function load(string $xml): \DOMDocument
	{
		$document = new \DOMDocument;
		$document->preserveWhiteSpace = true;
		$previous = libxml_use_internal_errors(true);
		try {
			$loaded = $xml !== '' && $document->loadXML($xml, LIBXML_NONET);
		} finally {
			libxml_clear_errors();
			libxml_use_internal_errors($previous);
		}

		if (!$loaded) {
			throw new EetResponseException('The response is not a well-formed XML document.', $xml);
		}

		return $document;
	}


	/**
	 * A malformed date is a fault of the reply, not of the sale.
	 * @throws EetResponseException
	 */
	private function parseDate(string $value, string $xml): ?\DateTimeImmutable
	{
		if ($value === '') {
			return null;
		}

		try {
			return DateTimeFormat::parse($value);
		} catch (InvalidArgumentException $e) {
			throw new EetResponseException("The response contains an invalid date-time '$value'.", $xml, null, $e);
		}
	}


	private function first(\DOMXPath $xpath, string $query, \DOMNode $context): ?\DOMElement
	{
		$nodes = $xpath->query($query, $context);
		$node = $nodes === false ? null : $nodes->item(0);
		return $node instanceof \DOMElement ? $node : null;
	}


	private function isTrue(string $value): bool
	{
		return in_array($value, ['true', '1'], strict: true);
	}


	private function normalizeText(string $text): string
	{
		return trim((string) preg_replace('~\s+~', ' ', $text));
	}
}
