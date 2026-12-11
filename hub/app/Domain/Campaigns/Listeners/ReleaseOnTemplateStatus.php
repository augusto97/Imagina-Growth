<?php

declare(strict_types=1);

namespace App\Domain\Campaigns\Listeners;

use App\Domain\Campaigns\Jobs\ReleaseAwaitingCampaignsJob;
use App\Domain\Campaigns\Models\Campaign;
use App\Domain\Messaging\Models\WaTemplate;
use Illuminate\Support\Facades\DB;

/**
 * Cuando Meta cambia el estado de una plantilla (webhook `message_template_status_update` en `WebhookProcessor` o la
 * sincronización de `MetaCloudDriver::syncTemplates`), las campañas que la esperan se revisan en la cola (0.28.0, M5).
 */
final class ReleaseOnTemplateStatus
{
    public function handle(WaTemplate $template): void
    {
        if (! $template->wasRecentlyCreated && ! $template->wasChanged('status')) {
            return;
        }
        $workspaceId = (string) $template->workspace_id;
        if (! DB::table('campaigns')->where('workspace_id', $workspaceId)->where('status', Campaign::AWAITING_META)->exists()) {
            return;
        }
        ReleaseAwaitingCampaignsJob::dispatch($workspaceId)->afterCommit();
    }
}
