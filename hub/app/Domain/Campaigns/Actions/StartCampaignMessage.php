<?php

declare(strict_types=1);

namespace App\Domain\Campaigns\Actions;

use App\Domain\Campaigns\Http\CampaignPresenter;
use App\Domain\Campaigns\Models\Campaign;
use App\Domain\Campaigns\Support\CampaignMessages;
use App\Domain\Campaigns\WithoutCoupon\CouponNeed;
use App\Domain\Templates\Library\TemplateLibrary;
use App\Domain\Templates\Models\Template;
use App\Domain\Workspaces\Actions\RecordAuditLog;
use App\Domain\Workspaces\Models\Workspace;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * «¿Con qué empiezas?» del asistente (0.62.0, modulos.md M10): crea el mensaje propio de una variante desde cero
 * (`blank`), como copia de una plantilla de Plantillas o de otra variante de la misma campaña (`template`) o de un
 * diseño de la galería (`design`), y lo pone en la campaña. El mensaje propio que reemplaza se borra y la revisión se
 * invalida (la regla de `PATCH campaigns/{id}`).
 */
final class StartCampaignMessage
{
    public const FROM = ['blank', 'template', 'design'];

    public function __construct(private readonly RecordAuditLog $audit) {}

    /** @return array{campaign: Campaign, message: Template} */
    public function handle(Workspace $workspace, Campaign $campaign, string $variant, string $from, ?string $templateId, ?string $key, ?string $userId): array
    {
        $result = DB::transaction(function () use ($workspace, $campaign, $variant, $from, $templateId, $key, $userId): array {
            $locked = Campaign::query()->lockForUpdate()->findOrFail($campaign->id);
            if (! $locked->isEditable()) {
                throw ValidationException::withMessages(['status' => __('La campaña ya empezó a enviarse: no se puede editar.')]);
            }
            $this->checkVariant($locked, $variant);
            $message = match ($from) {
                'blank' => CampaignMessages::blank($locked, $variant, $userId),
                'template' => CampaignMessages::copy($locked, $this->source($locked, $templateId), $variant, $userId),
                'design' => CampaignMessages::design($workspace, $locked, $this->designKey($locked, $key), $variant, $userId),
                default => throw ValidationException::withMessages(['from' => __('Elige cómo empezar el mensaje.')]),
            };
            CampaignMessages::attach($locked, $variant, $message);
            CampaignMessages::resetReview($locked);
            $locked->save();
            CampaignMessages::prune($locked);

            return ['campaign' => $locked, 'message' => $message];
        });
        $this->audit->handle('campaign.message_started', $result['campaign'], ['variant' => $variant, 'from' => $from, 'key' => $from === 'design' ? $key : null], $workspace->id);

        return $result;
    }

    /** Una letra que ya existe o la siguiente (B después de A con mensaje); nunca un hueco. */
    private function checkVariant(Campaign $campaign, string $variant): void
    {
        if ($variant === CouponNeed::PLAIN) {
            // El mensaje sin cupón (0.94.0): solo si la campaña da el cupón a quien lo necesita.
            if (! CouponNeed::enabled($campaign)) {
                throw ValidationException::withMessages(['variant' => __('Esa versión no existe en la campaña.')]);
            }

            return;
        }
        $list = $campaign->variantList();
        $keys = array_column($list, 'key');
        if (in_array($variant, $keys, true)) {
            return;
        }
        $next = CampaignMessages::VARIANTS[count($list)] ?? null;
        if ($variant !== $next) {
            throw ValidationException::withMessages(['variant' => __('Esa versión no existe en la campaña.')]);
        }
        if (in_array(null, array_column($list, 'template_id'), true)) {
            throw ValidationException::withMessages(['variant' => __('Primero escribe el mensaje de la versión A.')]);
        }
    }

    /** Una plantilla de Plantillas del canal de la campaña o el mensaje de otra variante de esta misma campaña. */
    private function source(Campaign $campaign, ?string $templateId): Template
    {
        $key = CampaignPresenter::templateKey($templateId);
        $template = $key !== null ? Template::query()->whereKey($key)->where('channel', $campaign->channel)->where('status', '!=', 'archived')
            ->where(fn ($q) => $q->whereNull('campaign_id')->orWhere('campaign_id', $campaign->id))->first() : null;

        return $template ?? throw ValidationException::withMessages(['template_id' => __('La plantilla no existe o no es del canal de la campaña.')]);
    }

    private function designKey(Campaign $campaign, ?string $key): string
    {
        $entry = $key !== null ? TemplateLibrary::entry($key) : null;
        if ($key === null || $entry === null || $entry['channel'] !== $campaign->channel) {
            throw ValidationException::withMessages(['key' => __('Ese diseño no existe o no es del canal de la campaña.')]);
        }

        return $key;
    }
}
