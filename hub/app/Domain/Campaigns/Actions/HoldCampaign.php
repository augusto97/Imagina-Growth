<?php

declare(strict_types=1);

namespace App\Domain\Campaigns\Actions;

use App\Domain\Billing\Contracts\Entitlements;
use App\Domain\Billing\Support\PlatformSending;
use App\Domain\Campaigns\Models\Campaign;
use App\Domain\Campaigns\WithoutCoupon\CouponNeed;
use App\Domain\Campaigns\WithoutCoupon\PlainGroup;
use App\Domain\Consent\Policy\PolicyDecision;
use App\Domain\Consent\Policy\SendPolicy;
use App\Domain\Messaging\Enums\Channel;
use App\Domain\Messaging\Models\ChannelAccount;
use App\Domain\Messaging\Models\Message;
use App\Domain\Messaging\Support\ChannelFault;
use App\Domain\Messaging\Support\WhatsAppRestriction;
use App\Domain\Messaging\Support\WhatsAppSender;
use App\Domain\Notices\Data\TeamNotice;
use App\Domain\Notices\Jobs\DeliverTeamNotice;
use App\Domain\Workspaces\Actions\RecordAuditLog;
use App\Domain\Workspaces\Models\Workspace;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Cache;

/**
 * Una campaña que no puede salir por culpa del canal, la plantilla o el plan, y no de las personas (0.77.0, modulos.md M10):
 * queda en pausa con el motivo en `stats.hold`, los que faltan siguen pendientes y nadie la recibe dos veces. Antes cada
 * destinatario quedaba «no permitido» y la campaña, «Enviada».
 *
 * - `blocker`: por qué no puede salir ahora, o null. Lo pregunta `CampaignSender` antes de cada lote.
 * - `resumeIfReady` (cada minuto): sigue sola si la causa se arregló antes de `RESUME_HOURS`. Más tarde no: una promoción
 *   de hace dos días puede estar vencida, así que avisa que ya se puede reanudar.
 * - Con la cuenta con problemas sale cada hora un mensaje de los que esperan, para saber si ya funciona.
 *
 * `stats.hold`: {reason, account_id, message, at, manual?, ready_at?}.
 */
final class HoldCampaign
{
    /** Horas en que sigue sola cuando se arregla la causa. */
    public const RESUME_HOURS = 24;

    /** La plantilla no está aprobada, o Meta la pausó o la desactivó. */
    public const TEMPLATE = 'template';

    public const SUSPENDED = 'billing_suspended';

    /** Lo que niega el despachador por el canal, la plantilla o el plan: es igual para todas las personas. */
    public const DENIALS = [PolicyDecision::CHANNEL_UNAVAILABLE, PolicyDecision::QUALITY_LOW, PolicyDecision::UNOFFICIAL_MARKETING,
        PolicyDecision::TEMPLATE_OTHER_NUMBER, self::SUSPENDED, PlatformSending::DENIED];

    /**
     * Errores de Meta que son de la plantilla: no existe o no está aprobada, no cumple sus políticas, está en pausa o
     * desactivada, o su formulario está bloqueado. Los de los datos de una persona (131008, 132012…) no paran la campaña.
     */
    private const META_TEMPLATE = ['132000', '132001', '132007', '132015', '132016', '132068'];

    public function __construct(private readonly RecordAuditLog $audit) {}

    /**
     * Por qué la campaña no puede salir ahora, o null. `$accountId`: la cuenta por la que se detuvo.
     *
     * @return array{reason: string, account_id: string|null, message: string}|null
     */
    public function blocker(Workspace $workspace, Campaign $campaign, ?string $accountId = null): ?array
    {
        if (! app(Entitlements::class)->allows($workspace, 'marketing_sends')) {
            return self::cause(self::SUSPENDED, null, __('Tu cuenta está suspendida por un pago pendiente. Ponte al día en Plan y facturación.'));
        }
        $channel = Channel::from($campaign->channel);
        $chosen = $accountId ?? $campaign->channel_account_id;
        $account = $chosen !== null ? ChannelAccount::query()->find($chosen) : ChannelAccount::defaultFor($channel);
        if ($account === null || ! $account->acceptsSends()) {
            return self::cause(PolicyDecision::CHANNEL_UNAVAILABLE, $account, $account?->status === 'paused'
                ? __('El canal está en pausa. Actívalo en Conexiones.')
                : __('El canal no está conectado. Vuelve a conectarlo en Conexiones.'));
        }
        if ($account->problem !== null) {
            return self::cause(PolicyDecision::CHANNEL_PROBLEM, $account, ChannelFault::message($account, $account->problem));
        }
        if (WhatsAppRestriction::blocks($account, WhatsAppRestriction::START)) {
            return self::cause(PolicyDecision::CHANNEL_RESTRICTED, $account, WhatsAppRestriction::message($account, (string) ($workspace->timezone ?: 'America/Bogota')));
        }
        if ($account->isUnofficial()) {
            return self::cause(PolicyDecision::UNOFFICIAL_MARKETING, $account, __('Este WhatsApp no permite campañas. Conecta WhatsApp oficial.'));
        }
        if ($account->provider === 'ses' && ! PlatformSending::emailAllowed($workspace)) {
            return self::cause(PlatformSending::DENIED, $account, PlatformSending::message());
        }
        // En automático con varios números, cada persona sale por el suyo: la calidad se mira con cada una (`CampaignSender`).
        if ($channel === Channel::WhatsApp && ($chosen !== null || count((new WhatsAppSender($workspace->id))->numbers()) < 2) && SendPolicy::lowQuality($account, 'campaign')) {
            return self::cause(PolicyDecision::QUALITY_LOW, $account, __('Meta bajó la calidad de tu número porque varias personas lo bloquearon o lo marcaron como spam. La campaña sigue cuando suba.'));
        }
        // Lo que le pase a la plantilla del mensaje sin cupón solo detiene a ese grupo (0.94.0, `WithoutCoupon\PlainGroup`).
        $issue = ReviewCampaign::templateIssues($campaign, false)[0] ?? null;

        return $issue !== null ? self::cause(self::TEMPLATE, null, $issue['message']) : null;
    }

    /**
     * @return array{reason: string, account_id: string|null, message: string}
     */
    private static function cause(string $reason, ?ChannelAccount $account, string $message): array
    {
        return ['reason' => $reason, 'account_id' => $account?->id, 'message' => $message];
    }

    /**
     * El despachador negó un envío por algo del canal: la causa con su explicación.
     *
     * @return array{reason: string, account_id: string|null, message: string}
     */
    public function denied(Workspace $workspace, Campaign $campaign, string $reason, ?ChannelAccount $account): array
    {
        return $this->blocker($workspace, $campaign, $account?->id) ?? self::cause($reason, $account, PolicyDecision::label($reason));
    }

    /** Un mensaje de la campaña no salió por la cuenta. Devuelve si la campaña quedó (o ya estaba) en pausa. */
    public function byAccount(Workspace $workspace, string $campaignId, string $reason, ChannelAccount $account): bool
    {
        $campaign = Campaign::query()->find($campaignId);
        if ($campaign === null || $campaign->status !== Campaign::SENDING) {
            return $campaign?->status === Campaign::PAUSED;
        }
        $cause = $this->blocker($workspace, $campaign, $account->id) ?? self::cause($reason, $account, PolicyDecision::label($reason));
        $this->pause($workspace, $campaign, $cause);

        return true;
    }

    /** Meta dice que la plantilla no sirve. Devuelve si el mensaje espera con los demás: la campaña quedó (o ya estaba) en pausa. */
    public function byTemplate(Workspace $workspace, Message $message, ?string $code): bool
    {
        if ($message->campaign_id === null || $message->provider !== 'meta_cloud' || ! in_array($code, self::META_TEMPLATE, true)) {
            return false;
        }
        $campaign = Campaign::query()->find($message->campaign_id);
        if ($campaign === null || $campaign->status !== Campaign::SENDING) {
            return $campaign?->status === Campaign::PAUSED;
        }
        if ($message->template_id !== null && $message->template_id === CouponNeed::templateId($campaign)) {
            app(PlainGroup::class)->refused($workspace, $campaign, CarbonImmutable::now()->utc());

            return true; // espera con los de su grupo; los del cupón siguen saliendo (0.94.0)
        }
        // `manual`: aquí la plantilla sale como aprobada, así que nadie sabría cuándo seguir sola.
        $this->pause($workspace, $campaign, self::cause(self::TEMPLATE, null, __('Meta dice que la plantilla ya no se puede enviar: la pausó, la desactivó o cambió. Revísala en Plantillas y reanuda la campaña.')) + ['manual' => true]);

        return true;
    }

    /**
     * `$title` y `$body`: el aviso cuando la causa no es el canal (0.93.0: la primera tanda salió mal, `Pace\FirstBatch`).
     *
     * @param  array{reason: string, account_id: string|null, message: string, manual?: bool}  $cause
     */
    public function pause(Workspace $workspace, Campaign $campaign, array $cause, ?string $title = null, ?string $body = null): void
    {
        $now = CarbonImmutable::now()->utc();
        $stats = ['hold' => $cause + ['at' => $now->toIso8601String()]] + ($campaign->stats ?? []);
        if (Campaign::query()->whereKey($campaign->id)->where('status', Campaign::SENDING)->update(['status' => Campaign::PAUSED, 'stats' => (string) json_encode($stats), 'updated_at' => $now]) !== 1) {
            $campaign->refresh();

            return;
        }
        $campaign->refresh();
        Cache::put(self::probeKey($campaign), 1, $now->addHour());
        $this->audit->handle('campaign.held', $campaign, ['reason' => $cause['reason']], $workspace->id);
        $this->notify($workspace, $campaign, 'campaign.held', $title ?? __('Tu campaña quedó en pausa'), $body ?? __('«:name» no puede salir. :why', ['name' => $campaign->name, 'why' => $cause['message']]));
    }

    /** Sigue sola si la causa ya se arregló. Devuelve si volvió a enviarse. */
    public function resumeIfReady(Workspace $workspace, Campaign $campaign, CarbonImmutable $now): bool
    {
        $hold = self::state($campaign);
        if ($campaign->status !== Campaign::PAUSED || $hold === null || isset($hold['ready_at'])) {
            return false;
        }
        $fresh = CarbonImmutable::parse((string) $hold['at'])->addHours(self::RESUME_HOURS)->greaterThan($now);
        $cause = $this->blocker($workspace, $campaign, $this->heldBy($campaign, $hold));
        if ($cause !== null) {
            if ($fresh && $cause['reason'] === PolicyDecision::CHANNEL_PROBLEM) {
                $this->probe($campaign);
            }

            return false;
        }
        if ($hold['manual'] ?? false) {
            return false;
        }
        if (! $fresh) {
            $campaign->forceFill(['stats' => ['hold' => ['ready_at' => $now->toIso8601String()] + $hold] + ($campaign->stats ?? [])])->save();
            $this->notify($workspace, $campaign, 'campaign.ready', __('Ya puedes reanudar tu campaña'), __('Lo que detenía «:name» ya se arregló. Como pasó más de un día, revisa que siga vigente y reanúdala.', ['name' => $campaign->name]));

            return false;
        }
        if (Campaign::query()->whereKey($campaign->id)->where('status', Campaign::PAUSED)->update(['status' => Campaign::SENDING, 'stats' => self::encode(self::clear($campaign->stats)), 'updated_at' => $now]) !== 1) {
            return false;
        }
        $campaign->refresh();
        app(CampaignSender::class)->resumeMessages($campaign);
        $this->audit->handle('campaign.hold_released', $campaign, ['reason' => $hold['reason'] ?? null], $workspace->id);

        return true;
    }

    /**
     * La cuenta por la que se detuvo. En automático, si ese número ya no está, vale el principal de hoy.
     *
     * @param  array<string, mixed>  $hold
     */
    private function heldBy(Campaign $campaign, array $hold): ?string
    {
        $id = is_string($hold['account_id'] ?? null) ? $hold['account_id'] : null;

        return $id === null || $campaign->channel_account_id !== null || ChannelAccount::query()->find($id)?->acceptsSends() ? $id : null;
    }

    /** Uno de los que esperan sale de prueba, como mucho cada hora: con la campaña detenida nadie más diría si la cuenta volvió. */
    private function probe(Campaign $campaign): void
    {
        if (! Cache::add(self::probeKey($campaign), 1, now()->addHour())) {
            return;
        }
        $message = Message::query()->where('campaign_id', $campaign->id)->where('status', 'deferred')->whereNull('deferred_until')->orderBy('id')->first();
        $message?->forceFill(['payload' => ['probe' => true] + ($message->payload ?? []), 'deferred_until' => now()])->save();
    }

    private static function probeKey(Campaign $campaign): string
    {
        return 'ws:'.$campaign->workspace_id.':campaign_probe:'.$campaign->id;
    }

    /** @return array<string, mixed>|null por qué está detenida */
    public static function state(Campaign $campaign): ?array
    {
        $hold = $campaign->stats['hold'] ?? null;

        return is_array($hold) && isset($hold['at'], $hold['reason']) ? $hold : null;
    }

    /**
     * Para la pantalla de la campaña: el motivo en palabras y si sigue sola o hay que reanudarla.
     *
     * @return array{reason: string, message: string, at: string, auto: bool, ready: bool}|null
     */
    public static function present(Campaign $campaign): ?array
    {
        $hold = self::state($campaign);
        if ($hold === null) {
            return null;
        }
        $fresh = CarbonImmutable::parse((string) $hold['at'])->addHours(self::RESUME_HOURS)->isFuture();

        return [
            'reason' => (string) $hold['reason'],
            'message' => (string) ($hold['message'] ?? ''),
            'at' => (string) $hold['at'],
            'auto' => $fresh && ! ($hold['manual'] ?? false),
            'ready' => isset($hold['ready_at']),
        ];
    }

    /**
     * `stats` sin el motivo de la pausa (al reanudarla).
     *
     * @param  array<string, mixed>|null  $stats
     * @return array<string, mixed>|null
     */
    public static function clear(?array $stats): ?array
    {
        return $stats === null ? null : array_diff_key($stats, ['hold' => true]);
    }

    /** @param array<string, mixed>|null $stats */
    private static function encode(?array $stats): ?string
    {
        return $stats === null || $stats === [] ? null : (string) json_encode($stats);
    }

    private function notify(Workspace $workspace, Campaign $campaign, string $kind, string $title, string $body): void
    {
        DeliverTeamNotice::for($workspace, new TeamNotice(
            kind: $kind, group: 'connections', title: $title, body: mb_substr($body, 0, 300), path: 'campanas/'.$campaign->publicId(),
            dedupe: $kind.':'.$campaign->id.':'.CarbonImmutable::now()->format('YmdHi'),
            subjectType: 'campaign', subjectId: $campaign->id, userIds: $campaign->created_by !== null ? [(string) $campaign->created_by] : [],
        ));
    }
}
