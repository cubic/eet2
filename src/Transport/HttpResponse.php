<?php

declare(strict_types=1);

namespace Eet2\Transport;

use function strtolower;


final class HttpResponse
{
	/**
	 * @param  array<string, string>  $headers  header names in lower case
	 */
	public function __construct(
		public readonly int $statusCode,
		public readonly array $headers,
		public readonly string $body,
	) {
	}


	public function getHeader(string $name): ?string
	{
		return $this->headers[strtolower($name)] ?? null;
	}
}
