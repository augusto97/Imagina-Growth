<?php

declare(strict_types=1);

namespace App\Domain\Campaigns\Console;

use App\Domain\Campaigns\Actions\CampaignSender;
use App\Domain\Campaigns\Actions\HoldCampaign;
use App\Domain\Campaigns\Actions\ReleaseAwaitingCampaigns;
use App\Domain\Campaigns\Jobs\PrepareCampaignJob;
use App\Domain\Campaigns\Jobs\SendCampaignBatch;
use App\Domain\Campaigns\Models\Campaign;
use App\Domain\Campaigns\Support\SendSchedule;
use App\Domain\Campaigns\WithoutCoupon\PlainGroup;
use App\Domain\Workspaces\Models\Workspace;
use App\Support\Console\KeepGoing;
use App\Support\Tenancy\CurrentWorkspace;
use Carbon\CarbonImmutable;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * Cada minuto (hub/CLAUDE.md §15): empieza a preparar las campañas programadas que ya
 * empiezan, encola los lotes vencidos, elige el ganador del A/B y cierra las
 * terminadas. Con --sync prepara y despacha aquí mismo (pruebas y recorridos). Antes revisa las que esperan a Meta
 * (0.28.0), por si el aviso de la plantilla no llegó, y las que se detuvieron por el canal (0.77.0).
 *
 * Una campaña que falla no detiene a las demás (0.84.0, `KeepGoing`): se registra y se sigue con la siguiente; en el próximo
 * minuto se vuelve a intentar.
 */
final class CampaignsTickCommand extends Command
{
    /** Una lista que lleva estos minutos sin avanzar perdió su tarea (un reinicio, un corte): se pide otra vez. */
    private const STALE_MINUTES = 2;

    protected $signature = 'igr:campaigns:tick {--sync : Prepara y despacha los lotes aquí en lugar de encolarlos}';

    protected $description = 'Avanza las campañas programadas y en envío';

    /** @var array<string, Workspace|null> los negocios de esta vuelta */
    private array $workspaces = [];

    public function handle(CampaignSender $sender, CurrentWorkspace $current): int
    {
        $now = CarbonImmutable::now()->utc();
        $this->workspaces = [];
        foreach (DB::table('campaigns')->where('status', Campaign::AWAITING_META)->distinct()->pluck('workspace_id') as $workspaceId) {
            $this->each($current, (string) $workspaceId, null, fn (Workspace $workspace) => app(ReleaseAwaitingCampaigns::class)->handle($workspace));
        }
        // Las que se detuvieron por el canal, la plantilla o el plan siguen solas cuando se arregla (0.77.0, `HoldCampaign`).
        foreach (DB::table('campaigns')->where('status', Campaign::PAUSED)->whereNotNull('stats->hold')->get(['id', 'workspace_id']) as $row) {
            $this->each($current, (string) $row->workspace_id, (string) $row->id, fn (Workspace $workspace, ?Campaign $campaign) => $campaign === null ? null
                : app(HoldCampaign::class)->resumeIfReady($workspace, $campaign, $now));
        }
        foreach (DB::table('campaigns')->whereIn('status', [Campaign::SCHEDULED, Campaign::PREPARING, Campaign::SENDING])->orderBy('workspace_id')->get(['id', 'workspace_id']) as $row) {
            $this->each($current, (string) $row->workspace_id, (string) $row->id, fn (Workspace $workspace, ?Campaign $campaign) => $campaign === null ? null
                : $this->advance($workspace, $campaign, $sender, $now));
        }

        return self::SUCCESS;
    }

    /** Corre algo de una campaña en su negocio; si falla, lo registra (`KeepGoing`) y sigue. */
    private function each(CurrentWorkspace $current, string $workspaceId, ?string $campaignId, callable $do): void
    {
        KeepGoing::run('campaigns.tick', function () use ($current, $workspaceId, $campaignId, $do): void {
            $workspace = $this->workspaces[$workspaceId] ??= Workspace::query()->find($workspaceId);
            if ($workspace !== null) {
                $current->run($workspace, fn () => $do($workspace, $campaignId === null ? null : Campaign::query()->find($campaignId)));
            }
        }, ['workspace' => $workspaceId, 'campaign' => $campaignId]);
    }

    private function advance(Workspace $workspace, Campaign $campaign, CampaignSender $sender, CarbonImmutable $now): void
    {
        if ($campaign->status === Campaign::SCHEDULED && SendSchedule::materializeAt($campaign)->greaterThan($now)) {
            return;
        }
        if ($campaign->status !== Campaign::SENDING) {
            match (true) {
                (bool) $this->option('sync') => $sender->materialize($workspace, $campaign, $now),
                $campaign->status === Campaign::SCHEDULED => $sender->start($campaign, [Campaign::SCHEDULED]),
                $campaign->updated_at === null || $campaign->updated_at->lessThanOrEqualTo($now->subMinutes(self::STALE_MINUTES)) => PrepareCampaignJob::dispatch($workspace->id, $campaign->id),
                default => null,
            };
        }
        if ($campaign->refresh()->status !== Campaign::SENDING) {
            return; // sigue preparándose, o alguien la detuvo
        }
        $sender->closeLate($campaign, $now);
        app(PlainGroup::class)->sync($workspace, $campaign, $now); // ¿Meta ya aprobó el mensaje sin cupón? (0.94.0)
        $sender->pickWinner($workspace, $campaign, $now);
        $hasDue = DB::table('campaign_recipients')->where('campaign_id', $campaign->id)
            ->whereIn('status', ['pending', 'deferred'])->where('scheduled_for', '<=', $now)->exists();
        if ($hasDue) {
            $this->option('sync')
                ? (new SendCampaignBatch($workspace->id, $campaign->id))->handle($sender, app(CurrentWorkspace::class))
                : SendCampaignBatch::dispatch($workspace->id, $campaign->id);
        }
        $sender->finishIfDone($campaign->refresh(), $now);
    }
}
