<?php

declare(strict_types=1);

namespace App\Domain\Services\Leads\Actions;

use App\Domain\Services\Leads\Close\LeadFiles;
use App\Domain\Services\Leads\Models\Lead;
use App\Domain\Workspaces\Actions\RecordAuditLog;
use Illuminate\Support\Facades\DB;

/**
 * «No es un lead» (lote 0.4.2): saca el lead del embudo sin contarlo como perdido. No es un cierre (`lost_reason`
 * tendría que entrar en las tasas de cierre y en el embudo del lunes): el lead se borra con su historia, sus tareas, sus
 * archivos y sus avisos, y lo que lo nombraba (citas, cotizaciones, cobros, encuestas, envíos de páginas, leads de anuncios, escaneos de QR)
 * queda sin lead: lo que ya pagó sigue sumando por su cuenta (`MoneyGenerated::linkCharges`). Queda la auditoría `lead.dismissed` con el origen y el motivo, sin datos de la persona.
 */
final class DismissLead
{
    /** Tablas que guardan el lead como referencia opcional: quedan sin él. */
    public const REFERENCES = ['appointments', 'quotes', 'sales_quotes', 'landing_submissions', 'form_submissions', 'lead_ad_leads', 'whatsapp_link_hits', 'payment_links', 'booking_holds', 'survey_requests'];

    public function __construct(private readonly RecordAuditLog $audit) {}

    public function handle(Lead $lead, string $reason, ?string $userId = null): void
    {
        $workspaceId = $lead->workspace_id;
        DB::transaction(function () use ($lead, $workspaceId): void {
            foreach (['lead_activities', 'lead_assistant_marks', 'lead_tasks'] as $table) {
                DB::table($table)->where('workspace_id', $workspaceId)->where('lead_id', $lead->id)->delete();
            }
            foreach (['notices', 'notice_log'] as $table) {
                DB::table($table)->where('workspace_id', $workspaceId)->where('subject_id', $lead->id)->delete();
            }
            foreach (self::REFERENCES as $table) {
                DB::table($table)->where('workspace_id', $workspaceId)->where('lead_id', $lead->id)->update(['lead_id' => null]);
            }
            $lead->delete();
        });
        // Con él se van sus archivos (0.92.0). Después de la transacción: si algo falla, no queda un lead sin los suyos.
        LeadFiles::purge($workspaceId, 'lead_id', [$lead->id]);
        $this->audit->handle('lead.dismissed', $lead, ['reason' => $reason, 'origin' => $lead->origin, 'stage' => $lead->stage], $workspaceId, null, $userId);
    }
}
