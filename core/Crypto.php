<?php
/*
 * SCPT Link Server - signature check. Clients sign with ECDSA P-256 / SHA-256 (what Java's SHA256withECDSA produces: a DER
 * signature) and send the key as X.509 SubjectPublicKeyInfo. The server never sees any other key and holds no secret.
 */

namespace ScptLink;

final class Crypto {

	/** SubjectPublicKeyInfo header of an uncompressed P-256 key: the whole key is this + 65 bytes (0x04, X, Y) */
	const SPKI_P256_PREFIX = '3059301306072a8648ce3d020106082a8648ce3d030107034200';

	private function __construct() {
	}

	public static function haveOpenssl() {
		return function_exists('openssl_verify');
	}

	/** The key as bytes when it is a plain P-256 SPKI, else null (checked by shape before OpenSSL sees it) */
	public static function parseKey($base64) {
		if (!is_string($base64) || $base64 === '' || strlen($base64) > 160) {
			return null;
		}
		$der = base64_decode($base64, true);
		if ($der === false || strlen($der) !== 91 || strpos(bin2hex($der), self::SPKI_P256_PREFIX) !== 0 || $der[26] !== "\x04") {
			return null;
		}
		return $der;
	}

	/** Handle of a key: the first 128 bits of its SHA-256, in hex. Nobody can claim a handle without the key. */
	public static function handleOf($der) {
		return substr(hash('sha256', $der), 0, 32);
	}

	public static function verify($der, $message, $signatureBase64) {
		if (!self::haveOpenssl()) {
			return false;
		}
		$signature = is_string($signatureBase64) && strlen($signatureBase64) <= 200 ? base64_decode($signatureBase64, true) : false;
		if ($signature === false || $signature === '' || strlen($signature) > 80) {
			return false;
		}
		$pem = "-----BEGIN PUBLIC KEY-----\n" . chunk_split(base64_encode($der), 64, "\n") . "-----END PUBLIC KEY-----\n";
		$key = openssl_pkey_get_public($pem);
		if ($key === false) {
			return false;
		}
		return openssl_verify($message, $signature, $key, OPENSSL_ALGO_SHA256) === 1;
	}
}
