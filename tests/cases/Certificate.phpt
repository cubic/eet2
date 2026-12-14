<?php

declare(strict_types=1);

use Eet2\Certificate\Certificate;
use Eet2\CertificateException;
use Tester\Assert;

require __DIR__ . '/../bootstrap.php';


test('loads the Playground PKCS#12 certificate and exposes its properties', function () {
	$certificate = loadPlaygroundCertificate('CZ00000019');
	Assert::same('CZ00000019', $certificate->getEic());
	Assert::same('pravnicka osoba', $certificate->getDescription());
	Assert::same('CZ', $certificate->getSubject()['C']);
	Assert::match('%a%EETv2 NCA SubCA%a%', $certificate->getIssuer()['CN']);
	Assert::same('2026-05-13', $certificate->getValidFrom()->format('Y-m-d'));
	Assert::same('2027-05-14', $certificate->getValidTo()->format('Y-m-d'));
	Assert::true($certificate->isValidAt(new DateTimeImmutable('2026-10-08')));
	Assert::false($certificate->isValidAt(new DateTimeImmutable('2027-06-01')));
	Assert::true($certificate->expiresWithin(new DateInterval('P30D'), new DateTimeImmutable('2027-04-20')));
	Assert::false($certificate->expiresWithin(new DateInterval('P30D'), new DateTimeImmutable('2026-10-08')));
	Assert::same('15584C0A86BB6E65CC5C7097792CB26481A9A6AC', $certificate->getSerialNumber());
	Assert::match("-----BEGIN CERTIFICATE-----\n%A%-----END CERTIFICATE-----\n", $certificate->getPem());
	Assert::same(base64_encode($certificate->getDer()), $certificate->getDerBase64());
	Assert::match('~^[A-Za-z0-9_-]{43}$~', $certificate->getThumbprintSha256());
	Assert::type(OpenSSLAsymmetricKey::class, $certificate->getPrivateKey());
});


test('all three Playground identities load', function () {
	foreach (['CZ00000019', 'CZ683555118', 'CZ8551015704'] as $eic) {
		Assert::same($eic, loadPlaygroundCertificate($eic)->getEic());
	}
});


test('the DER encoding matches the BinarySecurityToken in the official sample', function () {
	$sample = file_get_contents(SAMPLES_DIR . '/CZ00000019.eet.v4.req.xml');
	preg_match('~<wsse:BinarySecurityToken[^>]*>([^<]+)<~', $sample, $m);
	Assert::same($m[1], loadPlaygroundCertificate('CZ00000019')->getDerBase64());
});


test('rejects a wrong password with a clear message', function () {
	Assert::exception(
		fn() => Certificate::fromPkcs12File(FIXTURES_DIR . '/CA_EET-Playground-CZ00000019.p12', 'wrong'),
		CertificateException::class,
		'Failed to read PKCS#12 data%a%',
	);
	Assert::exception(
		fn() => Certificate::fromPkcs12File(FIXTURES_DIR . '/missing.p12', 'x'),
		CertificateException::class,
		"Failed to read certificate file '%a%missing.p12'.",
	);
});


test('round-trips through PEM', function () {
	$original = loadPlaygroundCertificate('CZ8551015704');
	$keyPem = $original->exportPrivateKeyPem();
	Assert::match("-----BEGIN PRIVATE KEY-----\n%A%", $keyPem);
	$fromPem = Certificate::fromPem($original->getPem(), $keyPem);
	Assert::same($original->getEic(), $fromPem->getEic());
	Assert::same($original->getDer(), $fromPem->getDer());

	$encrypted = $original->exportPrivateKeyPem('secret');
	Assert::match("-----BEGIN ENCRYPTED PRIVATE KEY-----\n%A%", $encrypted);
	Assert::same('CZ8551015704', Certificate::fromPem($original->getPem(), $encrypted, 'secret')->getEic());
	Assert::exception(fn() => Certificate::fromPem($original->getPem(), $encrypted, 'wrong'), CertificateException::class, 'Failed to read the PEM private key%a%');

	$file = tempnam(sys_get_temp_dir(), 'eet');
	file_put_contents($file, $original->getPem() . $keyPem);
	Assert::same('CZ8551015704', Certificate::fromPemFile($file)->getEic());
	unlink($file);

	Assert::exception(fn() => Certificate::fromPem('garbage', $keyPem), CertificateException::class, 'Failed to read the PEM certificate%a%');
});


test('refuses a private key that belongs to another certificate', function () {
	$certificate = loadPlaygroundCertificate('CZ00000019');
	$other = loadPlaygroundCertificate('CZ8551015704');
	Assert::exception(
		fn() => Certificate::fromPem($certificate->getPem(), $other->exportPrivateKeyPem()),
		CertificateException::class,
		'The private key does not match the certificate.',
	);

	$dir = sys_get_temp_dir();
	file_put_contents("$dir/eet2-cert.pem", $certificate->getPem());
	file_put_contents("$dir/eet2-key.pem", $other->exportPrivateKeyPem());
	Assert::exception(fn() => Certificate::fromFile("$dir/eet2-cert.pem", null, "$dir/eet2-key.pem"), CertificateException::class, 'The private key does not match the certificate.');
	unlink("$dir/eet2-cert.pem");
	unlink("$dir/eet2-key.pem");
});
