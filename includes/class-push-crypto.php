<?php
/**
 * Web Push message encryption (RFC 8291, "aes128gcm" content coding of RFC 8188).
 *
 * Push messages carry a small payload (the bit's ID) so the service worker shows the right
 * post even when several are published in quick succession. Uses only PHP's OpenSSL and
 * hash extensions (PHP 7.3+ for openssl_pkey_derive()).
 *
 * @package BitStream
 */

if (!defined('ABSPATH')) {
    exit;
}

class BitStream_Push_Crypto
{
    /** DER prefix of a SubjectPublicKeyInfo for an uncompressed P-256 point. */
    const P256_SPKI_PREFIX = '3059301306072a8648ce3d020106082a8648ce3d030107034200';

    /** Record size advertised in the header (one record is enough for our tiny payloads). */
    const RECORD_SIZE = 4096;

    /**
     * Whether this server can encrypt push payloads.
     *
     * @return bool
     */
    public static function is_supported()
    {
        return function_exists('openssl_pkey_derive')
            && function_exists('openssl_pkey_new')
            && in_array('aes-128-gcm', openssl_get_cipher_methods(), true);
    }

    /**
     * Encrypts a payload for one subscription.
     *
     * @param string $payload Plain-text payload (well under 3 KB).
     * @param string $p256dh  Subscription's base64url P-256 public key.
     * @param string $auth    Subscription's base64url auth secret.
     * @return string|false Request body, or false when encryption is not possible.
     */
    public static function encrypt($payload, $p256dh, $auth)
    {
        if (!self::is_supported() || strlen($payload) > self::RECORD_SIZE - 120) {
            return false;
        }

        $ua_public = BitStream_Push_Notifications::base64url_decode((string) $p256dh);
        $auth_secret = BitStream_Push_Notifications::base64url_decode((string) $auth);
        if (strlen($ua_public) !== 65 || $ua_public[0] !== "\x04" || strlen($auth_secret) < 16) {
            return false;
        }

        $peer = openssl_pkey_get_public(self::public_key_pem($ua_public));
        $local = openssl_pkey_new(['curve_name' => 'prime256v1', 'private_key_type' => OPENSSL_KEYTYPE_EC]);
        if (!$peer || !$local) {
            return false;
        }

        $details = openssl_pkey_get_details($local);
        if (empty($details['ec']['x']) || empty($details['ec']['y'])) {
            return false;
        }
        $as_public = "\x04" . self::pad32($details['ec']['x']) . self::pad32($details['ec']['y']);

        $ecdh_secret = openssl_pkey_derive($peer, $local, 32);
        if ($ecdh_secret === false || strlen($ecdh_secret) !== 32) {
            return false;
        }

        $salt = random_bytes(16);
        list($cek, $nonce) = self::derive_keys($ecdh_secret, $auth_secret, $ua_public, $as_public, $salt);

        $tag = '';
        // "\x02" marks the last (and only) record; no padding.
        $ciphertext = openssl_encrypt($payload . "\x02", 'aes-128-gcm', $cek, OPENSSL_RAW_DATA, $nonce, $tag, '', 16);
        if ($ciphertext === false) {
            return false;
        }

        return $salt . pack('N', self::RECORD_SIZE) . chr(strlen($as_public)) . $as_public . $ciphertext . $tag;
    }

    /**
     * RFC 8291 key schedule: returns [content encryption key, nonce].
     *
     * @return string[]
     */
    public static function derive_keys($ecdh_secret, $auth_secret, $ua_public, $as_public, $salt)
    {
        $key_info = "WebPush: info\x00" . $ua_public . $as_public;
        $ikm = self::hkdf($auth_secret, $ecdh_secret, $key_info, 32);
        $cek = self::hkdf($salt, $ikm, "Content-Encoding: aes128gcm\x00", 16);
        $nonce = self::hkdf($salt, $ikm, "Content-Encoding: nonce\x00", 12);
        return [$cek, $nonce];
    }

    /**
     * HKDF-SHA256 (extract + expand, output ≤ 32 bytes).
     */
    private static function hkdf($salt, $ikm, $info, $length)
    {
        $prk = hash_hmac('sha256', $ikm, $salt, true);
        return substr(hash_hmac('sha256', $info . "\x01", $prk, true), 0, $length);
    }

    /**
     * PEM public key for an uncompressed P-256 point.
     *
     * @param string $point 65-byte uncompressed point.
     * @return string
     */
    public static function public_key_pem($point)
    {
        $der = hex2bin(self::P256_SPKI_PREFIX) . $point;
        return "-----BEGIN PUBLIC KEY-----\n" . chunk_split(base64_encode($der), 64, "\n") . "-----END PUBLIC KEY-----\n";
    }

    /** A key coordinate at its full 32 bytes (OpenSSL leaves out leading zeros). */
    public static function pad32($bytes)
    {
        return str_pad($bytes, 32, "\x00", STR_PAD_LEFT);
    }
}
