<?php

declare(strict_types=1);

namespace Eet2\Certificate;

use Eet2\CertificateException;
use function array_fill, base64_encode, bin2hex, chr, chunk_split, count, hash, hash_equals, hash_hmac, hexdec, intdiv, mb_convert_encoding,
	openssl_decrypt, ord, str_repeat, strlen, substr;


/**
 * Reader of PKCS#12 containers protected by the legacy password-based schemes of RFC 7292 (RC2-40 or RC2-128
 * for certificates, 3DES for the key, SHA-1 MAC). CA EET issues cash-register certificates in this format and
 * OpenSSL 3 cannot open it without the legacy provider, which is rarely available on web hostings.
 *
 * @internal
 */
final class LegacyPkcs12
{
	private const OidData = '2a864886f70d010701';
	private const OidEncryptedData = '2a864886f70d010706';
	private const OidKeyBag = '2a864886f70d010c0a0101';
	private const OidShroudedKeyBag = '2a864886f70d010c0a0102';
	private const OidCertBag = '2a864886f70d010c0a0103';
	private const OidX509Certificate = '2a864886f70d01091601';
	private const OidPbe3Des = '2a864886f70d010c0103';
	private const OidPbe2Des = '2a864886f70d010c0104';
	private const OidPbeRc2_128 = '2a864886f70d010c0105';
	private const OidPbeRc2_40 = '2a864886f70d010c0106';

	/** MAC digest algorithms: OID => [hash name, output size, block size] */
	private const Digests = [
		'2b0e03021a' => ['sha1', 20, 64],
		'608648016503040201' => ['sha256', 32, 64],
		'608648016503040203' => ['sha512', 64, 128],
	];

	private const TagInteger = 0x02;
	private const TagOctetString = 0x04;
	private const TagSequence = 0x30;
	private const TagContext0 = 0xA0;

	private const Rc2PiTable = 'd978f9c419ddb5ed28e9fd794aa0d89dc67e37832b76538e624c6488448bfba2'
		. '179a59f587b34f1361456d8d09817d32bd8f40eb86b77b0bf09521225c6b4e82'
		. '54d66593ce60b21c7356c014a78cf1dc1275ca1f3bbee4d1423dd430a33cb626'
		. '6fbf0eda4669075727f21d9bbc944303f811c7f690ef3ee706c3d52fc8661ed7'
		. '08e8eade8052eef784aa72ac354d6a2a961ad2715a1549744b9fd05e0418a4ec'
		. 'c2e0416e0f51cbcc2491af50a1f47039997c3a8523b8b47afc02365b25559731'
		. '2d5dfa98e38a92ae05df2910676cbac9d300e6cfe19ea82c6316013f58e289a9'
		. '0d38341bab33ffb0bb480c5fb9b1cd2ec5f3db47e5a59c770aa62068fe7fc1ad';


	/**
	 * @return array{key: string, certificates: list<string>}  PEM private key and PEM certificates in file order
	 * @throws CertificateException
	 */
	public static function read(string $data, string $password): array
	{
		$pfx = self::children(self::element($data, 0, self::TagSequence)[1]);
		if (count($pfx) < 2) {
			throw new CertificateException('The PKCS#12 structure is not valid.');
		}

		[$contentType, $content] = self::contentInfo($pfx[1]);
		if ($contentType !== self::OidData) {
			throw new CertificateException('Unsupported PKCS#12 structure (signed containers are not supported).');
		}

		$authSafe = self::octetString($content);
		if (isset($pfx[2])) {
			self::verifyMac($pfx[2], $authSafe, $password);
		}

		$key = null;
		$certificates = [];
		foreach (self::children(self::element($authSafe, 0, self::TagSequence)[1]) as $part) {
			[$type, $content] = self::contentInfo($part);
			if ($type === self::OidData) {
				$safeContents = self::octetString($content);

			} elseif ($type === self::OidEncryptedData) {
				$encryptedData = self::children(self::expect($content, self::TagSequence));
				$info = self::children(self::expect($encryptedData[1] ?? [0, ''], self::TagSequence));
				if (count($info) < 3) {
					continue;
				}

				$safeContents = self::decrypt($info[1], self::implicitOctetString($info[2]), $password);

			} else {
				continue;
			}

			foreach (self::children(self::element($safeContents, 0, self::TagSequence)[1]) as $bag) {
				$items = self::children(self::expect($bag, self::TagSequence));
				$bagId = bin2hex($items[0][1] ?? '');
				$value = self::children(self::expect($items[1] ?? [0, ''], self::TagContext0))[0] ?? [0, '', ''];

				if ($bagId === self::OidCertBag) {
					$certBag = self::children(self::expect($value, self::TagSequence));
					if (bin2hex($certBag[0][1] ?? '') === self::OidX509Certificate) {
						$der = self::octetString(self::children(self::expect($certBag[1], self::TagContext0))[0]);
						$certificates[] = self::pem('CERTIFICATE', $der);
					}

				} elseif ($bagId === self::OidShroudedKeyBag) {
					$encrypted = self::children(self::expect($value, self::TagSequence));
					$key ??= self::pem('PRIVATE KEY', self::decrypt($encrypted[0], self::octetString($encrypted[1]), $password));

				} elseif ($bagId === self::OidKeyBag) {
					$key ??= self::pem('PRIVATE KEY', $value[2]);
				}
			}
		}

		if ($key === null || !$certificates) {
			throw new CertificateException('The PKCS#12 container does not contain a private key and a certificate.');
		}

		return ['key' => $key, 'certificates' => $certificates];
	}


	/**
	 * Derives key material by the PKCS#12 key derivation function (RFC 7292, appendix B.2).
	 * @param  int  $id  1 = encryption key, 2 = initialization vector, 3 = MAC key
	 * @param  int<1, max>  $blockSize
	 */
	public static function deriveKey(
		string $hash,
		int $blockSize,
		string $password,
		string $salt,
		int $iterations,
		int $id,
		int $length,
	): string
	{
		$passwordBmp = mb_convert_encoding($password, 'UTF-16BE', 'UTF-8') . "\x00\x00";
		$diversifier = str_repeat(chr($id), $blockSize);
		$input = self::fill($salt, $blockSize) . self::fill($passwordBmp, $blockSize);
		$result = '';
		while (true) {
			$digest = hash($hash, $diversifier . $input, binary: true);
			for ($i = 1; $i < $iterations; $i++) {
				$digest = hash($hash, $digest, binary: true);
			}

			$result .= $digest;
			if (strlen($result) >= $length) {
				return substr($result, 0, $length);
			}

			$addend = self::fill($digest, $blockSize, exact: true);
			$next = '';
			for ($block = 0; $block < strlen($input); $block += $blockSize) {
				$carry = 1;
				$sum = '';
				for ($i = $blockSize - 1; $i >= 0; $i--) {
					$carry += ord($input[$block + $i]) + ord($addend[$i]);
					$sum = chr($carry & 0xFF) . $sum;
					$carry >>= 8;
				}

				$next .= $sum;
			}

			$input = $next;
		}
	}


	/**
	 * Decrypts data encrypted by RC2 in CBC mode (RFC 2268) and removes the padding.
	 */
	public static function decryptRc2Cbc(string $data, string $key, string $iv, int $effectiveBits): string
	{
		if ($data === '' || strlen($data) % 8 !== 0 || strlen($iv) !== 8) {
			throw new CertificateException('Failed to decrypt PKCS#12 data (invalid length).');
		}

		$k = self::expandRc2Key($key, $effectiveBits);
		$shifts = [1, 2, 3, 5];
		$plain = '';
		$previous = $iv;
		for ($offset = 0; $offset < strlen($data); $offset += 8) {
			$block = substr($data, $offset, 8);
			$r = [];
			for ($i = 0; $i < 4; $i++) {
				$r[$i] = ord($block[2 * $i]) | (ord($block[2 * $i + 1]) << 8);
			}

			$j = 63;
			foreach ([5, 6, 5] as $phase => $rounds) {
				if ($phase > 0) { // reverse mashing round
					for ($i = 3; $i >= 0; $i--) {
						$r[$i] = ($r[$i] - $k[$r[($i + 3) & 3] & 63]) & 0xFFFF;
					}
				}

				for ($round = 0; $round < $rounds; $round++) { // reverse mixing round
					for ($i = 3; $i >= 0; $i--) {
						$s = $shifts[$i];
						$r[$i] = (($r[$i] >> $s) | ($r[$i] << (16 - $s))) & 0xFFFF;
						$a = $r[($i + 3) & 3];
						$r[$i] = ($r[$i] - $k[$j--] - ($a & $r[($i + 2) & 3]) - ((~$a & 0xFFFF) & $r[($i + 1) & 3])) & 0xFFFF;
					}
				}
			}

			$decrypted = '';
			for ($i = 0; $i < 4; $i++) {
				$decrypted .= chr($r[$i] & 0xFF) . chr($r[$i] >> 8);
			}

			$plain .= $decrypted ^ $previous;
			$previous = $block;
		}

		$padding = ord($plain[-1]);
		if ($padding < 1 || $padding > 8 || substr($plain, -$padding) !== str_repeat(chr($padding), $padding)) {
			throw new CertificateException('Failed to decrypt PKCS#12 data (wrong password).');
		}

		return substr($plain, 0, -$padding);
	}


	/**
	 * @return list<int>  64 sixteen-bit subkeys
	 */
	private static function expandRc2Key(string $key, int $effectiveBits): array
	{
		$pi = [];
		for ($i = 0; $i < 256; $i++) {
			$pi[$i] = (int) hexdec(substr(self::Rc2PiTable, 2 * $i, 2));
		}

		$length = strlen($key);
		$l = array_fill(0, 128, 0);
		for ($i = 0; $i < $length; $i++) {
			$l[$i] = ord($key[$i]);
		}

		for ($i = $length; $i < 128; $i++) {
			$l[$i] = $pi[($l[$i - 1] + $l[$i - $length]) & 0xFF];
		}

		$t8 = intdiv($effectiveBits + 7, 8);
		$mask = 0xFF >> (8 * $t8 - $effectiveBits);
		$l[128 - $t8] = $pi[$l[128 - $t8] & $mask];
		for ($i = 127 - $t8; $i >= 0; $i--) {
			$l[$i] = $pi[$l[$i + 1] ^ $l[$i + $t8]];
		}

		$k = [];
		for ($i = 0; $i < 64; $i++) {
			$k[] = $l[2 * $i] | ($l[2 * $i + 1] << 8);
		}

		return $k;
	}


	/**
	 * @param  array{int, string, string}  $algorithm  AlgorithmIdentifier element
	 */
	private static function decrypt(array $algorithm, string $data, string $password): string
	{
		$items = self::children(self::expect($algorithm, self::TagSequence));
		$oid = bin2hex($items[0][1] ?? '');
		$params = self::children(self::expect($items[1] ?? [0, ''], self::TagSequence));
		$salt = self::octetString($params[0] ?? [0, '']);
		$iterations = self::integer($params[1] ?? [0, '']);
		$derive = fn(int $id, int $length): string => self::deriveKey('sha1', 64, $password, $salt, $iterations, $id, $length);

		switch ($oid) {
			case self::OidPbe3Des:
			case self::OidPbe2Des:
				$key = $derive(1, $oid === self::OidPbe3Des ? 24 : 16);
				if (strlen($key) === 16) {
					$key .= substr($key, 0, 8);
				}

				$plain = openssl_decrypt($data, 'des-ede3-cbc', $key, OPENSSL_RAW_DATA, $derive(2, 8));
				if ($plain === false) {
					throw new CertificateException('Failed to decrypt PKCS#12 data (wrong password).');
				}

				return $plain;

			case self::OidPbeRc2_40:
				return self::decryptRc2Cbc($data, $derive(1, 5), $derive(2, 8), 40);

			case self::OidPbeRc2_128:
				return self::decryptRc2Cbc($data, $derive(1, 16), $derive(2, 8), 128);

			default:
				throw new CertificateException("Unsupported PKCS#12 encryption algorithm (OID $oid).");
		}
	}


	/**
	 * @param  array{int, string, string}  $macData
	 */
	private static function verifyMac(array $macData, string $authSafe, string $password): void
	{
		$items = self::children(self::expect($macData, self::TagSequence));
		$digestInfo = self::children(self::expect($items[0] ?? [0, ''], self::TagSequence));
		$oid = bin2hex(self::children(self::expect($digestInfo[0] ?? [0, ''], self::TagSequence))[0][1] ?? '');
		if (!isset(self::Digests[$oid])) {
			throw new CertificateException("Unsupported PKCS#12 MAC algorithm (OID $oid).");
		}

		[$hash, $size, $blockSize] = self::Digests[$oid];
		$salt = self::octetString($items[1] ?? [0, '']);
		$iterations = isset($items[2]) ? self::integer($items[2]) : 1;
		$key = self::deriveKey($hash, $blockSize, $password, $salt, $iterations, 3, $size);
		if (!hash_equals(self::octetString($digestInfo[1] ?? [0, '']), hash_hmac($hash, $authSafe, $key, binary: true))) {
			throw new CertificateException('Wrong PKCS#12 password or corrupted file (MAC verification failed).');
		}
	}


	private static function fill(string $value, int $blockSize, bool $exact = false): string
	{
		if ($value === '') {
			return '';
		}

		$length = $exact ? $blockSize : $blockSize * intdiv(strlen($value) + $blockSize - 1, $blockSize);
		return substr(str_repeat($value, intdiv($length, strlen($value)) + 1), 0, $length);
	}


	private static function pem(string $label, string $der): string
	{
		return "-----BEGIN $label-----\n" . chunk_split(base64_encode($der), 64, "\n") . "-----END $label-----\n";
	}


	/**
	 * Reads one DER element.
	 * @return array{int, string, string, int}  tag, content, whole element, offset of the next element
	 */
	private static function element(string $der, int $offset, ?int $expectedTag = null): array
	{
		$start = $offset;
		$total = strlen($der);
		if ($offset + 2 > $total) {
			throw new CertificateException('The PKCS#12 structure is not valid (unexpected end of data).');
		}

		$tag = ord($der[$offset++]);
		$length = ord($der[$offset++]);
		if ($length === 0x80) {
			throw new CertificateException('PKCS#12 files in BER encoding with indefinite lengths are not supported.');
		}

		if ($length > 0x80) {
			$count = $length & 0x7F;
			if ($count > 4 || $offset + $count > $total) {
				throw new CertificateException('The PKCS#12 structure is not valid.');
			}

			$length = 0;
			for ($i = 0; $i < $count; $i++) {
				$length = ($length << 8) | ord($der[$offset++]);
			}
		}

		if ($offset + $length > $total || ($expectedTag !== null && $tag !== $expectedTag)) {
			throw new CertificateException('The PKCS#12 structure is not valid.');
		}

		return [$tag, substr($der, $offset, $length), substr($der, $start, $offset + $length - $start), $offset + $length];
	}


	/**
	 * @return list<array{int, string, string}>  tag, content and whole encoding of each nested element
	 */
	private static function children(string $content): array
	{
		$result = [];
		for ($offset = 0; $offset < strlen($content);) {
			[$tag, $value, $raw, $offset] = self::element($content, $offset);
			$result[] = [$tag, $value, $raw];
		}

		return $result;
	}


	/**
	 * @param  array{int, string, 2?: string}  $element
	 */
	private static function expect(array $element, int $tag): string
	{
		if ($element[0] !== $tag) {
			throw new CertificateException('The PKCS#12 structure is not valid.');
		}

		return $element[1];
	}


	/**
	 * @param  array{int, string, string}  $element  ContentInfo
	 * @return array{string, array{int, string, string}}  content type OID in hex and the content element
	 */
	private static function contentInfo(array $element): array
	{
		$items = self::children(self::expect($element, self::TagSequence));
		$content = self::children(self::expect($items[1] ?? [0, ''], self::TagContext0))[0] ?? null;
		if ($content === null) {
			throw new CertificateException('The PKCS#12 structure is not valid.');
		}

		return [bin2hex($items[0][1]), $content];
	}


	/**
	 * @param  array{int, string, 2?: string}  $element
	 */
	private static function octetString(array $element): string
	{
		if ($element[0] === (self::TagOctetString | 0x20)) { // constructed form split into chunks
			$result = '';
			foreach (self::children($element[1]) as $chunk) {
				$result .= self::octetString($chunk);
			}

			return $result;
		}

		return self::expect($element, self::TagOctetString);
	}


	/**
	 * Reads the content of an element tagged [0] IMPLICIT OCTET STRING.
	 * @param  array{int, string, string}  $element
	 */
	private static function implicitOctetString(array $element): string
	{
		if ($element[0] === 0x80) {
			return $element[1];
		}

		$result = '';
		foreach (self::children(self::expect($element, self::TagContext0)) as $chunk) {
			$result .= self::octetString($chunk);
		}

		return $result;
	}


	/**
	 * @param  array{int, string, 2?: string}  $element
	 */
	private static function integer(array $element): int
	{
		$bytes = self::expect($element, self::TagInteger);
		if ($bytes === '' || strlen($bytes) > 4) {
			throw new CertificateException('The PKCS#12 structure is not valid.');
		}

		$value = 0;
		for ($i = 0; $i < strlen($bytes); $i++) {
			$value = ($value << 8) | ord($bytes[$i]);
		}

		return $value;
	}
}
