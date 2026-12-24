<?php

declare(strict_types=1);

namespace App\Domain\Sheets\Exports;

use App\Domain\Sheets\Models\SheetLink;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

/**
 * Lo que falta escribir en cada hoja (`sheet_rows`). Aquí solo se anota que algo cambió: qué dice hoy el registro lo lee `SheetWriter` al
 * escribir, así diez cambios en un minuto son una sola corrección.
 *
 * - Un registro entra si su fecha es de cuando se empezó a guardar en adelante; uno que ya está en la hoja se corrige siempre.
 * - Una fila que la persona borró (`gone`) no vuelve a la cola.
 * - Lo que ya existía (`fill`) entra marcado `old`: se escribe después de lo nuevo.
 */
final class ExportQueue
{
    /** Lo más que se trae de lo que ya existía, de lo más nuevo para atrás. */
    public const PAST_MAX = 40_000;

    private const CHUNK = 1000;

    /**
     * Un registro nació, cambió o se borró (sin fechas: solo se corrige o se vacía si ya está).
     *
     * @param  array<string, CarbonInterface|null>  $dates  tema => la fecha con la que entraría; null: hoy no entra, solo se corrige si ya está
     * @param  (callable(array<string, mixed>): bool)|null  $only  en los formularios, si esa hoja es de este
     */
    public static function touch(string $workspaceId, string $record, string $id, ?string $contactId, array $dates, ?callable $only = null): void
    {
        [$new, $known] = [[], []];
        foreach (ExportIndex::of($workspaceId, $record) as $link) {
            if ($only !== null && ! $only($link)) {
                continue;
            }
            $at = $dates[$link['subject']] ?? null;
            if ($at !== null && ! $link['closed'] && $at->greaterThanOrEqualTo(CarbonImmutable::parse($link['since'])) && ! self::inOlder($workspaceId, $link['after'], $id)) {
                $new[] = ['workspace_id' => $workspaceId, 'link_id' => $link['id'], 'record' => $record, 'record_id' => $id, 'contact_id' => $contactId, 'created_at' => now()];
            } else {
                $known[] = $link['id'];
            }
        }
        if ($new !== []) {
            DB::table('sheet_rows')->upsert($new, ['link_id', 'record_id'], ['pending' => DB::raw("IF(state = 'gone', 0, 1)"), 'old' => 0, 'rev' => DB::raw('rev + 1')] + ($contactId === null ? [] : ['contact_id' => $contactId]));
        }
        if ($known !== []) {
            self::again(DB::table('sheet_rows')->where('workspace_id', $workspaceId)->whereIn('link_id', $known)->where('record_id', $id), $contactId === null ? [] : ['contact_id' => $contactId]);
        }
    }

    /**
     * Cambiaron muchos a la vez, por fuera del modelo: se corrigen los que ya están en alguna hoja. Por aquí no entra nadie nuevo.
     *
     * @param  list<string>  $ids
     */
    public static function many(string $workspaceId, string $record, array $ids): void
    {
        $links = array_column(ExportIndex::of($workspaceId, $record), 'id');
        foreach ($links === [] ? [] : array_chunk($ids, self::CHUNK) as $some) {
            self::again(DB::table('sheet_rows')->where('workspace_id', $workspaceId)->whereIn('link_id', $links)->whereIn('record_id', $some));
        }
    }

    /**
     * Cambió el nombre, el teléfono o el correo de alguien: todas sus filas, en todas las hojas.
     *
     * @param  list<string>  $contactIds
     */
    public static function person(string $workspaceId, array $contactIds): void
    {
        if (ExportIndex::for($workspaceId) !== []) {
            self::again(self::theirs($workspaceId, $contactIds));
        }
    }

    /**
     * Alguien pidió que borraran sus datos (`DeleteContactData`, dentro de su transacción): lo suyo se vacía en la hoja, también en una en
     * pausa. Un pedido y un cobro se quedan, como en la app, con sus cifras y sin la persona.
     *
     * @param  list<string>  $contactIds
     * @return int filas que hay que vaciar
     */
    public static function forgetPerson(string $workspaceId, array $contactIds): int
    {
        $kept = "record IN ('order', 'charge')";
        self::theirs($workspaceId, $contactIds)->whereIn('state', ['new', 'gone'])->whereRaw('NOT ('.$kept.')')->delete();
        $count = self::theirs($workspaceId, $contactIds)->whereIn('state', ['sending', 'written'])->update(['erase' => DB::raw('IF('.$kept.", 'person', 'deleted')"), 'pending' => 1, 'old' => 0,
            'hash' => null, 'contact_id' => null, 'rev' => DB::raw('rev + 1')]);
        self::theirs($workspaceId, $contactIds)->update(['contact_id' => null, 'rev' => DB::raw('rev + 1')]);

        return $count;
    }

    /** Se unieron dos contactos: lo del que ya no está pasó al que queda (`ContactTables`), y su propia fila en «Clientes nuevos» se vacía. */
    public static function merged(string $workspaceId, string $winnerId, string $loserId): void
    {
        $theirs = fn (): Builder => DB::table('sheet_rows')->where('workspace_id', $workspaceId)->where('contact_id', $winnerId)->where('record', 'contact')->where('record_id', $loserId);
        $theirs()->where('state', 'new')->delete();
        $theirs()->whereIn('state', ['sending', 'written'])->update(['erase' => 'merged', 'pending' => 1, 'old' => 0, 'hash' => null, 'rev' => DB::raw('rev + 1')]);
        self::person($workspaceId, [$winnerId]);
    }

    /** Se deshizo esa unión: cada uno vuelve a su fila. */
    public static function split(string $workspaceId, string $winnerId, string $loserId): void
    {
        self::theirs($workspaceId, [$loserId])->where('erase', 'merged')->update(['erase' => null, 'hash' => null]);
        self::person($workspaceId, [$winnerId, $loserId]);
    }

    /**
     * Todo lo que ya está en la hoja se vuelve a comparar, detrás de lo nuevo: cambió el nombre de una etapa, o estuvo en pausa. Con
     * `$rewrite` se escribe aunque diga lo mismo: hubo que volver a poner una columna, o cambió la moneda del negocio.
     */
    public static function refresh(SheetLink $link, bool $rewrite = false): void
    {
        DB::table('sheet_rows')->where('workspace_id', $link->workspace_id)->where('link_id', $link->id)->where('state', '<>', 'gone')
            ->update(['old' => DB::raw('IF(pending = 1, old, 1)'), 'pending' => 1, 'rev' => DB::raw('rev + 1')] + ($rewrite ? ['hash' => null] : []));
    }

    /** La hoja es otra (se borró, o se eligió una nueva): todo entra de nuevo, menos lo que la persona había quitado. */
    public static function restart(SheetLink $link): void
    {
        $rows = fn (): Builder => DB::table('sheet_rows')->where('workspace_id', $link->workspace_id)->where('link_id', $link->id);
        $rows()->whereNotNull('erase')->delete();
        $rows()->where('state', '<>', 'gone')->update(['state' => 'new', 'pending' => 1, 'old' => 1, 'hash' => null, 'claim' => null, 'sent_at' => null, 'written_at' => null, 'rev' => DB::raw('rev + 1')]);
    }

    /** Se deja de escribir (se desconectó Google): lo pendiente se olvida, menos vaciar las filas de quien pidió que borraran sus datos. */
    public static function drop(SheetLink $link): void
    {
        $rows = fn (): Builder => DB::table('sheet_rows')->where('workspace_id', $link->workspace_id)->where('link_id', $link->id)->where('pending', 1)->whereNull('erase');
        $rows()->where('state', 'new')->delete();
        $rows()->update(['pending' => 0, 'hash' => null, 'rev' => DB::raw('rev + 1')]);
    }

    /**
     * Pone en la cola lo que existe desde esa fecha y todavía no está. Repetirlo no duplica nada: si el proceso se corta a la mitad, el
     * siguiente termina.
     */
    public static function fill(SheetLink $link, ExportScope $scope): int
    {
        if ($link->closed()) {
            return 0;
        }
        $found = ExportSubjects::source($scope->subject)->find($scope, self::PAST_MAX);
        $added = 0;
        foreach (array_chunk(array_reverse($found), self::CHUNK) as $some) {
            $added += DB::table('sheet_rows')->insertOrIgnore(array_map(fn (array $r): array => ['workspace_id' => $link->workspace_id, 'link_id' => $link->id, 'record' => $r['record'],
                'record_id' => $r['id'], 'contact_id' => $r['contact_id'], 'old' => 1, 'created_at' => now()], $some));
        }
        if (($after = array_values((array) ($link->options['after'] ?? []))) !== []) {
            $added -= DB::table('sheet_rows as r')->join('sheet_rows as older', 'older.record_id', '=', 'r.record_id')->where('r.workspace_id', $link->workspace_id)->where('r.link_id', $link->id)
                ->where('r.state', 'new')->whereIn('older.link_id', $after)->delete();
        }

        return $added;
    }

    /**
     * ¿Ya está en la hoja que se llenó antes de esta? Se sigue corrigiendo allá: una cita de la semana que viene no puede quedar en las dos.
     *
     * @param  list<string>  $links
     */
    private static function inOlder(string $workspaceId, array $links, string $id): bool
    {
        return $links !== [] && DB::table('sheet_rows')->where('workspace_id', $workspaceId)->whereIn('link_id', $links)->where('record_id', $id)->exists();
    }

    /** @param list<string> $contactIds */
    private static function theirs(string $workspaceId, array $contactIds): Builder
    {
        return DB::table('sheet_rows')->where('workspace_id', $workspaceId)->whereIn('contact_id', $contactIds);
    }

    /** @param array<string, string> $more */
    private static function again(Builder $rows, array $more = []): void
    {
        $rows->where('state', '<>', 'gone')->update(['pending' => 1, 'old' => 0, 'rev' => DB::raw('rev + 1')] + $more);
    }
}
