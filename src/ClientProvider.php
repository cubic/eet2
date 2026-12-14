<?php

declare(strict_types=1);

namespace Eet2;


/**
 * Source of clients for taxpayer profiles. A profile is a named certificate; one application may register
 * sales of several taxpayers.
 */
interface ClientProvider
{
	public const DefaultProfile = 'default';

	/**
	 * @throws CertificateException  when the certificate of the profile cannot be loaded
	 * @throws InvalidArgumentException  when the profile does not exist
	 */
	function get(string $profile = self::DefaultProfile): Client;

	/** @return list<string> */
	function getProfiles(): array;
}
