<?php

declare(strict_types=1);

namespace App\Domain\Bookings\Support;

use App\Domain\Bookings\Models\Appointment;
use App\Domain\Bookings\Models\BookingHold;
use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * El token del enlace para reprogramar o cancelar una cita sin iniciar sesión (M18). En la base nunca queda en
 * claro (CLAUDE.md §3.9): `manage_token` va cifrado con la clave de la app —los avisos y el agente vuelven a armar
 * el enlace— y `manage_token_hash` (sha256) es lo único por lo que se busca. Una cita de antes que aún tenga el
 * token en claro y sin huella sigue funcionando (`find`, `reveal`). Una hora apartada (0.79.0) usa el mismo token que
 * tendrá su cita: primero se busca la cita y, si todavía no existe, el apartado (`findHold`).
 */
final class ManageToken
{
    public const LENGTH = 40;

    /** Lo que trae la URL: letras y números, nada más. */
    public const PATTERN = '/^[A-Za-z0-9]{40}$/';

    public static function generate(): string
    {
        return Str::random(self::LENGTH);
    }

    public static function hash(string $token): string
    {
        return hash('sha256', $token);
    }

    public static function seal(string $token): string
    {
        return Crypt::encryptString($token);
    }

    /** El token guardado: cifrado (lo de ahora) o en claro (una cita de antes). Null si no se puede leer. */
    public static function reveal(?string $stored): ?string
    {
        if ($stored === null || $stored === '') {
            return null;
        }
        // Un token en claro es corto y solo letras y números; uno cifrado tiene cientos de caracteres.
        if (preg_match('/^[A-Za-z0-9]{1,64}$/', $stored) === 1) {
            return $stored;
        }
        try {
            return Crypt::decryptString($stored);
        } catch (DecryptException) {
            return null;
        }
    }

    /** La cita de ese espacio de trabajo con ese token, por su huella (o, si es de antes, por el token en claro). */
    public static function find(string $workspaceId, string $token): ?Appointment
    {
        if (preg_match(self::PATTERN, $token) !== 1) {
            return null;
        }
        $query = fn () => Appointment::withoutWorkspaceScope()->where('workspace_id', $workspaceId);

        return $query()->where('manage_token_hash', self::hash($token))->first()
            ?? $query()->whereNull('manage_token_hash')->where('manage_token', $token)->first();
    }

    /** La hora apartada de ese espacio de trabajo con ese token (0.79.0). Solo si `find` no encontró la cita. */
    public static function findHold(string $workspaceId, string $token): ?BookingHold
    {
        return preg_match(self::PATTERN, $token) !== 1 ? null
            : BookingHold::withoutWorkspaceScope()->where('workspace_id', $workspaceId)->where('manage_token_hash', self::hash($token))->first();
    }

    /**
     * Cifra los tokens que siguen en claro y les pone su huella (la migración de la 0.42.0). Idempotente: solo toma
     * las citas sin huella. Devuelve cuántas cambió.
     */
    public static function sealPlain(): int
    {
        $changed = 0;
        DB::table('appointments')->whereNotNull('manage_token')->whereNull('manage_token_hash')->orderBy('id')
            ->select(['id', 'manage_token'])->chunkById(500, function ($rows) use (&$changed): void {
                foreach ($rows as $row) {
                    $token = self::reveal((string) $row->manage_token);
                    DB::table('appointments')->where('id', $row->id)->update($token === null
                        ? ['manage_token' => null]
                        : ['manage_token' => self::seal($token), 'manage_token_hash' => self::hash($token)]);
                    $changed++;
                }
            });

        return $changed;
    }
}
