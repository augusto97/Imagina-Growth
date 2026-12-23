<?php

declare(strict_types=1);

namespace App\Domain\Campaigns\Jobs;

use App\Domain\Campaigns\Actions\CampaignSender;
use App\Domain\Campaigns\Actions\ReviewCampaign;
use App\Domain\Campaigns\Models\Campaign;
use App\Support\Tenancy\CurrentWorkspace;
use App\Support\Tenancy\SetWorkspaceContext;
use App\Support\Tenancy\WorkspaceAware;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldBeUniqueUntilProcessing;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;

/**
 * «Preparando…» (0.84.0): lo que tarda de una campaña aprobada, fuera de la pantalla. Rehace la revisión si la que vio la
 * persona ya es vieja, arma la lista y manda el primer lote. Con una programada o que espera a Meta solo rehace la revisión: su
 * lista se arma a su hora. Si se corta, `igr:campaigns:tick` la retoma.
 */
final class PrepareCampaignJob implements ShouldBeUniqueUntilProcessing, ShouldQueue, WorkspaceAware
{
    use Dispatchable, InteractsWithQueue, Queueable;

    public int $timeout = 300;

    public int $tries = 3;

    public int $uniqueFor = 600;

    /** @var list<int> */
    public array $backoff = [10, 30];

    public function __construct(public string $workspaceIdValue, public string $campaignId, public bool $review = false) {}

    public function uniqueId(): string
    {
        return $this->campaignId;
    }

    public function workspaceId(): string
    {
        return $this->workspaceIdValue;
    }

    /** @return list<object> */
    public function middleware(): array
    {
        return [new SetWorkspaceContext];
    }

    public function handle(CampaignSender $sender, ReviewCampaign $review, CurrentWorkspace $current): void
    {
        $campaign = Campaign::query()->find($this->campaignId);
        if ($campaign === null || ! in_array($campaign->status, [Campaign::AWAITING_META, Campaign::SCHEDULED, Campaign::PREPARING], true)) {
            return;
        }
        if ($this->review && ! ReviewCampaign::isRecent($campaign)) {
            $review->handle($current->get(), $campaign);
        }
        if ($campaign->status !== Campaign::PREPARING) {
            return;
        }
        $sender->materialize($current->get(), $campaign);
        if ($campaign->refresh()->status === Campaign::SENDING) {
            SendCampaignBatch::dispatch($this->workspaceIdValue, $this->campaignId);
        }
    }
}
