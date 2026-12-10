<?php

declare(strict_types=1);

namespace App\Domain\Inbox\Support;

use App\Support\Ids\PrefixedId;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Throwable;

/**
 * **El** cursor de la bandeja (0.26.1, E1 y E2): la lista de chats y los mensajes de un chat se piden por páginas con
 * `{fecha ISO}|{id público}` (p. ej. `2026-12-10T09:00:00-05:00|cnv_01…`). Las fechas se guardan al segundo: con solo la
 * fecha, dos chats o dos mensajes del mismo segundo partidos entre dos páginas se perdían; con el id de desempate, nunca.
 * Un chat sin fecha va al final (`|cnv_…`). Una fecha sola (lo que mandaba la SPA hasta la 0.26.0) se sigue aceptando.
 */
final class InboxCursor
{
    public const MAX_LENGTH = 80;

    /** @param  CarbonInterface|null  $at  la fecha del último elemento de la página */
    public static function encode(?CarbonInterface $at, string $publicId): string
    {
        return ($at?->toIso8601String() ?? '').'|'.$publicId;
    }

    /**
     * @return array{at: CarbonImmutable|null, id: string|null}|null el cursor leído (id interno sin prefijo), o null si no se
     *                                                               entiende
     */
    public static function decode(?string $cursor, string $prefix): ?array
    {
        $cursor = trim((string) $cursor);
        if ($cursor === '' || strlen($cursor) > self::MAX_LENGTH) {
            return null;
        }
        [$at, $id] = str_contains($cursor, '|') ? explode('|', $cursor, 2) : [$cursor, null];
        $time = null;
        if ($at !== '') {
            try {
                // Las fechas se guardan en la zona de la app: el cursor se compara en esa zona.
                $time = CarbonImmutable::parse($at)->setTimezone((string) config('app.timezone'));
            } catch (Throwable) {
                return null;
            }
        }
        $internal = $id !== null ? PrefixedId::decode($prefix, $id) : null;
        if ($id !== null && $internal === null) {
            return null;
        }
        if ($time === null && $internal === null) {
            return null;
        }

        return ['at' => $time, 'id' => $internal];
    }

    /**
     * Lo que va después del cursor en un orden `fecha DESC, id DESC` (los null de la fecha al final, como en MariaDB).
     *
     * @template TModel of Model
     *
     * @param  Builder<TModel>  $query
     * @param  array{at: CarbonImmutable|null, id: string|null}  $cursor
     */
    public static function after(Builder $query, array $cursor, string $column): void
    {
        $at = $cursor['at'];
        $id = $cursor['id'];
        if ($id === null) {
            // Cursor de antes (solo la fecha).
            $query->where($column, '<', $at);

            return;
        }
        $key = $query->getModel()->getQualifiedKeyName();
        if ($at === null) {
            $query->whereNull($column)->where($key, '<', $id);

            return;
        }
        $query->where(fn (Builder $q) => $q->where($column, '<', $at)
            ->orWhere(fn (Builder $q) => $q->where($column, $at)->where($key, '<', $id))
            ->orWhereNull($column));
    }
}
