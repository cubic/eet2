<?php

declare(strict_types=1);

use Eet2\Certificate\Certificate;
use Eet2\Certificate\CertificateRenewer;
use Eet2\RenewalException;
use Eet2\Transport\HttpClient;
use Eet2\Transport\HttpResponse;
use Tester\Assert;

require __DIR__ . '/../bootstrap.php';


final class FakeCa implements HttpClient
{
	/** @var list<array{string, string, array<string, string>}> */
	public array $calls = [];


	/** @param array<string, list<HttpResponse>> $responses  "METHOD path" => responses returned in turn */
	public function __construct(
		private array $responses,
	) {
	}


	public function request(string $method, string $url, array $headers = [], ?string $body = null): HttpResponse
	{
		$key = $method . ' ' . substr($url, strlen('https://ca.example/api'));
		$this->calls[] = [$key, $headers['Authorization'] ?? '', $headers];
		$queue = &$this->responses[$key];
		if (!$queue) {
			return new HttpResponse(404, [], '{"code":4,"message":"Unknown object."}');
		}

		return count($queue) > 1 ? array_shift($queue) : $queue[0];
	}
}


function json(int $status, array $data, array $headers = []): HttpResponse
{
	return new HttpResponse($status, $headers, json_encode($data));
}


/**
 * Creates a self-signed certificate for the EIC, standing in for the successor issued by the authority.
 */
function createPkcs12(string $eic = 'CZ00000019', int $days = 800): string
{
	$config = sys_get_temp_dir() . '/eet2-openssl.cnf';
	$randFile = strtr(sys_get_temp_dir(), '\\', '/') . '/eet2-tests.rnd';
	file_put_contents($config, "RANDFILE = $randFile\n[req]\ndistinguished_name = dn\n[dn]\n");
	$options = ['config' => $config, 'private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA, 'digest_alg' => 'sha256'];
	$key = openssl_pkey_new($options);
	$certificate = openssl_csr_sign(openssl_csr_new(['commonName' => $eic], $key, $options), null, $key, $days, $options, random_int(1, PHP_INT_MAX));
	openssl_pkcs12_export($certificate, $pkcs12, $key, PLAYGROUND_P12_PASSWORD);
	while (openssl_error_string() !== false);
	return $pkcs12;
}


function downloadResponse(?string $pkcs12 = null): HttpResponse
{
	return json(200, [
		'pkcs12' => base64_encode($pkcs12 ?? createPkcs12()),
		'password' => PLAYGROUND_P12_PASSWORD,
		'certificate' => ['sn' => '1', 'validFrom' => '2026-05-13 00:00:00+00:00', 'validTo' => '2027-05-14 00:00:00+00:00', 'state' => 'VALID'],
	]);
}


const RequestId = '3fa85f64-5717-4562-b3fc-2c963f66afa6';


test('creates a token verifiable by the certificate', function () {
	$certificate = loadPlaygroundCertificate();
	$token = (new CertificateRenewer)->createToken($certificate, 1_800_000_000);
	[$header, $payload, $signature] = explode('.', $token);
	$decode = fn(string $part) => base64_decode(strtr($part, '-_', '+/'));
	Assert::same(['alg' => 'RS256', 'typ' => 'JWT', 'x5t#S256' => $certificate->getThumbprintSha256()], json_decode($decode($header), true));
	Assert::same(['iat' => 1_800_000_000, 'exp' => 1_800_000_240], json_decode($decode($payload), true));
	Assert::same(1, openssl_verify("$header.$payload", $decode($signature), $certificate->getPem(), OPENSSL_ALGO_SHA256));
	Assert::notContains('=', $token);
});


test('requests, waits, downloads, stores and acknowledges', function () {
	$ca = new FakeCa([
		'GET /request/not-finished' => [json(200, ['count' => 0, 'data' => []])],
		'POST /request/renew' => [json(201, ['reqId' => RequestId])],
		'GET /request/' . RequestId . '/status' => [
			json(200, ['reqId' => RequestId, 'state' => 'INPROCESS', 'pollAfterSeconds' => 3]),
			json(200, ['reqId' => RequestId, 'state' => 'ISSUED']),
		],
		'POST /request/' . RequestId . '/claim-download' => [downloadResponse()],
		'POST /request/' . RequestId . '/ack-download' => [new HttpResponse(204, [], '')],
	]);
	$slept = [];
	$renewer = new CertificateRenewer('https://ca.example/api/', $ca, sleep: function (int $seconds) use (&$slept) {
		$slept[] = $seconds;
	});
	$stored = null;
	$new = $renewer->renew(loadPlaygroundCertificate(), function (Certificate $certificate, string $pkcs12, string $password) use (&$stored, $ca) {
		$stored = [$certificate->getEic(), strlen($pkcs12) > 1000, $password, count($ca->calls)];
	});

	Assert::same('CZ00000019', $new->getEic());
	Assert::notSame(loadPlaygroundCertificate()->getSerialNumber(), $new->getSerialNumber());
	Assert::same(['CZ00000019', true, PLAYGROUND_P12_PASSWORD, 5], $stored); // stored before the acknowledgement
	Assert::same([3], $slept);
	Assert::same([
		'GET /request/not-finished',
		'POST /request/renew',
		'GET /request/' . RequestId . '/status',
		'GET /request/' . RequestId . '/status',
		'POST /request/' . RequestId . '/claim-download',
		'POST /request/' . RequestId . '/ack-download',
	], array_column($ca->calls, 0));
	Assert::match('~^Bearer [\w-]+\.[\w-]+\.[\w-]+$~', $ca->calls[0][1]);
});


test('resumes an unfinished request and does not acknowledge when storing fails', function () {
	$ca = new FakeCa([
		'GET /request/not-finished' => [json(200, ['count' => 1, 'data' => [RequestId]])],
		'GET /request/' . RequestId . '/status' => [json(200, ['reqId' => RequestId, 'state' => 'DELIVERING'])],
		'POST /request/' . RequestId . '/claim-download' => [downloadResponse()],
	]);
	$renewer = new CertificateRenewer('https://ca.example/api', $ca);
	Assert::exception(
		fn() => $renewer->renew(loadPlaygroundCertificate(), fn() => throw new RuntimeException('disk full')),
		RuntimeException::class,
		'disk full',
	);
	Assert::notContains('POST /request/renew', array_column($ca->calls, 0));
	Assert::notContains('POST /request/' . RequestId . '/ack-download', array_column($ca->calls, 0));
});


test('reports rejections, API errors and timeouts', function () {
	$base = ['GET /request/not-finished' => [json(200, ['count' => 0, 'data' => []])], 'POST /request/renew' => [json(201, ['reqId' => RequestId])]];
	$status = 'GET /request/' . RequestId . '/status';
	$certificate = loadPlaygroundCertificate();
	$noSleep = function () {};

	$renewer = new CertificateRenewer('https://ca.example/api', new FakeCa($base + [$status => [json(200, ['state' => 'REJECTED', 'rejectedReason' => 'Selhani kontroly'])]]));
	Assert::exception(fn() => $renewer->renew($certificate, $noSleep), RenewalException::class, 'The renewal request was rejected: Selhani kontroly');

	$renewer = new CertificateRenewer('https://ca.example/api', new FakeCa($base + [$status => [json(200, ['state' => 'INPROCESS', 'pollAfterSeconds' => 20])]]), pollTimeout: 50, sleep: $noSleep);
	Assert::exception(fn() => $renewer->renew($certificate, $noSleep), RenewalException::class, 'The certificate was not issued within 50 s;%a%');

	$renewer = new CertificateRenewer('https://ca.example/api', new FakeCa(['GET /request/not-finished' => [json(401, ['code' => 2, 'message' => 'Unauthorized access.', 'additionalInfo' => 'Unknown certificate'])]]));
	$e = Assert::exception(fn() => $renewer->renew($certificate, $noSleep), RenewalException::class, 'CA EET API GET /request/not-finished failed with HTTP 401: Unauthorized access. (Unknown certificate).');
	Assert::same(401, $e->getCode());

	$renewer = new CertificateRenewer('https://ca.example/api', new FakeCa(['GET /request/not-finished' => [json(200, ['data' => []])], 'POST /request/renew' => [json(429, ['code' => 6, 'message' => 'Too many requests.'], ['retry-after' => '60'])]]));
	Assert::exception(fn() => $renewer->renew($certificate, $noSleep), RenewalException::class, '%a%HTTP 429: Too many requests., retry after 60 s.');
});


test('renews a certificate file in place only when it is about to expire', function () {
	$dir = sys_get_temp_dir() . '/eet2-renew-' . bin2hex(random_bytes(4));
	mkdir($dir);
	$file = "$dir/cert.p12";
	copy(FIXTURES_DIR . '/CA_EET-Playground-CZ00000019.p12', $file);
	$ca = new FakeCa([
		'GET /request/not-finished' => [json(200, ['count' => 0, 'data' => []])],
		'POST /request/renew' => [json(201, ['reqId' => RequestId])],
		'GET /request/' . RequestId . '/status' => [json(200, ['reqId' => RequestId, 'state' => 'ISSUED'])],
		'POST /request/' . RequestId . '/claim-download' => [downloadResponse()],
		'POST /request/' . RequestId . '/ack-download' => [new HttpResponse(204, [], '')],
	]);
	$renewer = new CertificateRenewer('https://ca.example/api', $ca);

	Assert::null($renewer->renewFile($file, PLAYGROUND_P12_PASSWORD, before: new DateInterval('P1D')));
	Assert::same([], $ca->calls);

	$new = $renewer->renewFile($file, PLAYGROUND_P12_PASSWORD, before: new DateInterval('P2Y'));
	Assert::same('CZ00000019', $new->getEic());
	$old = loadPlaygroundCertificate();
	Assert::notSame($old->getSerialNumber(), $new->getSerialNumber());
	Assert::match("-----BEGIN CERTIFICATE-----%A%-----BEGIN ENCRYPTED PRIVATE KEY-----%A%", file_get_contents($file));
	Assert::same($new->getThumbprintSha256(), Certificate::fromFile($file, PLAYGROUND_P12_PASSWORD)->getThumbprintSha256()); // same path and password keep working
	$backups = glob("$file.bak-*");
	Assert::count(1, $backups);
	Assert::same($old->getThumbprintSha256(), Certificate::fromFile($backups[0], PLAYGROUND_P12_PASSWORD)->getThumbprintSha256());
	Assert::same([], glob("$dir/*.new-*"));
	Assert::count(1, glob("$dir/*.lock")); // kept on purpose

	array_map('unlink', glob("$dir/*"));
	rmdir($dir);
});


test('refuses a certificate that is not a successor of the current one and keeps the file intact', function () {
	$dir = sys_get_temp_dir() . '/eet2-renew-' . bin2hex(random_bytes(4));
	mkdir($dir);
	$file = "$dir/cert.p12";
	copy(FIXTURES_DIR . '/CA_EET-Playground-CZ00000019.p12', $file);
	$original = file_get_contents($file);
	$cases = [
		'The renewed certificate belongs to another taxpayer (CZ8551015704 instead of CZ00000019).' => file_get_contents(FIXTURES_DIR . '/CA_EET-Playground-CZ8551015704.p12'),
		'The certification authority returned the current certificate instead of a new one.' => $original,
		'The renewed certificate does not extend the validity of the current one.' => createPkcs12(days: 10),
	];
	foreach ($cases as $message => $pkcs12) {
		$ca = new FakeCa([
			'GET /request/not-finished' => [json(200, ['count' => 1, 'data' => [RequestId]])],
			'GET /request/' . RequestId . '/status' => [json(200, ['reqId' => RequestId, 'state' => 'ISSUED'])],
			'POST /request/' . RequestId . '/claim-download' => [downloadResponse($pkcs12)],
			'POST /request/' . RequestId . '/ack-download' => [new HttpResponse(204, [], '')],
		]);
		$renewer = new CertificateRenewer('https://ca.example/api', $ca);
		Assert::exception(fn() => $renewer->renewFile($file, PLAYGROUND_P12_PASSWORD, before: new DateInterval('P2Y')), RenewalException::class, $message);
		Assert::notContains('POST /request/' . RequestId . '/ack-download', array_column($ca->calls, 0));
		Assert::same($original, file_get_contents($file));
		Assert::same([$file, "$file.lock"], glob("$dir/*"));
	}

	array_map('unlink', glob("$dir/*"));
	rmdir($dir);
});


test('replaces a separate certificate and key together and refuses a concurrent run', function () {
	$dir = sys_get_temp_dir() . '/eet2-renew-' . bin2hex(random_bytes(4));
	mkdir($dir);
	$old = loadPlaygroundCertificate();
	file_put_contents("$dir/cert.pem", $old->getPem());
	file_put_contents("$dir/key.pem", $old->exportPrivateKeyPem('secret'));
	$ca = new FakeCa([
		'GET /request/not-finished' => [json(200, ['count' => 1, 'data' => [RequestId]])],
		'GET /request/' . RequestId . '/status' => [json(200, ['reqId' => RequestId, 'state' => 'ISSUED'])],
		'POST /request/' . RequestId . '/claim-download' => [downloadResponse()],
		'POST /request/' . RequestId . '/ack-download' => [new HttpResponse(204, [], '')],
	]);
	$renewer = new CertificateRenewer('https://ca.example/api', $ca);

	$lock = fopen("$dir/cert.pem.lock", 'c');
	flock($lock, LOCK_EX);
	Assert::exception(fn() => $renewer->renewFile("$dir/cert.pem", 'secret', "$dir/key.pem", new DateInterval('P2Y')), RenewalException::class, "Another renewal of '%a%cert.pem' is in progress.");
	Assert::same([], $ca->calls);
	flock($lock, LOCK_UN);
	fclose($lock);

	$new = $renewer->renewFile("$dir/cert.pem", 'secret', "$dir/key.pem", new DateInterval('P2Y'));
	Assert::same($new->getThumbprintSha256(), Certificate::fromFile("$dir/cert.pem", 'secret', "$dir/key.pem")->getThumbprintSha256());
	Assert::count(1, glob("$dir/cert.pem.bak-*"));
	Assert::count(1, glob("$dir/key.pem.bak-*"));

	array_map('unlink', glob("$dir/*"));
	rmdir($dir);
});
