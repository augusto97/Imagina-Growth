<?php

declare(strict_types=1);

namespace App\Domain\Sheets\Exports;

use App\Domain\Sheets\Models\SheetLink;
use App\Domain\Sheets\Models\SheetRow;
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
     * Un registro nació o cambió.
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
            if ($at !== null && $at->greaterThanOrEqualTo(CarbonImmutable::parse($link['since']))) {
                $new[] = ['workspace_id' => $workspaceId, 'link_id' => $link['id'], 'record' => $record, 'record_id' => $id, 'contact_id' => $contactId, 'created_at' => now()];
            } else {
                $known[] = $link['id'];
            }
        }
        if ($new !== []) {
            DB::table('sheet_rows')->upsert($new, ['link_id', 'record_id'], ['pending' => DB::raw("IF(state = 'gone', 0, 1)"), 'old' => 0, 'rev' => DB::raw('rev + 1')]);
        }
        if ($known !== []) {
            self::again(SheetRow::withoutWorkspaceScope()->toBase()->where('workspace_id', $workspaceId)->whereIn('link_id', $known)->where('record_id', $id));
        }
    }

    /** Cambió el nombre, el teléfono o el correo de alguien: todas sus filas, en todas las hojas. */
    public static function person(string $workspaceId, string $contactId): void
    {
        $links = array_column(ExportIndex::for($workspaceId), 'id');
        if ($links !== []) {
            self::again(SheetRow::withoutWorkspaceScope()->toBase()->where('workspace_id', $workspaceId)->where('contact_id', $contactId)->whereIn('link_id', $links));
        }
    }

    /**
     * Esos registros ya no existen: su fila se vacía y queda la marca (`deleted`, `merged`), también en una hoja en pausa. Lo que no había
     * salido sale de la cola.
     *
     * @param  list<string>  $ids
     */
    public static function erase(string $workspaceId, string $record, array $ids, string $why = 'deleted'): void
    {
        $links = $ids === [] ? [] : DB::table('sheet_links')->where('workspace_id', $workspaceId)->where('use', 'export')->pluck('id')->all();
        foreach ($links === [] ? [] : array_chunk($ids, self::CHUNK) as $some) {
            $rows = fn (): Builder => DB::table('sheet_rows')->where('workspace_id', $workspaceId)->whereIn('link_id', $links)->where('record', $record)->whereIn('record_id', $some);
            $rows()->whereIn('state', $why === 'deleted' ? ['new', 'gone'] : ['new'])->delete();
            $rows()->whereIn('state', ['written', 'sending'])->update(['erase' => $why, 'pending' => 1, 'old' => 0, 'hash' => null, 'rev' => DB::raw('rev + 1')] + ($why === 'deleted' ? ['contact_id' => null] : []));
        }
    }

    /** Todo lo que ya está en la hoja se vuelve a escribir: cambiaron las columnas, el nombre de una etapa o la moneda del negocio. */
    public static function refresh(SheetLink $link): void
    {
        DB::table('sheet_rows')->where('workspace_id', $link->workspace_id)->where('link_id', $link->id)->where('state', '<>', 'gone')
            ->update(['old' => DB::raw('IF(pending = 1, old, 1)'), 'pending' => 1, 'hash' => null, 'rev' => DB::raw('rev + 1')]);
    }

    /** La hoja es otra (se borró, o se eligió una nueva): todo entra de nuevo, menos lo que la persona había quitado. */
    public static function restart(SheetLink $link): void
    {
        $rows = fn (): Builder => DB::table('sheet_rows')->where('workspace_id', $link->workspace_id)->where('link_id', $link->id);
        $rows()->whereNotNull('erase')->delete();
        $rows()->where('state', '<>', 'gone')->update(['state' => 'new', 'pending' => 1, 'old' => 1, 'hash' => null, 'claim' => null, 'sent_at' => null, 'written_at' => null, 'rev' => DB::raw('rev + 1')]);
    }

    /**
     * Pone en la cola lo que existe desde esa fecha y todavía no está. Repetirlo no duplica nada: si el proceso se corta a la mitad, el
     * siguiente termina.
     */
    public static function fill(SheetLink $link, ExportScope $scope): int
    {
        $found = ExportSubjects::source($scope->subject)->find($scope, self::PAST_MAX);
        $added = 0;
        foreach (array_chunk(array_reverse($found), self::CHUNK) as $some) {
            $added += DB::table('sheet_rows')->insertOrIgnore(array_map(fn (array $r): array => ['workspace_id' => $link->workspace_id, 'link_id' => $link->id, 'record' => $r['record'],
                'record_id' => $r['id'], 'contact_id' => $r['contact_id'], 'old' => 1, 'created_at' => now()], $some));
        }

        return $added;
    }

    private static function again(Builder $rows): void
    {
        $rows->where('state', '<>', 'gone')->update(['pending' => 1, 'old' => 0, 'rev' => DB::raw('rev + 1')]);
    }
}
