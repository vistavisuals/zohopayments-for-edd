<?php
defined('ABSPATH') || exit;

final class Zoho_EDD_Crypto {
    private const PREFIX_GCM     = 'zedd2:';
    private const PREFIX_CBC_MAC = 'zedd1m:';
    private const PREFIX_LEGACY  = 'zedd1:';

    private static function key(): string {
        return hash('sha256', wp_salt('auth'), true);
    }

    private static function supports_gcm(): bool {
        if (!function_exists('openssl_get_cipher_methods')) {
            return false;
        }
        $methods = array_map('strtolower', openssl_get_cipher_methods(true));
        return in_array('aes-256-gcm', $methods, true);
    }

    public static function encrypt(string $plain): string {
        if ($plain === '' || !function_exists('openssl_encrypt')) {
            return '';
        }

        $key = self::key();

        try {
            // Prefer authenticated encryption (AES-256-GCM) when supported by OpenSSL.
            if (self::supports_gcm()) {
                $iv  = random_bytes(12);
                $tag = '';
                $enc = openssl_encrypt($plain, 'aes-256-gcm', $key, OPENSSL_RAW_DATA, $iv, $tag, '', 16);
                if ($enc !== false && strlen($tag) === 16) {
                    return self::PREFIX_GCM . base64_encode($iv . $tag . $enc);
                }
            }

            // Fallback: AES-256-CBC with Encrypt-then-MAC (separate derived keys, no downgrade).
            $enc_key = hash_hmac('sha256', 'zoho-edd-enc', $key, true);
            $mac_key = hash_hmac('sha256', 'zoho-edd-mac', $key, true);
            $iv      = random_bytes(16);
            $enc     = openssl_encrypt($plain, 'aes-256-cbc', $enc_key, OPENSSL_RAW_DATA, $iv);
            if ($enc === false) {
                return '';
            }
            $mac = hash_hmac('sha256', $iv . $enc, $mac_key, true);
            return self::PREFIX_CBC_MAC . base64_encode($iv . $mac . $enc);
        } catch (Throwable $e) {
            return '';
        }
    }

    public static function decrypt(string $cipher): string {
        if ($cipher === '' || !function_exists('openssl_decrypt')) {
            return '';
        }

        $key = self::key();

        if (strpos($cipher, self::PREFIX_GCM) === 0) {
            if (!self::supports_gcm()) {
                return '';
            }
            $raw = base64_decode(substr($cipher, strlen(self::PREFIX_GCM)), true);
            if ($raw === false || strlen($raw) < 29) {
                return '';
            }
            $iv  = substr($raw, 0, 12);
            $tag = substr($raw, 12, 16);
            $enc = substr($raw, 28);
            $out = openssl_decrypt($enc, 'aes-256-gcm', $key, OPENSSL_RAW_DATA, $iv, $tag);
            return $out === false ? '' : trim((string) $out);
        }

        if (strpos($cipher, self::PREFIX_CBC_MAC) === 0) {
            $raw = base64_decode(substr($cipher, strlen(self::PREFIX_CBC_MAC)), true);
            if ($raw === false || strlen($raw) < 49) {
                return '';
            }
            $enc_key  = hash_hmac('sha256', 'zoho-edd-enc', $key, true);
            $mac_key  = hash_hmac('sha256', 'zoho-edd-mac', $key, true);
            $iv       = substr($raw, 0, 16);
            $mac      = substr($raw, 16, 32);
            $enc      = substr($raw, 48);
            $expected = hash_hmac('sha256', $iv . $enc, $mac_key, true);
            if (!hash_equals($expected, $mac)) {
                return '';
            }
            $out = openssl_decrypt($enc, 'aes-256-cbc', $enc_key, OPENSSL_RAW_DATA, $iv);
            return $out === false ? '' : trim((string) $out);
        }

        // Read-only legacy compatibility for tokens stored before authenticated encryption.
        if (strpos($cipher, self::PREFIX_LEGACY) === 0) {
            $raw = base64_decode(substr($cipher, strlen(self::PREFIX_LEGACY)), true);
            if ($raw === false || strlen($raw) < 17) {
                return '';
            }
            $out = openssl_decrypt(substr($raw, 16), 'aes-256-cbc', $key, OPENSSL_RAW_DATA, substr($raw, 0, 16));
            return $out === false ? '' : trim((string) $out);
        }

        return '';
    }
}
