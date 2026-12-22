<?php

declare(strict_types=1);

namespace App\Domain\Campaigns\Actions;

use App\Domain\Campaigns\Audience\AudienceQuery;
use App\Domain\Campaigns\Jobs\SendCampaignBatch;
use App\Domain\Campaigns\Models\Campaign;
use App\Domain\Workspaces\Actions\RecordAuditLog;
use App\Domain\Workspaces\Models\Workspace;
use Carbon\CarbonImmutable;
use Illuminate\Validation\ValidationException;

/**
 * **La** aprobación de una campaña (`POST campaigns/{id}/schedule` y, desde la 0.28.0, la que esperaba a Meta cuando
 * Meta aprueba su plantilla): revisión recién hecha, canal activo, plantillas que se pueden enviar, `scheduled` y, si
 * es «ahora», los destinatarios y el primer lote. Lanza `ValidationException` con el motivo en palabras.
 */
final class ApproveCampaign
{
    public function __construct(
        private readonly ReviewCampaign $review,
        private readonly CampaignSender $sender,
        private readonly RecordAuditLog $audit,
    ) {}

    /**
     * @param  bool  $auto  la aprueba el hub porque Meta aprobó la plantilla: una fecha que ya pasó se envía ya
     */
    public function handle(Workspace $workspace, Campaign $model, ?string $userId = null, bool $auto = false): Campaign
    {
        if (! in_array($model->status, [Campaign::DRAFT, Campaign::AWAITING_META], true)) {
            throw ValidationException::withMessages(['status' => __('Solo se aprueba una campaña en borrador.')]);
        }
        self::assertReady($model);
        if ($model->send_mode === 'scheduled' && $model->send_at !== null && $model->send_at->isPast() && $auto) {
            // Meta tardó más que la fecha elegida: sale apenas se pueda (la ventana legal sigue mandando).
            $model->forceFill(['send_mode' => 'now', 'send_at' => null])->save();
        }
        if ($model->send_mode !== 'now' && ($model->send_at === null || ($model->send_mode === 'scheduled' && $model->send_at->isPast()))) {
            throw ValidationException::withMessages(['send_at' => __('Elige una fecha de envío en el futuro.')]);
        }
        self::assertDeadline($model);
        // La aprobación siempre usa una revisión recién hecha.
        $result = $this->review->handle($workspace, $model);
        if (! ($result['compliance']['channel_available'] ?? false)) {
            throw ValidationException::withMessages(['channel' => __('No hay una cuenta activa del canal: conéctala en Canales antes de enviar.')]);
        }
        $issues = (array) ($result['compliance']['template_issues'] ?? []);
        if ($issues !== []) {
            throw ValidationException::withMessages(['template_id' => array_values(array_unique(array_map(fn (array $i): string => (string) $i['message'], $issues)))]);
        }
        self::assertMessage($workspace, $model);
        $couponIssues = (array) ($result['compliance']['coupon_issues'] ?? []);
        if ($couponIssues !== []) {
            throw ValidationException::withMessages(['coupon' => array_values(array_map(fn (array $i): string => (string) $i['message'], $couponIssues))]);
        }
        $model->refresh()->forceFill(['status' => Campaign::SCHEDULED, 'meta_wait' => null])->save();
        $this->audit->handle('campaign.approved', $model, [
            'send_mode' => $model->send_mode, 'send_at' => $model->send_at?->toIso8601String(),
            'will_send' => $result['compliance']['will_send'] ?? 0, 'cost_usd' => $result['cost']['total_usd'] ?? 0,
        ] + ($auto ? ['after_meta_approval' => true] : []), $workspace->id, userId: $userId);
        if ($model->send_mode === 'now') {
            $this->sender->materialize($workspace, $model);
            SendCampaignBatch::dispatch($workspace->id, $model->id);
        }

        return $model->refresh();
    }

    /** «No enviar después de…» tiene que quedar en el futuro y después del envío (0.78.0). */
    public static function assertDeadline(Campaign $campaign): void
    {
        if ($campaign->send_until === null) {
            return;
        }
        $from = $campaign->send_mode !== 'now' && $campaign->send_at !== null ? CarbonImmutable::instance($campaign->send_at)->max(CarbonImmutable::now()) : CarbonImmutable::now();
        if (! $campaign->send_until->greaterThan($from)) {
            throw ValidationException::withMessages(['send_until' => __('La hora límite ya pasó o es antes del envío: cámbiala o quítala en el paso «Cuándo».')]);
        }
    }

    /** Ningún mensaje sale sin asunto, vacío o sin cómo darse de baja (0.78.0). */
    public static function assertMessage(Workspace $workspace, Campaign $campaign): void
    {
        $issues = ReviewCampaign::messageIssues($workspace, $campaign);
        if ($issues !== []) {
            throw ValidationException::withMessages(['template_id' => array_values(array_unique(array_column($issues, 'message')))]);
        }
    }

    /** Lo mínimo para revisar o aprobar: a quién, el contenido de cada variante y cuándo. */
    public static function assertReady(Campaign $campaign): void
    {
        $errors = [];
        if (! AudienceQuery::isDefined($campaign->audience ?? [])) {
            $errors['audience'] = __('Elige al menos un grupo de clientes o «todos los contactos».');
        } elseif (($missing = AudienceQuery::missing($campaign->audience ?? [])) !== null) {
            $errors['audience'] = $missing;
        }
        foreach ($campaign->variantList() as $v) {
            if ($v['template_id'] === null) {
                $errors['template_id'] = __('Elige el contenido de la campaña.');
            }
        }
        if ($campaign->send_mode !== 'now' && $campaign->send_at === null) {
            $errors['send_at'] = __('Elige cuándo enviar.');
        }
        if ($errors !== []) {
            throw ValidationException::withMessages($errors);
        }
    }
}
