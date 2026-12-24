<?php

declare(strict_types=1);

namespace App\Domain\Campaigns\Actions;

use App\Domain\Approvals\Support\ApprovalBook;
use App\Domain\Campaigns\Models\Campaign;
use App\Domain\Templates\Models\Template;
use App\Domain\Workspaces\Actions\RecordAuditLog;
use Illuminate\Support\Facades\DB;

/** Borra una campaña que no envió nada, con su lista y sus mensajes (`DELETE campaigns/{id}` y «Deshacer» en «Para hoy», 0.89.0). Quien llama revisa `isDeletable`. */
final class DeleteCampaign
{
    public function __construct(private readonly RecordAuditLog $audit) {}

    public function handle(Campaign $campaign, ?string $userId = null): void
    {
        $workspaceId = (string) $campaign->workspace_id;
        $this->audit->handle('campaign.deleted', $campaign, ['name' => $campaign->name], $workspaceId, null, $userId);
        DB::transaction(function () use ($campaign, $workspaceId): void {
            DB::table('campaign_recipients')->where('workspace_id', $workspaceId)->where('campaign_id', $campaign->id)->delete();
            ApprovalBook::forget([(string) $campaign->id]); // a quién se le pidió aprobarla y qué respondió (0.94.0)
            $campaign->delete();
            Template::query()->where('campaign_id', $campaign->id)->delete(); // sus mensajes se van con ella
        });
    }
}
