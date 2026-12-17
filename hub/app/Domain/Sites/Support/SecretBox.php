<?php

declare(strict_types=1);

namespace App\Domain\Sites\Support;

/**
 * El secreto nuevo de `secret.rotate`, cifrado con el secreto que firma el comando (0.67.0, auditoría de seguridad G3;
 * api-connector.md §6). Así no queda en claro en los registros de peticiones del WordPress del cliente.
 *
 * `secret_box` = base64url sin relleno de `nonce (24 bytes) || sodium_crypto_secretbox(secreto, nonce, clave)`, con
 * `clave = HKDF-SHA256(secreto que firma, 32 bytes, info "igr-secret-rotate-v1")`. Los mismos vectores que el plugin:
 * `tests/fixtures/signature/secret-box.json`.
 */
final class SecretBox
{
    public const INFO = 'igr-secret-rotate-v1';

    public static function seal(string $secret, string $signingSecret, ?string $nonce = null): string
    {
        $nonce ??= random_bytes(SODIUM_CRYPTO_SECRETBOX_NONCEBYTES);

        return rtrim(strtr(base64_encode($nonce.sodium_crypto_secretbox($secret, $nonce, self::key($signingSecret))), '+/', '-_'), '=');
    }

    public static function open(string $box, string $signingSecret): ?string
    {
        $raw = base64_decode(strtr($box, '-_', '+/'), true);
        if ($signingSecret === '' || $raw === false || strlen($raw) <= SODIUM_CRYPTO_SECRETBOX_NONCEBYTES + SODIUM_CRYPTO_SECRETBOX_MACBYTES) {
            return null;
        }
        $plain = sodium_crypto_secretbox_open(substr($raw, SODIUM_CRYPTO_SECRETBOX_NONCEBYTES), substr($raw, 0, SODIUM_CRYPTO_SECRETBOX_NONCEBYTES), self::key($signingSecret));

        return $plain === false ? null : $plain;
    }

    private static function key(string $signingSecret): string
    {
        return hash_hkdf('sha256', $signingSecret, SODIUM_CRYPTO_SECRETBOX_KEYBYTES, self::INFO);
    }
}
