<?php

declare(strict_types=1);

namespace App\Domain\Services\Leads\Import;

use App\Domain\Services\Leads\Import\Files\StoredRows;
use App\Domain\Services\Leads\Models\LeadImport;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

/**
 * Lo que una importación del embudo guarda de las personas (0.92.0, docs/cumplimiento.md §9 y §10), cuando una pide que borren sus datos y
 * cuando ya pasó su tiempo. La huella de cada venta (`ref`) se queda siempre: no dice de quién es, y sin ella el mismo archivo traería otra
 * vez a quien pidió salir.
 */
final class ImportPrivacy
{
    /** Lo que dice de la persona o de cómo quedó: solo sirve para deshacer. */
    private const DETAIL = ['filled' => null, 'lead_mark' => null, 'contact_mark' => null];

    private const BATCH = 5000;

    /**
     * Sin ella: ni de quién es cada fila, ni lo que se le llenó, ni su línea en el archivo para corregir.
     *
     * @param  list<string>  $contactIds
     */
    public static function forget(string $workspaceId, array $contactIds): int
    {
        $rows = fn (): Builder => DB::table('lead_import_rows')->where('workspace_id', $workspaceId)->whereIn('contact_id', $contactIds);
        $lines = [];
        foreach ($rows()->get(['lead_import_id', 'line']) as $row) {
            $lines[$row->lead_import_id][] = (int) $row->line;
        }
        foreach (LeadImport::query()->withoutGlobalScopes()->where('workspace_id', $workspaceId)->whereIn('id', array_keys($lines))->where('issue_parts', '>', 0)->get() as $import) {
            IssueFile::without($import, $lines[$import->id]);
        }

        return $rows()->update(self::DETAIL + ['contact_id' => null, 'lead_id' => null]);
    }

    /**
     * Las de hace más de `LeadImport::DAYS` días. Una que nunca trajo nada se borra entera; de las demás se van los archivos, lo que se leyó
     * y lo que se guardó para deshacerlas, y quedan las cuentas.
     */
    public static function expire(bool $dryRun = false): int
    {
        $before = now()->subDays(LeadImport::DAYS);
        $old = LeadImport::query()->withoutGlobalScopes()->whereRaw('COALESCE(undone_at, finished_at, updated_at) < ?', [$before])->where(fn ($q) => $q->whereNull('started_at')->orWhereNotNull('facts'));
        if ($dryRun) {
            return $old->count();
        }
        $count = 0;
        foreach ($old->lazyById(100) as $import) {
            $count++;
            StoredRows::forget($import, everything: true);
            if ($import->started_at === null) {
                $import->delete();

                continue;
            }
            do {
                $cleaned = DB::table('lead_import_rows')->where('workspace_id', $import->workspace_id)->where('lead_import_id', $import->id)
                    ->where(fn (Builder $q) => $q->whereNotNull('filled')->orWhereNotNull('lead_mark')->orWhereNotNull('contact_mark'))->limit(self::BATCH)->update(self::DETAIL);
            } while ($cleaned === self::BATCH);
            // Una que se quedó a medias hace días ya no va a seguir: sin esto no dejaría empezar otra.
            $stuck = in_array($import->status, LeadImport::BUSY, true) ? ['status' => 'failed', 'finished_at' => $import->finished_at ?? $import->updated_at] : [];
            $import->forceFill($stuck + ['settled_at' => $import->settled_at ?? now(), 'facts' => null, 'choices' => null, 'preview' => null, 'errors' => null, 'path' => null, 'issue_parts' => 0])->save();
        }

        return $count;
    }
}
