<?php

declare(strict_types=1);

namespace App\Domain\Campaigns\Actions;

use App\Domain\Approvals\ApprovalGate;
use App\Domain\Campaigns\Jobs\PrepareCampaignJob;
use App\Domain\Campaigns\Models\Campaign;
use App\Domain\Templates\Support\WhatsAppApproval;
use App\Domain\Workspaces\Actions\RecordAuditLog;
use App\Domain\Workspaces\Models\Workspace;
use Carbon\CarbonImmutable;
use Illuminate\Validation\ValidationException;

/**
 * «Programar cuando Meta la apruebe» (0.28.0, revisión de módulos M5): una campaña de WhatsApp en borrador cuya
 * plantilla ya se envió a Meta queda `awaiting_meta` y `ReleaseAwaitingCampaigns` la programa sola al aprobarse (o la
 * devuelve a borrador con el motivo si Meta la rechaza). Si ya no hay nada que esperar, la aprueba de una vez.
 * Nunca se envía nada con una plantilla que Meta no aprobó: la aprobación pasa por `ApproveCampaign`.
 */
final class WaitForMetaApproval
{
    public function __construct(
        private readonly ApproveCampaign $approve,
        private readonly RecordAuditLog $audit,
        private readonly ApprovalGate $approval,
    ) {}

    public function handle(Workspace $workspace, Campaign $model, ?string $userId = null): Campaign
    {
        if ($model->status !== Campaign::DRAFT) {
            throw ValidationException::withMessages(['status' => __('Solo una campaña en borrador puede esperar a que Meta apruebe su plantilla.')]);
        }
        if ($model->channel !== 'whatsapp') {
            throw ValidationException::withMessages(['channel' => __('Solo las campañas de WhatsApp esperan la aprobación de Meta.')]);
        }
        ApproveCampaign::assertReady($model);
        if ($model->send_mode === 'scheduled' && $model->send_at !== null && $model->send_at->isPast()) {
            throw ValidationException::withMessages(['send_at' => __('Elige una fecha de envío en el futuro.')]);
        }
        ApproveCampaign::assertDeadline($model);
        ApproveCampaign::assertMessage($workspace, $model);
        $issues = ReviewCampaign::templateIssues($model);
        if ($issues === []) {
            return $this->approve->handle($workspace, $model, $userId);
        }
        $blocking = array_values(array_filter($issues, fn (array $i): bool => $i['code'] !== WhatsAppApproval::PENDING));
        if ($blocking !== []) {
            throw ValidationException::withMessages(['template_id' => array_values(array_unique(array_map(
                fn (array $i): string => $i['code'] === WhatsAppApproval::NOT_LINKED
                    ? __('Primero envía a Meta la plantilla «:name»; después la campaña puede esperar su aprobación.', ['name' => (string) $i['name']])
                    : $i['message'],
                $blocking,
            )))]);
        }
        // Primero la aprobación del cliente (0.94.0): cuando Meta responda se programa sola, sin nadie delante.
        $signs = $this->approval->check($workspace, $model, $userId);
        ApproveCampaign::assertChannel($model);
        ApproveCampaign::assertCoupon($model); // el cupón por persona tampoco puede quedar a medias cuando Meta apruebe (0.34.0)
        if ($signs) {
            $this->approval->sign($workspace, $model, (string) $userId);
        }
        $review = ! ReviewCampaign::isRecent($model);
        if (! $model->moveTo(Campaign::AWAITING_META, [Campaign::DRAFT], ['meta_wait' => ['since' => CarbonImmutable::now()->utc()->toIso8601String(), 'by' => $userId]])) {
            throw ValidationException::withMessages(['status' => ApproveCampaign::changedMessage()]);
        }
        if ($review) {
            PrepareCampaignJob::dispatch($workspace->id, $model->id, true); // las cifras, al día y sin hacer esperar a la persona
        }
        $this->audit->handle('campaign.awaiting_meta', $model, ['templates' => count($issues)], $workspace->id, userId: $userId);

        return $model->refresh();
    }
}
