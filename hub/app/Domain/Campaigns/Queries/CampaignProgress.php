<?php

declare(strict_types=1);

namespace App\Domain\Campaigns\Queries;

use App\Domain\Campaigns\Models\Campaign;
use App\Domain\Campaigns\Models\CampaignRecipient;
use App\Domain\Workspaces\Models\Workspace;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * «Van 200 de 5.000» (0.75.0): cuánto lleva una campaña que se está enviando o está en pausa. Lo que salió de verdad, no lo
 * que se preparó: con un dominio de correo nuevo o un tope del número, el resto espera días en la fila. El total es lo que
 * ya salió más lo que falta, así que llega al 100 % aunque a algunos no se les pueda escribir.
 *
 * Lo que falta no cuenta a quienes la revisión ya sabe que no la pueden recibir (0.84.0): una campaña aprobada de noche decía
 * «Van 0 de 146» y la revisión, 33. Si nada sale todavía, `next_at` dice cuándo empieza y `reason`, por qué (`scheduled`: su hora).
 */
final class CampaignProgress
{
    /** Todavía no es su hora: la apropiada de cada persona según la ley de su país o la que eligió el negocio. */
    public const SCHEDULED = 'scheduled';

    /**
     * @param  iterable<Campaign>  $campaigns
     * @return array<string, array{sent: int, total: int, waiting: int, reason: string|null, next_at: string|null}>
     */
    public function handle(Workspace $workspace, iterable $campaigns): array
    {
        $receives = [];
        foreach ($campaigns as $campaign) {
            if (in_array($campaign->status, [Campaign::SENDING, Campaign::PAUSED], true)) {
                $receives[(string) $campaign->id] = $campaign->compliance_check['will_receive'] ?? null;
            }
        }
        if ($receives === []) {
            return [];
        }
        $ids = array_keys($receives);
        $now = CarbonImmutable::now()->utc();
        $pending = DB::table('campaign_recipients')->whereIn('campaign_id', $ids)->where('is_holdout', false)
            ->whereIn('status', [CampaignRecipient::PENDING, CampaignRecipient::DEFERRED, CampaignRecipient::HELD])
            ->groupBy('campaign_id')
            ->selectRaw("campaign_id, COUNT(*) AS n,
                SUM(CASE WHEN status <> 'held' AND scheduled_for <= ? THEN 1 ELSE 0 END) AS moving,
                MIN(CASE WHEN status <> 'held' AND scheduled_for > ? THEN CONCAT(scheduled_for, '|', COALESCE(reason, ?)) END) AS next", [$now, $now, self::SCHEDULED])
            ->get()->keyBy('campaign_id');
        $messages = DB::table('messages')->where('workspace_id', $workspace->id)->whereIn('campaign_id', $ids)->groupBy('campaign_id')
            ->selectRaw("campaign_id,
                SUM(CASE WHEN sent_at IS NOT NULL OR status IN ('sent','delivered','read') THEN 1 ELSE 0 END) AS sent,
                SUM(CASE WHEN status IN ('queued','deferred','sending') THEN 1 ELSE 0 END) AS waiting,
                SUM(CASE WHEN status IN ('queued','sending') THEN 1 ELSE 0 END) AS moving,
                MIN(CASE WHEN status = 'deferred' AND deferred_until IS NOT NULL THEN CONCAT(deferred_until, '|', COALESCE(policy_reason, '')) END) AS next")
            ->get()->keyBy('campaign_id');

        $out = [];
        foreach ($receives as $id => $will) {
            $row = $messages[$id] ?? null;
            $rest = $pending[$id] ?? null;
            $sent = (int) ($row->sent ?? 0);
            $waiting = (int) ($row->waiting ?? 0);
            $left = $waiting + (int) ($rest->n ?? 0);
            if ($will !== null) {
                $left = max($waiting, min($left, (int) $will - $sent));
            }
            // Todo lo que falta espera otra hora: se dice por qué y desde cuándo sigue.
            // El motivo es el de los que siguen primero: unos pueden esperar por el tope de la cuenta y otros por el de la persona.
            $next = array_filter([$row->next ?? null, $rest->next ?? null]);
            $stopped = $next !== [] && (int) ($row->moving ?? 0) === 0 && (int) ($rest->moving ?? 0) === 0;
            [$at, $reason] = $stopped ? explode('|', (string) min($next), 2) : [null, null];
            $out[$id] = [
                'sent' => $sent,
                'total' => $sent + $left,
                'waiting' => $waiting,
                'reason' => $reason,
                'next_at' => $at !== null ? CarbonImmutable::parse($at, 'UTC')->toIso8601String() : null,
            ];
        }

        return $out;
    }
}
