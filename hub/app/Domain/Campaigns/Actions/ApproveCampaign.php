<?php

declare(strict_types=1);

namespace App\Domain\Campaigns\Actions;

use App\Domain\Approvals\ApprovalGate;
use App\Domain\Campaigns\Audience\AudienceQuery;
use App\Domain\Campaigns\Jobs\PrepareCampaignJob;
use App\Domain\Campaigns\Models\Campaign;
use App\Domain\Campaigns\Pace\PaceForecast;
use App\Domain\Campaigns\WithoutCoupon\CouponNeed;
use App\Domain\Messaging\Enums\Channel;
use App\Domain\Messaging\Models\ChannelAccount;
use App\Domain\Templates\Support\WhatsAppApproval;
use App\Domain\Workspaces\Actions\RecordAuditLog;
use App\Domain\Workspaces\Models\Workspace;
use Carbon\CarbonImmutable;
use Illuminate\Validation\ValidationException;

/**
 * **La** aprobación de una campaña (`POST campaigns/{id}/schedule` y, desde la 0.28.0, la que esperaba a Meta cuando
 * Meta aprueba su plantilla): canal activo, plantillas que se pueden enviar, mensaje completo y cupón posible. Lanza
 * `ValidationException` con el motivo en palabras.
 *
 * Responde al instante (0.84.0): queda `scheduled` o, si es «ahora», `preparing`, y la lista y el primer lote van en segundo
 * plano (`PrepareCampaignJob`). Las cifras de la revisión son las que la persona acaba de ver; si son de hace rato, se rehacen
 * también en segundo plano.
 *
 * Si necesita que alguien la apruebe (0.94.0, `ApprovalGate`), sin eso no pasa de aquí: vale para todos los que llaman.
 */
final class ApproveCampaign
{
    public function __construct(
        private readonly CampaignSender $sender,
        private readonly RecordAuditLog $audit,
        private readonly ApprovalGate $approval,
    ) {}

    /**
     * @param  bool  $auto  la aprueba el hub porque Meta aprobó la plantilla: una fecha que ya pasó se envía ya
     * @param  bool  $plainLater  «Enviar ya a los del cupón» (0.94.0): los del mensaje sin cupón esperan a que Meta lo apruebe
     */
    public function handle(Workspace $workspace, Campaign $model, ?string $userId = null, bool $auto = false, bool $plainLater = false): Campaign
    {
        if (! in_array($model->status, [Campaign::DRAFT, Campaign::AWAITING_META], true)) {
            throw ValidationException::withMessages(['status' => __('Solo se aprueba una campaña en borrador.')]);
        }
        self::assertReady($model);
        $signs = $this->approval->check($workspace, $model, $userId, $auto); // la aprobación del cliente (0.94.0)
        if ($plainLater) {
            self::sendCouponFirst($model);
        }
        if ($model->send_mode === 'scheduled' && $model->send_at !== null && $model->send_at->isPast() && $auto) {
            // Meta tardó más que la fecha elegida: sale apenas se pueda (la ventana legal sigue mandando).
            $model->forceFill(['send_mode' => 'now', 'send_at' => null])->save();
        }
        if ($model->send_mode !== 'now' && ($model->send_at === null || ($model->send_mode === 'scheduled' && $model->send_at->isPast()))) {
            throw ValidationException::withMessages(['send_at' => __('Elige una fecha de envío en el futuro.')]);
        }
        self::assertDeadline($model);
        self::assertPace($workspace, $model);
        // Lo que frenaría el envío se mira siempre en este momento; las cifras son de la revisión que la persona acaba de ver.
        self::assertChannel($model);
        $issues = ReviewCampaign::templateIssues($model);
        if ($issues !== []) {
            throw ValidationException::withMessages(['template_id' => array_values(array_unique(array_column($issues, 'message')))]);
        }
        self::assertMessage($workspace, $model);
        self::assertCoupon($model);
        if ($signs) {
            $this->approval->sign($workspace, $model, (string) $userId); // quien la programa es quien aprueba (0.94.0)
        }
        $from = [Campaign::DRAFT, Campaign::AWAITING_META];
        $review = ! ReviewCampaign::isRecent($model);
        $approved = ['send_mode' => $model->send_mode, 'send_at' => $model->send_at?->toIso8601String()]
            + ($model->compliance_check !== null ? ['will_send' => $model->compliance_check['will_receive'] ?? $model->compliance_check['will_send'] ?? 0, 'cost_usd' => $model->cost_estimate['total_usd'] ?? 0] : [])
            + ($auto ? ['after_meta_approval' => true] : [])
            + (CouponNeed::later($model) ? ['plain_later' => true] : []);
        $now = $model->send_mode === 'now';
        if (! ($now ? $this->sender->start($model, $from, ['meta_wait' => null], $review) : $model->moveTo(Campaign::SCHEDULED, $from, ['meta_wait' => null]))) {
            throw ValidationException::withMessages(['status' => self::changedMessage()]);
        }
        if ($review && ! $now) {
            PrepareCampaignJob::dispatch($workspace->id, $model->id, true);
        }
        $this->audit->handle('campaign.approved', $model, $approved, $workspace->id, userId: $userId);

        return $model->refresh();
    }

    /** Solo si lo único que falta es que Meta termine de revisar el mensaje sin cupón: uno sin enviar o rechazado hay que arreglarlo antes. */
    private static function sendCouponFirst(Campaign $campaign): void
    {
        $id = CouponNeed::templateId($campaign);
        $issue = $id !== null && $campaign->channel === Channel::WhatsApp->value ? WhatsAppApproval::issue((string) $campaign->workspace_id, $id, $campaign->channel_account_id) : null;
        if ($issue === null) {
            return; // ya no hay nada que esperar: salen todos
        }
        if ($issue['code'] !== WhatsAppApproval::PENDING) {
            throw ValidationException::withMessages(['template_id' => $issue['message']]);
        }
        $campaign->forceFill(['coupon_need' => ['later' => true] + ($campaign->coupon_need ?? [])])->save();
    }

    public static function changedMessage(): string
    {
        return __('Alguien cambió esta campaña mientras la aprobabas. Ábrela otra vez y revísala.');
    }

    public static function assertChannel(Campaign $campaign): void
    {
        if (ChannelAccount::defaultFor(Channel::from($campaign->channel)) === null) {
            throw ValidationException::withMessages(['channel' => match ($campaign->channel) {
                'whatsapp' => __('Conecta WhatsApp en Configuración → Conexiones antes de enviarla.'),
                'email' => __('Conecta tu correo en Configuración → Conexiones antes de enviarla.'),
                default => __('Conecta el canal en Configuración → Conexiones antes de enviarla.'),
            }]);
        }
    }

    /** El cupón único por persona necesita una tienda que lo cree y un mensaje que lo muestre (0.34.0). */
    public static function assertCoupon(Campaign $campaign): void
    {
        $issues = ReviewCampaign::couponIssues($campaign);
        if ($issues !== []) {
            throw ValidationException::withMessages(['coupon' => array_values(array_column($issues, 'message'))]);
        }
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

    /** Un ritmo con el que no termina nunca no sirve (0.93.0): se dice antes de aprobar, con qué se arregla. */
    public static function assertPace(Workspace $workspace, Campaign $campaign): void
    {
        if ($campaign->pace !== null && (app(PaceForecast::class)->handle($workspace, $campaign)['too_long'] ?? false)) {
            throw ValidationException::withMessages(['pace' => __('Con este ritmo la campaña tarda más de cuatro meses. Haz las tandas más grandes o más seguidas en el paso «Cuándo».')]);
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
        if ($errors === [] && CouponNeed::enabled($campaign) && CouponNeed::templateId($campaign) === null) {
            $errors['template_id'] = __('Falta el mensaje sin cupón: escríbelo en el paso «Tu mensaje».');
        }
        if ($campaign->send_mode !== 'now' && $campaign->send_at === null) {
            $errors['send_at'] = __('Elige cuándo enviar.');
        }
        if ($errors !== []) {
            throw ValidationException::withMessages($errors);
        }
    }
}
