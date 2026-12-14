<?php

declare(strict_types=1);

namespace Eet2\Response;


/**
 * Critical error codes returned in the <Chyba> element. Other values are reserved for future use.
 */
enum ErrorCode: int
{
	/** Temporary processing failure; send the data message again later. */
	case TemporaryFailure = -1;

	/** The data message in verification mode was processed successfully (not an error). */
	case VerificationSuccess = 0;

	/** XML encoding is not valid (UTF-8 required). */
	case InvalidEncoding = 2;

	/** The XML message does not conform to the XML schema. */
	case SchemaViolation = 3;

	/** The SOAP message signature is not valid. */
	case InvalidSignature = 4;

	/** The taxpayer EIC has an invalid structure. */
	case InvalidEic = 6;

	/** The data message exceeds 12 kB. */
	case MessageTooLarge = 7;

	/** The data message was not processed due to a technical error or data error. */
	case ProcessingFailure = 8;


	/**
	 * Returns true when sending the same sale again may succeed without changing the data.
	 */
	public function isRetryable(): bool
	{
		return match ($this) {
			self::TemporaryFailure, self::ProcessingFailure => true,
			default => false,
		};
	}
}
