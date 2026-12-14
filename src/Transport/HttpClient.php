<?php

declare(strict_types=1);

namespace Eet2\Transport;

use Eet2\TransportException;


/**
 * General HTTP client used for the REST API of the certification authority.
 */
interface HttpClient
{
	/**
	 * Sends a request and returns the response regardless of its HTTP status.
	 * @param  non-empty-string  $method
	 * @param  array<string, string>  $headers
	 * @throws TransportException  when no response was received
	 */
	function request(string $method, string $url, array $headers = [], ?string $body = null): HttpResponse;
}
