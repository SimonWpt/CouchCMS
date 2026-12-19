<?php

declare(strict_types=1);

namespace CouchCMS\Security;

use InvalidArgumentException;
use NoDiscard;
use RuntimeException;
use SensitiveParameter;
use SodiumException;

final class CryptoService
{
    private const string ALPHABET = 'ABCDEFGHIJKLMNOPQRSTUVWXYZ0123456789abcdefghijklmnopqrstuvwxyz';

    #[NoDiscard]
    public function generateRandomKey(int $length = 64): string
    {
        if ($length < 1) {
            throw new InvalidArgumentException('Key length must be at least 1.');
        }

        $maxIndex = strlen(self::ALPHABET) - 1;
        $key = '';

        for ($i = 0; $i < $length; ++$i) {
            $key .= self::ALPHABET[random_int(0, $maxIndex)];
        }

        return $key;
    }

    #[NoDiscard]
    public function generateTokenBytes(int $bytes = 32): string
    {
        if ($bytes < 16) {
            throw new InvalidArgumentException('Token byte length must be at least 16.');
        }

        return bin2hex(random_bytes($bytes));
    }

    #[NoDiscard]
    public function hmacSha256(string $data, #[SensitiveParameter] string $key): string
    {
        return hash_hmac('sha256', $data, $key);
    }

    #[NoDiscard]
    public function verifyHmac(string $expectedHex, string $actualHex): bool
    {
        if ($expectedHex === '' || $actualHex === '') {
            return false;
        }

        return hash_equals($expectedHex, $actualHex);
    }

    #[NoDiscard]
    public function encrypt(#[SensitiveParameter] string $plaintext, #[SensitiveParameter] string $secret): string
    {
        $key = $this->deriveKey($secret);
        $nonce = random_bytes(SODIUM_CRYPTO_AEAD_XCHACHA20POLY1305_IETF_NPUBBYTES);

        try {
            $ciphertext = sodium_crypto_aead_xchacha20poly1305_ietf_encrypt($plaintext, '', $nonce, $key);
        } catch (SodiumException $sodiumException) {
            throw new RuntimeException('Encryption failed.', 0, $sodiumException);
        } finally {
            sodium_memzero($key);
        }

        return rtrim(strtr(base64_encode($nonce . $ciphertext), '+/', '-_'), '=');
    }

    #[NoDiscard]
    public function decrypt(string $token, #[SensitiveParameter] string $secret): ?string
    {
        if ($token === '') {
            return null;
        }

        $padded = strtr($token, '-_', '+/');
        $remainder = strlen($padded) % 4;
        if ($remainder > 0) {
            $padded .= str_repeat('=', 4 - $remainder);
        }

        $decoded = base64_decode($padded, true);
        if ($decoded === false) {
            return null;
        }

        $nonceLength = SODIUM_CRYPTO_AEAD_XCHACHA20POLY1305_IETF_NPUBBYTES;
        if (strlen($decoded) <= $nonceLength) {
            return null;
        }

        $nonce = substr($decoded, 0, $nonceLength);
        $ciphertext = substr($decoded, $nonceLength);
        $key = $this->deriveKey($secret);

        try {
            $plaintext = sodium_crypto_aead_xchacha20poly1305_ietf_decrypt($ciphertext, '', $nonce, $key);
        } catch (SodiumException) {
            return null;
        } finally {
            sodium_memzero($key);
        }

        return $plaintext === false ? null : $plaintext;
    }

    private function deriveKey(#[SensitiveParameter] string $secret): string
    {
        return hash('sha256', $secret, true);
    }
}
