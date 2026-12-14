<?php

declare(strict_types=1);

namespace Eet2;


/**
 * Marker of all exceptions thrown by this library.
 */
interface Exception
{
}


/**
 * The sale data or configuration is not valid.
 */
class InvalidArgumentException extends \InvalidArgumentException implements Exception
{
}


/**
 * The certificate cannot be loaded or is not usable.
 */
class CertificateException extends \RuntimeException implements Exception
{
}


/**
 * Failed to build or sign the data message.
 */
class SigningException extends \RuntimeException implements Exception
{
}


/**
 * Network communication failed; the sale may or may not have been received.
 */
class TransportException extends \RuntimeException implements Exception
{
	/** what is known about the failed HTTP exchange (the request, the duration), for the audit trail */
	public ?Response\Exchange $exchange = null;


	public function __construct(
		string $message,
		private readonly bool $timeout = false,
		int $code = 0,
		?\Throwable $previous = null,
	) {
		parent::__construct($message, $code, $previous);
	}


	/** Returns true when the failure was caused by exceeding the response time limit. */
	public function isTimeout(): bool
	{
		return $this->timeout;
	}
}


/**
 * The response cannot be parsed or its signature is not valid.
 */
class ResponseException extends \RuntimeException implements Exception
{
	/** the HTTP exchange that produced the faulty reply, for the audit trail */
	public ?Response\Exchange $exchange = null;


	public function __construct(
		string $message,
		public readonly ?string $responseBody = null,
		public readonly ?Response\Response $response = null,
		?\Throwable $previous = null,
	) {
		parent::__construct($message, 0, $previous);
	}
}


/**
 * The server answered with a SOAP fault instead of a data message.
 */
class SoapFaultException extends ResponseException
{
	public function __construct(
		public readonly string $faultCode,
		public readonly string $faultString,
		?string $responseBody = null,
	) {
		parent::__construct("SOAP fault: $faultString", $responseBody);
	}
}


/**
 * The storage of sales failed.
 */
class StorageException extends \RuntimeException implements Exception
{
}


/**
 * Renewal of the cash-register certificate through the CA EET API failed.
 */
class RenewalException extends \RuntimeException implements Exception
{
}
