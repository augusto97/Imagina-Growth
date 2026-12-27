<?php

declare(strict_types=1);

namespace App\Domain\Messaging\Email\Mailbox;

use Illuminate\Support\Facades\Storage;
use RuntimeException;

/**
 * El correo entero, como llegó, mientras se necesita (0.96.0): hasta leerlo y, si no fue un chat, hasta 30 días, para poder abrirlo o decir
 * «este sí es un chat». Va cifrado en el disco privado, por partes: uno puede pesar 40 MB y cifrarlo de una sola vez gastaría cinco veces eso.
 */
final class MailVault
{
    private const DISK = 'local';

    private const CHUNK = 256 * 1024;

    public static function path(string $workspaceId, string $emailId): string
    {
        return 'mail/'.$workspaceId.'/'.$emailId;
    }

    public static function put(string $workspaceId, string $emailId, string $raw): void
    {
        $file = tmpfile() ?: throw new RuntimeException('No se pudo abrir un archivo temporal.');
        try {
            [$state, $header] = sodium_crypto_secretstream_xchacha20poly1305_init_push(self::keys()[0]);
            fwrite($file, $header);
            $length = strlen($raw);
            for ($at = 0; $at === 0 || $at < $length; $at += self::CHUNK) {
                $last = $at + self::CHUNK >= $length;
                fwrite($file, sodium_crypto_secretstream_xchacha20poly1305_push($state, substr($raw, $at, self::CHUNK), '',
                    $last ? SODIUM_CRYPTO_SECRETSTREAM_XCHACHA20POLY1305_TAG_FINAL : SODIUM_CRYPTO_SECRETSTREAM_XCHACHA20POLY1305_TAG_MESSAGE));
            }
            rewind($file);
            if (! Storage::disk(self::DISK)->writeStream(self::path($workspaceId, $emailId), $file)) {
                throw new RuntimeException('No se pudo guardar el correo.');
            }
        } finally {
            if (is_resource($file)) {
                fclose($file);
            }
        }
    }

    /** null si ya no está o si no se puede descifrar. */
    public static function read(string $workspaceId, string $emailId): ?string
    {
        foreach (self::keys() as $key) {
            $file = Storage::disk(self::DISK)->exists(self::path($workspaceId, $emailId)) ? Storage::disk(self::DISK)->readStream(self::path($workspaceId, $emailId)) : null;
            if (! is_resource($file)) {
                return null;
            }
            try {
                $raw = self::open($file, $key);
            } finally {
                fclose($file);
            }
            if ($raw !== null) {
                return $raw;
            }
        }

        return null;
    }

    public static function forget(string $workspaceId, string $emailId): void
    {
        Storage::disk(self::DISK)->delete(self::path($workspaceId, $emailId));
    }

    /** @param resource $file */
    private static function open($file, string $key): ?string
    {
        $header = (string) stream_get_contents($file, SODIUM_CRYPTO_SECRETSTREAM_XCHACHA20POLY1305_HEADERBYTES);
        if (strlen($header) !== SODIUM_CRYPTO_SECRETSTREAM_XCHACHA20POLY1305_HEADERBYTES) {
            return null;
        }
        $state = sodium_crypto_secretstream_xchacha20poly1305_init_pull($header, $key);
        $raw = '';
        do {
            $piece = (string) stream_get_contents($file, self::CHUNK + SODIUM_CRYPTO_SECRETSTREAM_XCHACHA20POLY1305_ABYTES);
            $plain = $piece !== '' ? sodium_crypto_secretstream_xchacha20poly1305_pull($state, $piece) : false;
            if ($plain === false) {
                return null; // otra clave, o quedó cortado
            }
            $raw .= $plain[0];
        } while ($plain[1] !== SODIUM_CRYPTO_SECRETSTREAM_XCHACHA20POLY1305_TAG_FINAL);

        return $raw;
    }

    /** @return non-empty-list<string> la de ahora y las anteriores, por si se cambió `APP_KEY` */
    private static function keys(): array
    {
        $previous = array_values(array_filter((array) config('app.previous_keys', []), fn ($k) => is_string($k) && $k !== ''));

        return array_map(fn (string $k): string => hash_hkdf('sha256', $k, SODIUM_CRYPTO_SECRETSTREAM_XCHACHA20POLY1305_KEYBYTES, 'igr:mail-vault'), [(string) config('app.key'), ...$previous]);
    }
}
