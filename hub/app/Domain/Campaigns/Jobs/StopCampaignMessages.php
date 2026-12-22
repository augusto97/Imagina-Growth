<?php

declare(strict_types=1);

namespace App\Domain\Campaigns\Jobs;

use App\Domain\Campaigns\Actions\CampaignSender;
use App\Domain\Campaigns\Models\Campaign;
use App\Support\Tenancy\CurrentWorkspace;
use App\Support\Tenancy\SetWorkspaceContext;
use App\Support\Tenancy\WorkspaceAware;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;

/**
 * Cierra los mensajes que esperaban de una campaña cancelada (0.75.0), por lotes. Aunque tarde, no sale ninguno: el job de
 * envío ya ve la campaña cancelada.
 */
final class StopCampaignMessages implements ShouldQueue, WorkspaceAware
{
    use Dispatchable, InteractsWithQueue, Queueable;

    public const BATCH = 500;

    public int $timeout = 55;

    public int $tries = 3;

    public function __construct(public string $workspaceIdValue, public string $campaignId) {}

    public function workspaceId(): string
    {
        return $this->workspaceIdValue;
    }

    /** @return list<object> */
    public function middleware(): array
    {
        return [new SetWorkspaceContext];
    }

    public function handle(CampaignSender $sender, CurrentWorkspace $current): void
    {
        $campaign = Campaign::query()->find($this->campaignId);
        if ($campaign === null || $campaign->status !== Campaign::CANCELLED) {
            return;
        }
        if ($sender->stopMessages($current->get(), $campaign, self::BATCH) > 0) {
            self::dispatch($this->workspaceIdValue, $this->campaignId);
        }
    }
}
