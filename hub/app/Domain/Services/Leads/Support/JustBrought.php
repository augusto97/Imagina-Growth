<?php

declare(strict_types=1);

namespace App\Domain\Services\Leads\Support;

use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

/**
 * Quién acaba de llegar en el archivo de otro programa (0.92.0, «Traer mi embudo») y todavía no ha quedado en sus grupos. Entrar a un grupo
 * o salir de él dispara automatizaciones, y mil personas de hace un año no pueden recibir de golpe una bienvenida. Mientras se trae (o se
 * deshace), lo que les pase con sus grupos se guarda sin avisar; al terminar se calculan todos (`ComputeSegmentsQuietly`), la importación
 * queda asentada (`settled_at`) y desde ahí cuentan como cualquiera.
 */
final class JustBrought
{
    public static function includes(string $workspaceId, string $contactId): bool
    {
        $imports = self::unsettled($workspaceId);

        return $imports !== [] && self::rows($workspaceId, $imports)->where('brought.contact_id', $contactId)->exists();
    }

    /** Los saca de una tabla temporal de personas (`contact_id`), la de quienes entraron o salieron de un grupo. */
    public static function leaveOut(string $workspaceId, string ...$tables): void
    {
        $imports = self::unsettled($workspaceId);
        if ($imports === []) {
            return;
        }
        foreach ($tables as $table) {
            DB::table($table)->whereExists(self::rows($workspaceId, $imports)->selectRaw('1')->whereColumn('brought.contact_id', $table.'.contact_id'))->delete();
        }
    }

    /** @return list<string> */
    private static function unsettled(string $workspaceId): array
    {
        return array_values(DB::table('lead_imports')->where('workspace_id', $workspaceId)->whereNotNull('started_at')->whereNull('settled_at')->pluck('id')->map(fn (mixed $id) => (string) $id)->all());
    }

    /** @param  non-empty-list<string>  $imports */
    private static function rows(string $workspaceId, array $imports): Builder
    {
        return DB::table('lead_import_rows as brought')->where('brought.workspace_id', $workspaceId)->whereIn('brought.lead_import_id', $imports);
    }
}
