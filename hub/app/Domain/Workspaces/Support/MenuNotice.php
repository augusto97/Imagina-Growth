<?php

declare(strict_types=1);

namespace App\Domain\Workspaces\Support;

use App\Domain\Workspaces\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * El aviso de que el menú cambió (0.20.0, docs/diseno/enfoque-v3.md §3): sale una sola vez por persona, y solo a quien
 * usó la app con el menú de antes. Criterio: la cuenta de la persona existe desde antes de que se publicara la 0.15.0
 * (`SINCE`, el menú de seis entradas) y todavía no cerró el aviso (`users.menu_notice_seen_at`). Quien llega después
 * nunca conoció el menú viejo; además, terminar la bienvenida lo marca como visto, así una persona nueva no lo ve nunca.
 * Si el servidor se actualizó a la 0.15.0 días después de publicada, quien entró en esos días no lo ve: conoció los dos
 * menús por poco tiempo y el aviso no le hace falta.
 */
final class MenuNotice
{
    /** Publicación de la 0.15.0 (GitHub Releases, UTC): desde ahí el menú es el de seis entradas. */
    public const SINCE = '2026-12-06T09:54:00Z';

    /** ¿La persona tiene que ver el aviso? */
    public static function pending(User $user): bool
    {
        $created = $user->getAttribute('created_at');
        if ($user->getAttribute('menu_notice_seen_at') !== null || $created === null) {
            return false;
        }

        return CarbonImmutable::parse($created)->lessThan(CarbonImmutable::parse(self::SINCE));
    }

    /** Lo cerró («Entendido») o terminó la bienvenida: no vuelve a salir. Lo primero que pasó manda. */
    public static function markSeen(string $userId): void
    {
        DB::table('users')->where('id', $userId)->whereNull('menu_notice_seen_at')->update(['menu_notice_seen_at' => now()]);
    }
}
