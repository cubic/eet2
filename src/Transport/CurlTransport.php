<?php

declare(strict_types=1);

namespace Eet2\Transport;

use Eet2\TransportException;
use function curl_close, curl_errno, curl_error, curl_exec, curl_getinfo, curl_init, curl_setopt_array, explode,
	in_array, is_string, strtolower, trim;


/**
 * Transport based on ext-curl: HTTP/1.1, TLS 1.2+, server certificate verification, no IP pinning.
 */
final class CurlTransport implements Transport, HttpClient
{
	/**
	 * @param  float  $timeout  total time limit in seconds (the legal minimum response time is 2 s)
	 * @param  float  $connectTimeout  connection time limit in seconds
	 * @param  ?non-empty-string  $caFile  PEM bundle for TLS verification; null uses the system store
	 * @param  non-empty-string  $userAgent
	 */
	public function __construct(
		private readonly float $timeout = 5.0,
		private readonly float $connectTimeout = 2.0,
		private readonly ?string $caFile = null,
		private readonly string $userAgent = 'eet2-client-php',
	) {
	}


	public function post(string $url, string $body, array $headers): HttpResponse
	{
		return $this->request('POST', $url, $headers, $body);
	}


	public function request(string $method, string $url, array $headers = [], ?string $body = null): HttpResponse
	{
		$headerLines = [];
		foreach ($headers as $name => $value) {
			$headerLines[] = "$name: $value";
		}

		$responseHeaders = [];
		$handle = curl_init($url);
		if ($handle === false) {
			throw new TransportException('Failed to initialize cURL.');
		}

		try {
			curl_setopt_array($handle, [
				CURLOPT_CUSTOMREQUEST => $method,
				CURLOPT_HTTPHEADER => $headerLines,
				CURLOPT_RETURNTRANSFER => true,
				CURLOPT_HEADER => false,
				CURLOPT_HEADERFUNCTION => function ($curl, string $line) use (&$responseHeaders): int {
					$parts = explode(':', $line, 2);
					if (count($parts) === 2) {
						$responseHeaders[strtolower(trim($parts[0]))] = trim($parts[1]);
					}

					return strlen($line);
				},
				CURLOPT_HTTP_VERSION => CURL_HTTP_VERSION_1_1,
				CURLOPT_SSL_VERIFYPEER => true,
				CURLOPT_SSL_VERIFYHOST => 2,
				CURLOPT_SSLVERSION => CURL_SSLVERSION_TLSv1_2,
				CURLOPT_TIMEOUT_MS => (int) ($this->timeout * 1000),
				CURLOPT_CONNECTTIMEOUT_MS => (int) ($this->connectTimeout * 1000),
				CURLOPT_DNS_CACHE_TIMEOUT => 0,
				CURLOPT_FOLLOWLOCATION => false,
				CURLOPT_USERAGENT => $this->userAgent,
			] + ($this->caFile === null ? [] : [CURLOPT_CAINFO => $this->caFile])
				+ ($body === null && $method === 'GET' ? [] : [CURLOPT_POSTFIELDS => $body ?? '']));

			$responseBody = curl_exec($handle);
			if (!is_string($responseBody)) {
				$errno = curl_errno($handle);
				throw new TransportException(
					'HTTP request failed: ' . curl_error($handle) . " (cURL error $errno)",
					timeout: in_array($errno, [CURLE_OPERATION_TIMEOUTED, CURLE_COULDNT_CONNECT, CURLE_COULDNT_RESOLVE_HOST], strict: true),
					code: $errno,
				);
			}

			return new HttpResponse((int) curl_getinfo($handle, CURLINFO_RESPONSE_CODE), $responseHeaders, $responseBody);

		} finally {
			curl_close($handle);
		}
	}
}
