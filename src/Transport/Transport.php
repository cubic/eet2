<?php

declare(strict_types=1);

namespace Eet2\Transport;

use Eet2\TransportException;


/**
 * HTTP client used to deliver SOAP messages to the tax administration.
 */
interface Transport
{
	/**
	 * Sends a POST request and returns the response regardless of its HTTP status.
	 * @param  array<string, string>  $headers
	 * @throws TransportException  when no response was received
	 */
	function post(string $url, string $body, array $headers): HttpResponse;
}
