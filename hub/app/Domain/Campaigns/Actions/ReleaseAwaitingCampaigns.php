<?php

declare(strict_types=1);

namespace App\Domain\Campaigns\Actions;

use App\Domain\Campaigns\Models\Campaign;
use App\Domain\Campaigns\WithoutCoupon\CouponNeed;
use App\Domain\Messaging\Models\ChannelAccount;
use App\Domain\Messaging\Support\WhatsAppSender;
use App\Domain\Notices\Data\TeamNotice;
use App\Domain\Notices\Jobs\DeliverTeamNotice;
use App\Domain\Templates\Support\WhatsAppApproval;
use App\Domain\Workspaces\Actions\RecordAuditLog;
use App\Domain\Workspaces\Models\Workspace;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Las campañas que esperan a Meta (`awaiting_meta`, 0.28.0, M5) cuando cambia el estado de una plantilla: si Meta
 * aprobó todas las de la campaña, se aprueba sola con `ApproveCampaign` (revisión recién hecha); si rechazó, pausó o
 * desactivó alguna (o ya no está enlazada), vuelve a borrador con el motivo en `meta_wait` y un aviso a quien la dejó
 * esperando y a quien la creó. Mientras Meta revisa, no cambia nada. La llaman `ReleaseAwaitingCampaignsJob` (cuando
 * cambia una `wa_templates`) y `igr:campaigns:tick` (cada minuto, por si el aviso de Meta no llegó).
 */
final class ReleaseAwaitingCampaigns
{
    public function __construct(private readonly ApproveCampaign $approve, private readonly RecordAuditLog $audit) {}

    /** @return int cuántas campañas salieron de la espera */
    public function handle(Workspace $workspace): int
    {
        $changed = 0;
        foreach (Campaign::query()->where('status', Campaign::AWAITING_META)->pluck('id') as $id) {
            $changed += (int) (Cache::lock('campaign-meta-wait:'.$id, 120)->get(fn (): bool => $this->release($workspace, (string) $id)) ?? false);
        }

        return $changed;
    }

    private function release(Workspace $workspace, string $id): bool
    {
        $campaign = Campaign::query()->find($id);
        if ($campaign === null || $campaign->status !== Campaign::AWAITING_META) {
            return false;
        }
        $issues = ReviewCampaign::templateIssues($campaign);
        $blocking = array_values(array_filter($issues, fn (array $i): bool => $i['code'] !== WhatsAppApproval::PENDING));
        if ($issues !== [] && $blocking === []) {
            return false; // Meta sigue revisando
        }
        $by = isset($campaign->meta_wait['by']) ? (string) $campaign->meta_wait['by'] : null;
        if ($blocking !== []) {
            $this->backToDraft($workspace, $campaign, $blocking[0], $by);

            return true;
        }
        try {
            $this->approve->handle($workspace, $campaign, $by, auto: true);
        } catch (ValidationException $e) {
            $this->backToDraft($workspace, $campaign->refresh(), ['code' => 'not_approved', 'message' => (string) collect($e->errors())->flatten()->first(), 'name' => null, 'variant' => ''], $by);

            return true;
        }
        $this->notify($workspace, $campaign, $by, 'campaign.meta_approved', __('Meta aprobó el mensaje: la campaña quedó programada'), $campaign->send_mode === 'now'
            ? __('«:name» ya empezó a enviarse.', ['name' => $campaign->name])
            : __('«:name» se enviará en la fecha que elegiste.', ['name' => $campaign->name]));

        return true;
    }

    /** @param array{variant: string, code: string, message: string, name: string|null} $issue */
    private function backToDraft(Workspace $workspace, Campaign $campaign, array $issue, ?string $by): void
    {
        $reason = $this->rejectedReason($campaign, $issue['variant']);
        $moved = $campaign->moveTo(Campaign::DRAFT, [Campaign::AWAITING_META], [
            'compliance_check' => null,
            'meta_wait' => [
                'rejected_at' => CarbonImmutable::now()->utc()->toIso8601String(),
                'template' => $issue['name'],
                'code' => $issue['code'],
                'reason' => $reason,
                'message' => $issue['message'],
                'advice' => $issue['code'] === WhatsAppApproval::REJECTED ? WhatsAppApproval::advice($reason) : null,
            ],
        ]);
        if (! $moved) {
            return; // alguien la editó o la dejó de esperar mientras tanto
        }
        $this->audit->handle('campaign.meta_rejected', $campaign, ['code' => $issue['code'], 'reason' => $reason], $workspace->id, userId: $by);
        $this->notify($workspace, $campaign, $by, 'campaign.meta_rejected', __('La campaña volvió a borrador'), $issue['message']);
    }

    /** El código de rechazo de Meta de la plantilla de esa variante (para el consejo), si lo hay. */
    private function rejectedReason(Campaign $campaign, string $variant): ?string
    {
        $templateId = $variant === CouponNeed::PLAIN ? CouponNeed::templateId($campaign) : $campaign->templateFor($variant !== '' ? $variant : null);
        if ($templateId === null) {
            return null;
        }
        if ($campaign->channel_account_id !== null) {
            // Con un número elegido, el rechazo que cuenta es el de su cuenta de Meta (0.77.0).
            $account = ChannelAccount::query()->find($campaign->channel_account_id);
            $reason = $account !== null ? (new WhatsAppSender((string) $campaign->workspace_id))->version($account, $templateId)?->rejected_reason : null;

            return $reason !== '' ? $reason : null;
        }
        $reason = DB::table('templates')->join('wa_templates', 'wa_templates.id', '=', 'templates.wa_template_id')
            ->where('templates.workspace_id', $campaign->workspace_id)->where('wa_templates.workspace_id', $campaign->workspace_id)
            ->where('templates.id', $templateId)->value('wa_templates.rejected_reason');

        return $reason !== null && $reason !== '' ? (string) $reason : null;
    }

    private function notify(Workspace $workspace, Campaign $campaign, ?string $by, string $kind, string $title, string $body): void
    {
        $users = array_values(array_unique(array_filter([$by, $campaign->created_by], fn ($u) => $u !== null && $u !== '')));
        DeliverTeamNotice::for($workspace, new TeamNotice(
            kind: $kind, group: 'connections', title: $title, body: $body,
            path: 'campanas/'.$campaign->publicId().($kind === 'campaign.meta_rejected' ? '/editar?paso=content' : ''),
            dedupe: $kind.':'.$campaign->id.':'.CarbonImmutable::now()->format('YmdHi'),
            subjectType: 'campaign', subjectId: $campaign->id, userIds: array_map('strval', $users),
        ));
    }
}
