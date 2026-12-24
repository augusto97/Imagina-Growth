<?php

declare(strict_types=1);

namespace App\Domain\Approvals\Listeners;

use App\Domain\Approvals\ApprovalGate;
use App\Domain\Approvals\Models\ApprovalItem;
use App\Domain\Campaigns\Models\Campaign;
use App\Domain\Segments\Models\Segment;
use App\Domain\Templates\Models\Template;
use App\Domain\Workspaces\Models\Workspace;
use App\Support\Tenancy\CurrentWorkspace;
use Closure;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;

/**
 * Cambió una campaña, su mensaje o un grupo (0.94.0): si alguien ya vio o aprobó eso, se compara otra vez (`ApprovalGate::recheck`). Se mira al
 * terminar de guardar y solo hay trabajo si hay una aprobación viva. Si por aquí se escapa algo, la puerta lo ve antes de que salga.
 */
final class WatchCampaign
{
    private const CAMPAIGN = ['channel', 'channel_account_id', 'audience', 'template_id', 'variants', 'ab_config', 'holdout_pct', 'coupon', 'coupon_need', 'send_at', 'send_mode', 'send_until', 'daily_cap', 'pace'];

    private const MESSAGE = ['subject', 'preheader', 'body_html', 'body_text', 'variables', 'wa_template_id', 'wa_compose'];

    public static function campaign(Campaign $campaign): void
    {
        if ($campaign->wasChanged(self::CAMPAIGN)) {
            self::after((string) $campaign->workspace_id, fn (Builder $q) => $q->where('campaign_id', $campaign->id));
        }
    }

    public static function message(Template $template): void
    {
        if ($template->campaign_id !== null && $template->wasChanged(self::MESSAGE)) {
            self::after((string) $template->workspace_id, fn (Builder $q) => $q->where('campaign_id', $template->campaign_id));
        }
    }

    /** Un grupo puede estar dentro de otro: se miran todas las que esperan salir. */
    public static function segment(Segment $segment): void
    {
        if (! $segment->exists || $segment->trashed() || $segment->wasChanged(['definition', 'kind'])) {
            self::after((string) $segment->workspace_id, fn (Builder $q) => $q);
        }
    }

    /** @param Closure(Builder<ApprovalItem>): mixed $which */
    private static function after(string $workspaceId, Closure $which): void
    {
        $by = Auth::id();
        DB::afterCommit(function () use ($workspaceId, $which, $by): void {
            $items = ApprovalItem::withoutWorkspaceScope()->where('workspace_id', $workspaceId)->where('live', true)->whereIn('status', [ApprovalItem::WAITING, ApprovalItem::APPROVED]);
            $which($items);
            $ids = $items->pluck('campaign_id')->all();
            $workspace = $ids === [] ? null : Workspace::query()->find($workspaceId);
            if ($workspace === null) {
                return;
            }
            app(CurrentWorkspace::class)->run($workspace, function () use ($workspace, $ids, $by): void {
                foreach (Campaign::query()->whereIn('id', $ids)->whereNull('started_at')->get() as $campaign) {
                    app(ApprovalGate::class)->recheck($workspace, $campaign, $by === null ? null : (string) $by);
                }
            });
        });
    }
}
