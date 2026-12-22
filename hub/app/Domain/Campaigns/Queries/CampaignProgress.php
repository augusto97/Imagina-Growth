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
 */
final class CampaignProgress
{
    /**
     * @param  iterable<Campaign>  $campaigns
     * @return array<string, array{sent: int, total: int, waiting: int, reason: string|null, next_at: string|null}>
     */
    public function handle(Workspace $workspace, iterable $campaigns): array
    {
        $ids = [];
        foreach ($campaigns as $campaign) {
            if (in_array($campaign->status, [Campaign::SENDING, Campaign::PAUSED], true)) {
                $ids[] = (string) $campaign->id;
            }
        }
        if ($ids === []) {
            return [];
        }
        $pending = DB::table('campaign_recipients')->whereIn('campaign_id', $ids)->where('is_holdout', false)
            ->whereIn('status', [CampaignRecipient::PENDING, CampaignRecipient::DEFERRED, CampaignRecipient::HELD])
            ->groupBy('campaign_id')->selectRaw('campaign_id, COUNT(*) AS n')->pluck('n', 'campaign_id');
        $messages = DB::table('messages')->where('workspace_id', $workspace->id)->whereIn('campaign_id', $ids)->groupBy('campaign_id')
            ->selectRaw("campaign_id,
                SUM(CASE WHEN sent_at IS NOT NULL OR status IN ('sent','delivered','read') THEN 1 ELSE 0 END) AS sent,
                SUM(CASE WHEN status IN ('queued','deferred','sending') THEN 1 ELSE 0 END) AS waiting,
                SUM(CASE WHEN status IN ('queued','sending') THEN 1 ELSE 0 END) AS moving,
                MIN(CASE WHEN status = 'deferred' THEN deferred_until END) AS next_at,
                MAX(CASE WHEN status = 'deferred' AND deferred_until IS NOT NULL THEN policy_reason END) AS reason")
            ->get()->keyBy('campaign_id');

        $out = [];
        foreach ($ids as $id) {
            $row = $messages[$id] ?? null;
            $sent = (int) ($row->sent ?? 0);
            $waiting = (int) ($row->waiting ?? 0);
            // Todo lo que falta está aplazado: se dice por qué y desde cuándo sigue.
            $stopped = $row !== null && $waiting > 0 && (int) $row->moving === 0 && $row->next_at !== null;
            $out[$id] = [
                'sent' => $sent,
                'total' => $sent + $waiting + (int) ($pending[$id] ?? 0),
                'waiting' => $waiting,
                'reason' => $stopped ? (string) $row->reason : null,
                'next_at' => $stopped ? CarbonImmutable::parse((string) $row->next_at, 'UTC')->toIso8601String() : null,
            ];
        }

        return $out;
    }
}
