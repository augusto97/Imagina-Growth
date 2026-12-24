<?php

declare(strict_types=1);

namespace App\Domain\Privacy\Actions;

use App\Analytics\Ch;
use App\Domain\Intelligence\Ai\Agent\Sheets\ForgetSheetRows;
use App\Domain\Privacy\Models\DataRequest;
use App\Domain\Workspaces\Actions\RecordAuditLog;
use App\Domain\Workspaces\Models\Workspace;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Ramsey\Uuid\Uuid;
use RuntimeException;

/**
 * Lo que falta de un borrado que ya pasó por MariaDB (cumplimiento.md §9, 0.84.0): la actividad de la persona en ClickHouse,
 * los avisos salientes de sus eventos, las copias de sus datos en el disco y lo que el agente anotó en las hojas del negocio
 * (0.90.0). Se puede repetir las veces que haga falta; la solicitud queda atendida solo cuando todo salió bien.
 */
final class FinishErasure
{
    /** Donde ClickHouse guarda algo de una persona (por su contacto o por su navegador). */
    private const TABLES = ['events', 'identity_map', 'sessions'];

    private const WHOSE = '(has({ids:Array(String)}, contact_id) OR has({anon:Array(String)}, anonymous_id))';

    public function __construct(private readonly RecordAuditLog $audit, private readonly ForgetSheetRows $sheets) {}

    public function handle(Workspace $workspace, DataRequest $request): void
    {
        $pending = $request->erase_pending ?? [];
        $ids = $pending['contacts'] ?? [];
        $anonymous = $pending['anonymous'] ?? [];
        $counts = (array) ($request->evidence['deleted'] ?? []);
        foreach ($pending['files'] ?? [] as $file) {
            Storage::disk('local')->delete((string) $file);
        }
        // Lo que el agente anotó en las hojas del negocio (0.90.0). Si Google no contesta, lo demás sigue y eso se intenta otra vez.
        $left = [];
        if (($pending['sheets'] ?? []) !== []) {
            ['cleared' => $cleared, 'by_hand' => $byHand, 'left' => $left] = $this->sheets->clear($workspace, $pending['sheets'], $request->id);
            $counts['sheet_rows'] = (int) ($counts['sheet_rows'] ?? 0) + $cleared;
            $counts['sheet_rows_by_hand'] = (int) ($counts['sheet_rows_by_hand'] ?? 0) + $byHand;
            $request->forceFill(['erase_pending' => ['sheets' => $left] + $pending, 'evidence' => ['deleted' => $counts] + ($request->evidence ?? [])])->save();
        }

        if ($ids !== [] || $anonymous !== []) {
            $ch = Ch::forWorkspace($workspace);
            $params = ['ids' => ExportContactData::chArray($ids), 'anon' => ExportContactData::chArray($anonymous)];
            // Antes de borrar sus eventos: por ellos se encuentran los avisos salientes (M19) que se guardaron con su cuerpo.
            $counts['webhook_deliveries'] = (int) ($counts['webhook_deliveries'] ?? 0) + $this->forgetDeliveries($workspace, $ids, $params);
            // Si un intento anterior ya había borrado los eventos y falló después, el número bueno es el de la primera vez.
            $counts['events'] = max((int) ($counts['events'] ?? 0), (int) $ch->value('SELECT count() FROM events WHERE workspace_id = {workspace_id:UInt32} AND '.self::WHOSE, $params));
            $request->forceFill(['evidence' => ['deleted' => $counts] + ($request->evidence ?? [])])->save();
            foreach (self::TABLES as $table) {
                // Borrado liviano (modelo-de-datos.md §10): responde cuando las filas ya no se ven.
                $ch->execute("DELETE FROM {$table} WHERE workspace_id = {workspace_id:UInt32} AND ".self::WHOSE, $params, ['mutations_sync' => 1]);
            }
        }
        if ($left !== []) {
            throw new RuntimeException('Google no contestó: faltan filas por vaciar en '.count($left).' hojas.');
        }
        DB::transaction(function () use ($workspace, $request, $pending, $counts): void {
            $fresh = DataRequest::query()->whereKey($request->id)->lockForUpdate()->first();
            if ($fresh === null || $fresh->status !== DataRequest::ERASING) {
                return; // otra vuelta la terminó
            }
            $fresh->forceFill(['status' => DataRequest::COMPLETED, 'completed_at' => now(), 'erase_pending' => null, 'evidence' => ['deleted' => $counts] + ($fresh->evidence ?? [])])->save();
            // El registro queda al ejecutar el borrado, con quien lo hizo; los que se quedaron a medias antes no lo tienen.
            if (($pending['audit'] ?? false) === true) {
                $this->audit->handle('contact.deleted', null, ['contact' => 'ct_'.(string) ($pending['contacts'][0] ?? ''), 'counts' => $counts], $workspace->id);
            }
        });
    }

    /**
     * Los avisos salientes (webhooks) de sus eventos: el registro guarda 30 días el cuerpo enviado. Los de la 0.80.0 en
     * adelante se borran por la persona (`DeleteContactData`); aquí van los que solo se pueden encontrar por el evento.
     *
     * @param  list<string>  $ids
     * @param  array<string, string>  $params
     */
    private function forgetDeliveries(Workspace $workspace, array $ids, array $params): int
    {
        $deliveries = fn () => DB::table('webhook_deliveries')->where('workspace_id', $workspace->id);
        if (! $deliveries()->exists()) {
            return 0;
        }
        $events = array_map(fn (string $id) => Uuid::uuid5(Uuid::NAMESPACE_URL, 'igr:contact.created:'.$id)->toString(), $ids);
        $rows = Ch::forWorkspace($workspace)->select(
            'SELECT toString(event_id) AS id FROM events WHERE workspace_id = {workspace_id:UInt32} AND occurred_at >= now() - INTERVAL 35 DAY AND '.self::WHOSE.' LIMIT 200000', $params);
        foreach ($rows as $row) {
            $events[] = (string) $row['id'];
        }
        $deleted = 0;
        foreach (array_chunk(array_values(array_unique($events)), 500) as $chunk) {
            $deleted += $deliveries()->whereIn('event_id', $chunk)->delete();
        }

        return $deleted;
    }
}
