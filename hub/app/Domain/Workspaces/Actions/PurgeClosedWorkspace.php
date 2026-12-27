<?php

declare(strict_types=1);

namespace App\Domain\Workspaces\Actions;

use App\Analytics\Ch;
use App\Domain\Api\Models\ApiClient;
use App\Domain\Billing\Plans\PlanResolver;
use App\Domain\Workspaces\Models\Workspace;
use App\Domain\Workspaces\Support\BrandKit;
use App\Domain\Workspaces\Support\BrandLogo;
use App\Domain\Workspaces\Support\WorkspaceClosure;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;

/**
 * El borrado completo de un negocio cerrado a los 60 días (0.34.0, revisión de módulos A14; cumplimiento.md §10). Lo
 * corre `igr:workspaces:purge-closed` cada noche y solo con `status = closed` y `purge_at` vencido.
 *
 * - ClickHouse: las filas del negocio en `CLICKHOUSE_TABLES` (borrado liviano, como `DeleteContactData`).
 * - Archivos: las carpetas del negocio de `DIRECTORIES` y el logo del kit de marca.
 * - MariaDB: toda tabla con `workspace_id` (de `information_schema`, así una tabla nueva no se queda atrás), por lotes
 *   de `CHUNK`, más lo que cuelga del negocio sin esa columna (los tokens de la API y los miembros de las audiencias) y
 *   lo que Pennant guardó; al final, la fila del negocio. Si algo falla a mitad de camino, la corrida siguiente sigue
 *   donde quedó (la fila del negocio es lo último que se borra).
 *
 * Queda en el registro de la cuenta (`workspace.purged`, sin espacio de trabajo) con cuántas filas borró.
 */
final class PurgeClosedWorkspace
{
    public const CHUNK = 5000;

    public const CLICKHOUSE_TABLES = ['events', 'identity_map', 'sessions', 'kpi_daily', 'conversion_deliveries'];

    /**
     * Carpetas del negocio (`{id}` = el ID del espacio de trabajo) por disco; una llave con punto es la configuración que dice en
     * cuál disco están. `PurgeClosedWorkspaceFilesTest` falla si aparece en el código una carpeta por negocio que no esté aquí.
     */
    public const DIRECTORIES = [
        'local' => ['inbox/{id}', 'mail/{id}', 'cases/{id}', 'leads/{id}', 'knowledge/{id}', 'exports/{id}', 'imports/{id}', 'agency/reports/{id}', 'feeds/{id}'],
        'igr-reviews.disk' => ['reviews/{id}'],
        'igr-capture.disk' => ['capture/{id}', 'onsite/{id}', 'bookings/{id}'],
    ];

    public function __construct(private readonly RecordAuditLog $audit, private readonly PlanResolver $plans) {}

    /** @return array{rows: int, tables: int}|null null si todavía no le toca */
    public function handle(Workspace $workspace): ?array
    {
        if (! WorkspaceClosure::isClosed($workspace) || $workspace->purge_at === null || $workspace->purge_at->isFuture()) {
            return null;
        }
        $id = $workspace->id;

        $ch = Ch::forWorkspace($workspace);
        foreach (self::CLICKHOUSE_TABLES as $table) {
            $ch->execute('DELETE FROM '.$table.' WHERE workspace_id = {workspace_id:UInt32}', [], ['mutations_sync' => 1]);
        }

        foreach (self::DIRECTORIES as $disk => $dirs) {
            $name = str_contains($disk, '.') ? (string) config($disk, 'local') : $disk;
            foreach ($dirs as $dir) {
                Storage::disk($name)->deleteDirectory(str_replace('{id}', $id, $dir));
            }
        }
        $logo = BrandKit::raw($workspace)['logo'] ?? null;
        BrandLogo::delete(is_string($logo) ? $logo : null);

        // Lo que no lleva `workspace_id`, antes de borrar a sus dueños.
        $rows = DB::table('personal_access_tokens')->where('tokenable_type', ApiClient::class)
            ->whereIn('tokenable_id', DB::table('api_clients')->where('workspace_id', $id)->select('id'))->delete();
        $rows += $this->chunked(DB::table('audience_members')->whereIn('audience_sync_id', DB::table('audience_syncs')->where('workspace_id', $id)->select('id')));
        $rows += DB::table('agency_client_prices')->where('client_id', $id)->delete(); // lo que le cobraba su agencia (0.94.0)
        $this->plans->refresh($workspace);

        $tables = self::workspaceTables();
        foreach ($tables as $table) {
            $rows += $this->chunked(DB::table($table)->where('workspace_id', $id));
        }

        $name = $workspace->name;
        $account = $workspace->account_id;
        DB::table('workspaces')->where('id', $id)->delete();
        $this->audit->handle('workspace.purged', null, ['business_name' => $name, 'rows' => $rows, 'tables' => count($tables)], null, $account);
        Log::info('igr.workspaces.purged', ['workspace' => $id, 'rows' => $rows]);

        return ['rows' => $rows, 'tables' => count($tables)];
    }

    /**
     * Las tablas de MariaDB con la columna `workspace_id`, sin `workspaces`.
     *
     * @return list<string>
     */
    public static function workspaceTables(): array
    {
        $names = DB::table('information_schema.COLUMNS')
            ->where('TABLE_SCHEMA', DB::getDatabaseName())
            ->where('COLUMN_NAME', 'workspace_id')
            ->where('TABLE_NAME', '!=', 'workspaces')
            ->orderBy('TABLE_NAME')
            ->pluck('TABLE_NAME');

        $tables = [];
        foreach ($names as $name) {
            if (is_string($name) && $name !== '') {
                $tables[] = $name;
            }
        }

        return $tables;
    }

    private function chunked(Builder $query): int
    {
        $total = 0;
        do {
            $deleted = (clone $query)->limit(self::CHUNK)->delete();
            $total += $deleted;
        } while ($deleted >= self::CHUNK);

        return $total;
    }
}
