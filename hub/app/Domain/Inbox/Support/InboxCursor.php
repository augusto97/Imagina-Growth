<?php

declare(strict_types=1);

namespace App\Domain\Inbox\Support;

use App\Support\Ids\PrefixedId;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Contracts\Database\Query\Expression;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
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

    /** Desde cuándo espera cada uno (0.88.0, `WaitingChats::sinceSql`), para ordenar por él como si fuera una columna. */
    public const WAITING_SINCE = 'waiting_since';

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
     * Lo que va después del cursor en un orden `fecha DESC, id DESC` (el de siempre) o, con `$ascending`, `fecha ASC, id
     * ASC` (C8, 0.27.0: «Quién lleva más esperando» por `awaiting_since`); en los dos, los null de la fecha al final.
     *
     * @template TModel of Model
     *
     * @param  Builder<TModel>  $query
     * @param  array{at: CarbonImmutable|null, id: string|null}  $cursor
     */
    public static function after(Builder $query, array $cursor, string $column, bool $ascending = false): void
    {
        $at = $cursor['at'];
        $id = $cursor['id'];
        $op = $ascending ? '>' : '<';
        $column = self::column($column);
        if ($id === null) {
            // Cursor de antes (solo la fecha).
            $query->where($column, $op, $at);

            return;
        }
        $key = $query->getModel()->getQualifiedKeyName();
        if ($at === null) {
            $query->whereNull($column)->where($key, $op, $id);

            return;
        }
        $query->where(fn (Builder $q) => $q->where($column, $op, $at)
            ->orWhere(fn (Builder $q) => $q->where($column, $at)->where($key, $op, $id))
            ->orWhereNull($column));
    }

    /**
     * El orden que sigue `after`: `fecha DESC, id DESC` o `fecha ASC, id ASC`, con los null de la fecha al final.
     *
     * @template TModel of Model
     *
     * @param  Builder<TModel>  $query
     * @return Builder<TModel>
     */
    public static function order(Builder $query, string $column, bool $ascending = false): Builder
    {
        $key = $query->getModel()->getQualifiedKeyName();
        if ($ascending) {
            // En MariaDB los null van primero en un orden ascendente: se mandan al final.
            $nullsLast = match ($column) {
                'awaiting_since' => 'awaiting_since IS NULL',
                self::WAITING_SINCE => WaitingChats::sinceSql().' IS NULL',
                default => throw new InvalidArgumentException("Sin orden ascendente para {$column}"),
            };

            return $query->orderByRaw($nullsLast)->orderBy(self::column($column))->orderBy($key);
        }

        return $query->orderByDesc($column)->orderByDesc($key);
    }

    private static function column(string $column): string|Expression
    {
        return $column === self::WAITING_SINCE ? DB::raw(WaitingChats::sinceSql()) : $column;
    }
}
