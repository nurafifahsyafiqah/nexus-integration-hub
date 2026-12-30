<?php
declare(strict_types=1);

namespace Nexus;

/** Encrypts destination credentials before they are stored. */
final class Secrets
{
    public function __construct(private readonly string $key) {}

    public static function fromFile(string $path): self
    {
        if (!is_file($path)) {
            file_put_contents($path, base64_encode(sodium_crypto_secretbox_keygen()));
            chmod($path, 0600);
        }
        return new self(base64_decode(file_get_contents($path), true));
    }

    public function encrypt(string $plain): string
    {
        $nonce = random_bytes(SODIUM_CRYPTO_SECRETBOX_NONCEBYTES);
        return base64_encode($nonce . sodium_crypto_secretbox($plain, $nonce, $this->key));
    }

    public function decrypt(string $stored): string
    {
        $raw = base64_decode($stored, true);
        $nonce = substr($raw, 0, SODIUM_CRYPTO_SECRETBOX_NONCEBYTES);
        $plain = sodium_crypto_secretbox_open(substr($raw, SODIUM_CRYPTO_SECRETBOX_NONCEBYTES), $nonce, $this->key);
        if ($plain === false) throw new \RuntimeException('A stored credential could not be decrypted.');
        return $plain;
    }
}
