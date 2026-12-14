<?php

declare(strict_types=1);

namespace Eet2\Xml;

use Eet2\DateTimeFormat;
use Eet2\InvalidArgumentException;
use Eet2\Sale;
use function bin2hex, chr, libxml_clear_errors, libxml_get_errors, libxml_use_internal_errors, ord, random_bytes,
	sprintf, str_split, trim, vsprintf;


/**
 * Builds the unsigned SOAP envelope with the <Trzba> data message according to XML schema v4.
 */
final class MessageBuilder
{
	public const Namespace = 'http://fs.gov.cz/eet/schema/v4';
	public const SoapNamespace = 'http://schemas.xmlsoap.org/soap/envelope/';
	public const SoapAction = 'http://fs.gov.cz/eet/OdeslaniTrzby';
	public const SchemaFile = __DIR__ . '/../../resources/schema/EETXMLSchema.xsd';
	public const UuidPattern = '~^[0-9a-fA-F]{8}-[0-9a-fA-F]{4}-[1-5][0-9a-fA-F]{3}-[89abAB][0-9a-fA-F]{3}-[0-9a-fA-F]{12}$~';


	public function __construct(
		private readonly string $schemaFile = self::SchemaFile,
	) {
	}


	/**
	 * @param  string  $uuid  identifier of the data message (not of the sale); a new one for every attempt
	 * @param  bool  $firstAttempt  false when the same sale is sent repeatedly (prvni_zaslani)
	 * @param  bool  $verificationMode  only verifies processability, no sale is registered (overeni)
	 */
	public function build(
		Sale $sale,
		string $uuid,
		\DateTimeInterface $sentAt,
		bool $firstAttempt = true,
		bool $verificationMode = false,
	): \DOMDocument
	{
		if (!preg_match(self::UuidPattern, $uuid)) {
			throw new InvalidArgumentException("Message UUID '$uuid' is not a valid UUID.");
		}

		$document = new \DOMDocument('1.0', 'UTF-8');
		$document->preserveWhiteSpace = false;
		$document->formatOutput = false;

		$envelope = $document->createElementNS(self::SoapNamespace, 'soapenv:Envelope');
		$envelope->setAttributeNS('http://www.w3.org/2000/xmlns/', 'xmlns:v4', self::Namespace);
		$document->appendChild($envelope);

		$envelope->appendChild($document->createElementNS(self::SoapNamespace, 'soapenv:Header'));
		$body = $document->createElementNS(self::SoapNamespace, 'soapenv:Body');
		$envelope->appendChild($body);

		$trzba = $document->createElementNS(self::Namespace, 'v4:Trzba');
		$body->appendChild($trzba);

		$header = $document->createElementNS(self::Namespace, 'v4:Hlavicka');
		$header->setAttribute('uuid_zpravy', $uuid);
		$header->setAttribute('dat_odesl', DateTimeFormat::format(DateTimeFormat::normalize($sentAt)));
		$header->setAttribute('prvni_zaslani', $firstAttempt ? 'true' : 'false');
		if ($verificationMode) {
			$header->setAttribute('overeni', 'true');
		}

		$trzba->appendChild($header);

		$data = $document->createElementNS(self::Namespace, 'v4:Data');
		foreach ($sale->toAttributes() as $name => $value) {
			$data->setAttribute($name, $value);
		}

		$trzba->appendChild($data);
		return $document;
	}


	/**
	 * Validates the <Trzba> element of the envelope against the bundled XML schema.
	 * @throws InvalidArgumentException
	 */
	public function validateSchema(\DOMDocument $document): void
	{
		$elements = $document->getElementsByTagNameNS(self::Namespace, 'Trzba');
		$trzba = $elements->item(0);
		if ($trzba === null) {
			throw new InvalidArgumentException('The envelope does not contain a Trzba element.');
		}

		$fragment = new \DOMDocument('1.0', 'UTF-8');
		$fragment->appendChild($fragment->importNode($trzba, deep: true));

		$previous = libxml_use_internal_errors(true);
		try {
			$valid = $fragment->schemaValidate($this->schemaFile);
			if (!$valid) {
				$messages = [];
				foreach (libxml_get_errors() as $error) {
					$messages[] = trim($error->message);
				}

				throw new InvalidArgumentException('The data message does not conform to the XML schema: ' . implode(' ', $messages));
			}
		} finally {
			libxml_clear_errors();
			libxml_use_internal_errors($previous);
		}
	}


	/**
	 * Generates a random UUID version 4.
	 */
	public static function generateUuid(): string
	{
		$bytes = random_bytes(16);
		$bytes[6] = chr((ord($bytes[6]) & 0x0F) | 0x40);
		$bytes[8] = chr((ord($bytes[8]) & 0x3F) | 0x80);
		return vsprintf('%s%s-%s-%s-%s-%s%s%s', str_split(bin2hex($bytes), 4));
	}
}
