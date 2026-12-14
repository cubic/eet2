<?php

declare(strict_types=1);

use Eet2\Certificate\LegacyPkcs12;
use Eet2\CertificateException;
use Tester\Assert;

require __DIR__ . '/../bootstrap.php';


test('derives keys by the PKCS#12 KDF', function () {
	// well-known vectors for password "smeg" used by the OpenSSL and Bouncy Castle test suites
	$salt = hex2bin('0A58CF64530D823F');
	Assert::same(
		'8aaae6297b6cb04642ab5b077851284eb7128f1a2a7fbca3',
		bin2hex(LegacyPkcs12::deriveKey('sha1', 64, 'smeg', $salt, 1, 1, 24)),
	);
	Assert::same(
		'79993dfe048d3b76',
		bin2hex(LegacyPkcs12::deriveKey('sha1', 64, 'smeg', $salt, 1, 2, 8)),
	);
	Assert::same(
		'8d967d88f6caa9d714800ab3d48051d63f73a312',
		bin2hex(LegacyPkcs12::deriveKey('sha1', 64, 'smeg', hex2bin('3D83C0E4546AC140'), 1, 3, 20)),
	);
});


test('reads all Playground containers without the OpenSSL legacy provider', function () {
	foreach (['CZ00000019', 'CZ683555118', 'CZ8551015704'] as $eic) {
		$parts = LegacyPkcs12::read(file_get_contents(FIXTURES_DIR . "/CA_EET-Playground-$eic.p12"), PLAYGROUND_P12_PASSWORD);
		Assert::match("-----BEGIN PRIVATE KEY-----\n%A%-----END PRIVATE KEY-----\n", $parts['key']);
		Assert::count(3, $parts['certificates']);
		$key = openssl_pkey_get_private($parts['key']);
		Assert::type(OpenSSLAsymmetricKey::class, $key);
		$matching = array_filter($parts['certificates'], fn($pem) => openssl_x509_check_private_key($pem, $key));
		Assert::count(1, $matching);
		Assert::same($eic, openssl_x509_parse(reset($matching))['subject']['CN']);
	}
});


test('detects a wrong password and damaged data', function () {
	$data = file_get_contents(FIXTURES_DIR . '/CA_EET-Playground-CZ00000019.p12');
	Assert::exception(
		fn() => LegacyPkcs12::read($data, 'wrong'),
		CertificateException::class,
		'Wrong PKCS#12 password or corrupted file (MAC verification failed).',
	);
	Assert::exception(fn() => LegacyPkcs12::read('garbage', 'x'), CertificateException::class, 'The PKCS#12 structure is not valid%a?%');
	Assert::exception(fn() => LegacyPkcs12::read(substr($data, 0, 200), 'x'), CertificateException::class, 'The PKCS#12 structure is not valid%a?%');
});
