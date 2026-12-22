<?php

declare(strict_types=1);

namespace App\Domain\Campaigns\Actions;

use App\Domain\Campaigns\Audience\AudienceQuery;
use App\Domain\Campaigns\Jobs\StopCampaignMessages;
use App\Domain\Campaigns\Models\Campaign;
use App\Domain\Campaigns\Models\CampaignRecipient;
use App\Domain\Campaigns\Queries\VariantScores;
use App\Domain\Campaigns\Support\CampaignCoupon;
use App\Domain\Campaigns\Support\SendSchedule;
use App\Domain\Commerce\Exceptions\CouponIssueException;
use App\Domain\Consent\Policy\PolicyDecision;
use App\Domain\Consent\Policy\PolicyRequest;
use App\Domain\Consent\Policy\SendPolicy;
use App\Domain\Consent\Support\DeferralLog;
use App\Domain\Contacts\Models\Contact;
use App\Domain\Messaging\Contracts\MessageDispatcher;
use App\Domain\Messaging\Data\DispatchResult;
use App\Domain\Messaging\Data\OutboundMessage;
use App\Domain\Messaging\Enums\Channel;
use App\Domain\Messaging\Enums\MessageKind;
use App\Domain\Messaging\Models\ChannelAccount;
use App\Domain\Messaging\Models\Message;
use App\Domain\Messaging\Sending\StopQueuedMessage;
use App\Domain\Messaging\Support\WhatsAppSender;
use App\Domain\Workspaces\Actions\RecordAuditLog;
use App\Domain\Workspaces\Models\Workspace;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Motor de envío de campañas (modulos.md M10). Lo mueve `igr:campaigns:tick`
 * cada minuto:
 *
 * 1. `materialize`: al llegar su hora, la campaña congela la audiencia en
 *    `campaign_recipients` con el sorteo del grupo de control y de la variante
 *    (deterministas por campaña y contacto) y la hora de cada uno.
 * 2. `sendDue`: despacha por lotes a los que ya les toca. La clave de
 *    idempotencia `campaign:{id}:{contact}` impide reenviar si un lote se repite.
 *    Aplazado → se reprograma en `until`; negado → queda con su motivo.
 * 3. `pickWinner`: con A/B, pasadas `wait_hours` elige la variante con más clics
 *    (o ingresos) por enviado y la manda al resto.
 * 4. `finishIfDone`: sin pendientes y sin mensajes esperando en la fila o aplazados (0.75.0), la campaña queda `sent`.
 *
 * Pausar y cancelar también detienen lo que ya estaba en la fila (0.75.0): el job de envío mira el estado de la campaña justo
 * antes del proveedor. En pausa el mensaje espera sin fecha hasta `resumeMessages`; cancelada, se cierra (`stopMessages`).
 *
 * Con cupón por persona (0.34.0, revisión de módulos M13): antes de crear el cupón se revisa la política sin reservar
 * (no se gastan cupones en quien no recibirá el mensaje), el cupón se emite con `IssueCampaignCoupon` (idempotente) y va
 * en `context.cupon`. Si la tienda falla, el destinatario se aplaza (`coupon_failed`, `COUPON_RETRY_MINUTES`) hasta
 * `COUPON_ATTEMPTS` intentos, el lote se corta y la campaña espera (`stats.coupon.paused_until`); con
 * `COUPON_PAUSE_AFTER` fallas seguidas queda pausada hasta que alguien la reanude.
 *
 * Si el canal, la plantilla o el plan no dejan enviar (0.77.0, `HoldCampaign`), la campaña queda en pausa con el motivo y las
 * personas que faltan siguen pendientes: no era por ellas.
 */
final class CampaignSender
{
    public const BATCH = 500;

    /** Con cupón, cada destinatario espera a la tienda (hasta 10 s): lotes más chicos para caber en el job. */
    public const COUPON_BATCH = 40;

    /** Intentos de crear el cupón de una persona antes de darlo por fallido. */
    public const COUPON_ATTEMPTS = 4;

    /** Minutos de espera después de cada falla seguida de la tienda (la persona y la campaña). */
    public const COUPON_RETRY_MINUTES = [5, 15, 60];

    /** Fallas seguidas de la tienda que pausan la campaña. */
    public const COUPON_PAUSE_AFTER = 5;

    public function __construct(
        private readonly AudienceQuery $audience,
        private readonly MessageDispatcher $dispatcher,
        private readonly SendPolicy $policy,
        private readonly IssueCampaignCoupon $coupons,
        private readonly HoldCampaign $hold,
    ) {}

    /** Cuántos destinatarios toma un lote de esta campaña. */
    public static function batchFor(Campaign $campaign): int
    {
        return CampaignCoupon::enabled($campaign) ? self::COUPON_BATCH : self::BATCH;
    }

    public function materialize(Workspace $workspace, Campaign $campaign, ?CarbonImmutable $now = null): int
    {
        $now = ($now ?? CarbonImmutable::now())->utc();
        $variants = $campaign->variantList();
        $ab = $campaign->hasAbTest();
        $samplePct = $ab ? max(1, min(100, (int) ($campaign->ab_config['sample_pct'] ?? 20))) : 100;
        $inserted = 0;
        $this->audience->query($workspace, $campaign->audience ?? [])
            ->select(['c.id', 'c.country', 'c.timezone', 'c.preferred_hour'])
            // Por clave (c.id > último), no por OFFSET: con 100.000 contactos el OFFSET recorría todo otra vez en cada página (R12).
            ->chunkById(1000, function ($contacts) use ($workspace, $campaign, $variants, $ab, $samplePct, $now, &$inserted): void {
                $rows = [];
                foreach ($contacts as $c) {
                    $id = (string) $c->id;
                    $holdout = self::bucket($campaign->id, $id, 'holdout') < $campaign->holdout_pct;
                    $inSample = ! $ab || self::bucket($campaign->id, $id, 'sample') < $samplePct;
                    $status = $holdout ? CampaignRecipient::SKIPPED : ($inSample ? CampaignRecipient::PENDING : CampaignRecipient::HELD);
                    $rows[] = [
                        'workspace_id' => $workspace->id,
                        'campaign_id' => $campaign->id,
                        'contact_id' => $id,
                        'variant' => $holdout || ! $inSample ? null : self::pickVariant($variants, $campaign->id, $id),
                        'is_holdout' => $holdout,
                        'status' => $status,
                        'reason' => $holdout ? 'holdout' : null,
                        'scheduled_for' => $status === CampaignRecipient::PENDING
                            ? SendSchedule::forContact($campaign, $workspace, $c->country !== null ? (string) $c->country : null, $c->timezone !== null ? (string) $c->timezone : null, $c->preferred_hour !== null ? (int) $c->preferred_hour : null, $now)
                            : null,
                        'created_at' => $now,
                        'updated_at' => $now,
                    ];
                }
                // insertOrIgnore: materializar dos veces no duplica (único campaign_id + contact_id).
                $inserted += DB::table('campaign_recipients')->insertOrIgnore($rows);
            }, 'c.id', 'id');
        $campaign->forceFill(['status' => Campaign::SENDING, 'started_at' => $campaign->started_at ?? $now])->save();

        return $inserted;
    }

    /**
     * Despacha un lote de destinatarios con hora vencida. Devuelve cuántos procesó;
     * si devuelve `batchFor()`, quedan más.
     */
    public function sendDue(Workspace $workspace, Campaign $campaign, ?CarbonImmutable $now = null): int
    {
        if ($campaign->status !== Campaign::SENDING) {
            return 0;
        }
        $now = ($now ?? CarbonImmutable::now())->utc();
        $coupon = CampaignCoupon::enabled($campaign);
        if ($coupon && self::couponPausedUntil($campaign, $now) !== null) {
            return 0; // la tienda falló hace poco: espera antes de volver a pedirle cupones
        }
        $blocker = $this->hold->blocker($workspace, $campaign);
        if ($blocker !== null) {
            $this->hold->pause($workspace, $campaign, $blocker);

            return 0;
        }
        $due = CampaignRecipient::query()->where('campaign_id', $campaign->id)
            ->whereIn('status', [CampaignRecipient::PENDING, CampaignRecipient::DEFERRED])
            ->where('scheduled_for', '<=', $now)
            ->orderBy('scheduled_for')->orderBy('id')->limit(self::batchFor($campaign))->get();
        $channel = Channel::from($campaign->channel);
        // El número elegido o, en automático, el del último chat de cada persona (0.77.0): el mismo para el cupón y el envío.
        $sender = $channel === Channel::WhatsApp && $campaign->channel_account_id === null ? new WhatsAppSender($workspace->id) : null;
        $sender?->preload(array_values(array_map(strval(...), $due->pluck('contact_id')->all())));
        $fixed = $campaign->channel_account_id !== null ? ChannelAccount::query()->find($campaign->channel_account_id) : ($sender === null && $coupon ? ChannelAccount::defaultFor($channel) : null);
        $processed = $lowQuality = 0;
        foreach ($due as $recipient) {
            // Si la pausaron o la cancelaron a mitad del lote, no se preparan los que faltan.
            if ($processed > 0 && $processed % 25 === 0 && Campaign::query()->whereKey($campaign->id)->value('status') !== Campaign::SENDING) {
                break;
            }
            $processed++;
            $templateId = $campaign->templateFor($recipient->variant);
            $from = $sender !== null && $templateId !== null ? $sender->pick($recipient->contact_id, $templateId, true, 'campaign') : $fixed;
            $context = ['campana' => ['nombre' => $campaign->name, 'variante' => $recipient->variant]];
            if ($coupon) {
                $gate = $this->couponGate($workspace, $recipient, $channel, $from, $now);
                if ($gate !== null) {
                    $reason = (string) ($gate['reason'] ?? '');
                    if (($gate['status'] ?? null) === CampaignRecipient::DENIED && in_array($reason, HoldCampaign::DENIALS, true)) {
                        if ($this->waitForChannel($workspace, $campaign, $recipient, $reason, $from, $sender, $now, $lowQuality, $due->count())) {
                            break;
                        }

                        continue;
                    }
                    $recipient->forceFill($gate)->save();

                    continue;
                }
                try {
                    $context['cupon'] = $this->coupons->handle($workspace, $campaign, $recipient, $now);
                } catch (CouponIssueException) {
                    $this->couponFailed($workspace, $campaign, $recipient, $now);

                    break; // si la tienda no responde, no se le insiste con el resto del lote
                }
                $this->couponWorked($campaign);
            }
            try {
                $result = $this->dispatcher->dispatch(new OutboundMessage(
                    workspaceId: $workspace->id,
                    contactId: $recipient->contact_id,
                    channel: $channel,
                    kind: MessageKind::Marketing,
                    sourceType: 'campaign',
                    sourceId: $campaign->id,
                    templateId: $templateId,
                    context: $context,
                    idempotencyKey: 'campaign:'.$campaign->id.':'.$recipient->contact_id,
                    campaignId: $campaign->id,
                    channelAccountId: $campaign->channel_account_id ?? ($sender !== null ? $from?->id : null),
                ));
            } catch (Throwable $e) {
                report($e);
                Log::warning('igr.campaign.dispatch_failed', ['campaign' => $campaign->id, 'recipient' => $recipient->id]);
                $recipient->forceFill(['status' => CampaignRecipient::FAILED, 'reason' => 'dispatch_error'])->save();

                continue;
            }
            if ($result->status === DispatchResult::DENIED && in_array($result->reason, HoldCampaign::DENIALS, true)) {
                if ($this->waitForChannel($workspace, $campaign, $recipient, (string) $result->reason, $from, $sender, $now, $lowQuality, $due->count())) {
                    break;
                }

                continue;
            }
            match ($result->status) {
                DispatchResult::QUEUED, DispatchResult::DUPLICATE => $recipient->forceFill(['status' => CampaignRecipient::SENT, 'message_id' => $result->messageId, 'reason' => null]),
                DispatchResult::DEFERRED => $recipient->forceFill(['status' => CampaignRecipient::DEFERRED, 'scheduled_for' => $result->until, 'reason' => $result->reason]),
                default => $recipient->forceFill(['status' => CampaignRecipient::DENIED, 'reason' => $result->reason]),
            };
            $recipient->save();
        }

        return $processed;
    }

    /**
     * El canal no dejó enviarle a esta persona (0.77.0): sigue pendiente. Devuelve si la campaña quedó en pausa. En automático con
     * varios números, la calidad baja del de una persona no detiene a las demás: ella espera una hora, y solo si le pasa a
     * todo el lote se detiene la campaña.
     */
    private function waitForChannel(Workspace $workspace, Campaign $campaign, CampaignRecipient $recipient, string $reason, ?ChannelAccount $from, ?WhatsAppSender $sender, CarbonImmutable $now, int &$lowQuality, int $batch): bool
    {
        if ($reason === PolicyDecision::QUALITY_LOW && $sender !== null && count($sender->numbers()) > 1) {
            $recipient->forceFill(['status' => CampaignRecipient::DEFERRED, 'reason' => $reason, 'scheduled_for' => $now->addHour()])->save();
            if (++$lowQuality < $batch) {
                return false;
            }
        }
        $this->hold->pause($workspace, $campaign, $this->hold->denied($workspace, $campaign, $reason, $from));

        return true;
    }

    /** Hasta cuándo espera la campaña a la tienda después de una falla (null = no espera). */
    public static function couponPausedUntil(Campaign $campaign, ?CarbonImmutable $now = null): ?CarbonImmutable
    {
        $until = $campaign->stats['coupon']['paused_until'] ?? null;
        if (! is_string($until) || $until === '') {
            return null;
        }
        $at = CarbonImmutable::parse($until)->utc();

        return $at->greaterThan(($now ?? CarbonImmutable::now())->utc()) ? $at : null;
    }

    /**
     * `stats` sin el estado de las fallas del cupón (al reanudar una campaña pausada por la tienda).
     *
     * @return array<string, mixed>|null
     */
    public static function withoutCouponPause(Campaign $campaign): ?array
    {
        $stats = $campaign->stats;
        if (! is_array($stats) || ! array_key_exists('coupon', $stats)) {
            return $stats;
        }
        unset($stats['coupon']);

        return $stats;
    }

    /**
     * Antes de crear el cupón, la política sin reservar (la misma de la revisión): quien no recibirá el mensaje no
     * gasta un cupón. Un destinatario que ya tiene cupón pasa directo: el despachador decide como siempre.
     *
     * @return array<string, mixed>|null los cambios del destinatario si no se envía ahora
     */
    private function couponGate(Workspace $workspace, CampaignRecipient $recipient, Channel $channel, ?ChannelAccount $from, CarbonImmutable $now): ?array
    {
        if ($recipient->coupon_id !== null) {
            return null;
        }
        $contact = Contact::query()->find($recipient->contact_id);
        if ($contact === null) {
            return ['status' => CampaignRecipient::DENIED, 'reason' => PolicyDecision::NO_ADDRESS];
        }
        $decision = $this->policy->check(new PolicyRequest($workspace, $contact, $channel, MessageKind::Marketing, 'campaign', $from, $now));
        if ($decision->deferred()) {
            DeferralLog::record($workspace, $decision->reason, $now);

            return ['status' => CampaignRecipient::DEFERRED, 'scheduled_for' => $decision->until ?? $now->addHour(), 'reason' => $decision->reason];
        }
        if ($decision->denied()) {
            return ['status' => CampaignRecipient::DENIED, 'reason' => (string) $decision->reason];
        }

        return null;
    }

    private function couponFailed(Workspace $workspace, Campaign $campaign, CampaignRecipient $recipient, CarbonImmutable $now): void
    {
        $attempts = $recipient->coupon_attempts + 1;
        $wait = fn (int $n): int => self::COUPON_RETRY_MINUTES[min($n, count(self::COUPON_RETRY_MINUTES)) - 1];
        $recipient->forceFill($attempts >= self::COUPON_ATTEMPTS
            ? ['status' => CampaignRecipient::FAILED, 'reason' => 'coupon_failed', 'coupon_attempts' => $attempts]
            : ['status' => CampaignRecipient::DEFERRED, 'reason' => 'coupon_failed', 'coupon_attempts' => $attempts, 'scheduled_for' => $now->addMinutes($wait($attempts))])->save();
        Log::warning('igr.campaign.coupon_failed', ['campaign' => $campaign->id, 'recipient' => $recipient->id, 'attempt' => $attempts]);

        $failures = (int) ($campaign->stats['coupon']['failures'] ?? 0) + 1;
        $state = ['failures' => $failures, 'paused_until' => $now->addMinutes($wait($failures))->toIso8601String()];
        if ($failures < self::COUPON_PAUSE_AFTER) {
            $campaign->forceFill(['stats' => array_merge($campaign->stats ?? [], ['coupon' => $state])])->save();

            return;
        }
        $campaign->forceFill(['status' => Campaign::PAUSED, 'stats' => array_merge($campaign->stats ?? [], ['coupon' => $state + ['paused_at' => $now->toIso8601String()]])])->save();
        app(RecordAuditLog::class)->handle('campaign.coupon_paused', $campaign, ['failures' => $failures], $workspace->id);
    }

    /** La tienda respondió: se olvidan las fallas seguidas. */
    private function couponWorked(Campaign $campaign): void
    {
        if (isset($campaign->stats['coupon'])) {
            $campaign->forceFill(['stats' => self::withoutCouponPause($campaign)])->save();
        }
    }

    /**
     * A/B: elige la variante ganadora (más clics o ingresos por mensaje enviado) y
     * libera al resto con esa variante. Devuelve la ganadora o null si aún no toca.
     */
    public function pickWinner(Workspace $workspace, Campaign $campaign, ?CarbonImmutable $now = null, bool $force = false): ?string
    {
        if (! $campaign->hasAbTest() || $campaign->winner_variant !== null || $campaign->started_at === null) {
            return $campaign->winner_variant;
        }
        $now = ($now ?? CarbonImmutable::now())->utc();
        $wait = max(1, (int) ($campaign->ab_config['wait_hours'] ?? 4));
        if (! $force && CarbonImmutable::instance($campaign->started_at)->addHours($wait)->greaterThan($now)) {
            return null;
        }
        $scores = VariantScores::for($campaign);
        $metric = ($campaign->ab_config['metric'] ?? 'clicks') === 'revenue' ? 'revenue_per_sent' : 'click_rate';
        $winner = $campaign->variantList()[0]['key'];
        $best = -1.0;
        foreach ($campaign->variantList() as $v) {
            $score = (float) ($scores[$v['key']][$metric] ?? 0);
            if ($score > $best) {
                [$best, $winner] = [$score, $v['key']];
            }
        }
        $campaign->forceFill(['winner_variant' => $winner, 'stats' => array_merge($campaign->stats ?? [], ['ab' => ['metric' => $metric, 'scores' => $scores, 'decided_at' => $now->toIso8601String()]])])->save();

        CampaignRecipient::query()->where('campaign_id', $campaign->id)->where('status', CampaignRecipient::HELD)
            ->chunkById(1000, function ($held) use ($workspace, $campaign, $winner, $now): void {
                $contacts = DB::table('contacts')->whereIn('id', $held->pluck('contact_id')->all())->get(['id', 'country', 'timezone', 'preferred_hour'])->keyBy('id');
                foreach ($held as $recipient) {
                    $c = $contacts->get($recipient->contact_id);
                    $recipient->forceFill([
                        'variant' => $winner,
                        'status' => CampaignRecipient::PENDING,
                        'scheduled_for' => SendSchedule::forContact($campaign, $workspace, $c?->country, $c?->timezone, $c?->preferred_hour !== null ? (int) $c->preferred_hour : null, $now),
                    ])->save();
                }
            });

        return $winner;
    }

    /**
     * Sin destinatarios pendientes, aplazados ni retenidos y sin mensajes esperando: la campaña terminó. Con un dominio de
     * correo nuevo los mensajes esperan días en la fila y la campaña decía «Enviada» a los 10 minutos (0.75.0).
     *
     * No queda abierta para siempre: un mensaje siempre acaba enviado, fallido o vencido (`SendMessageJob`,
     * `ResolveStuckMessages`), y uno que quedó en pausa por una carrera con «Reanudar» vuelve aquí a la fila.
     */
    public function finishIfDone(Campaign $campaign, ?CarbonImmutable $now = null): bool
    {
        if ($campaign->status !== Campaign::SENDING) {
            return false;
        }
        $open = CampaignRecipient::query()->where('campaign_id', $campaign->id)
            ->whereIn('status', [CampaignRecipient::PENDING, CampaignRecipient::DEFERRED, CampaignRecipient::HELD])->exists();
        if (self::waiting($campaign->id)->exists()) {
            $this->resumeMessages($campaign);

            return false;
        }
        if ($open) {
            return false;
        }
        $campaign->forceFill(['status' => Campaign::SENT, 'finished_at' => ($now ?? CarbonImmutable::now())->utc()])->save();

        return true;
    }

    /**
     * Los mensajes de la campaña que todavía no salen: en la fila, aplazados o enviándose.
     *
     * @return Builder<Message>
     */
    public static function waiting(string $campaignId): Builder
    {
        return Message::query()->where('campaign_id', $campaignId)->whereIn('status', ['queued', 'deferred', 'sending']);
    }

    /** Los mensajes que esperaban por la pausa vuelven a la fila en el próximo minuto (`igr:messages:requeue`). */
    public function resumeMessages(Campaign $campaign): int
    {
        return Message::query()->where('campaign_id', $campaign->id)->where('status', 'deferred')->whereNull('deferred_until')
            ->update(['deferred_until' => now(), 'updated_at' => now()]);
    }

    public function cancel(Campaign $campaign): void
    {
        // Primero el estado: desde aquí el job de envío ya no deja salir ninguno.
        $campaign->forceFill(['status' => Campaign::CANCELLED, 'finished_at' => now()])->save();
        CampaignRecipient::query()->where('campaign_id', $campaign->id)
            ->whereIn('status', [CampaignRecipient::PENDING, CampaignRecipient::DEFERRED, CampaignRecipient::HELD])
            ->update(['status' => CampaignRecipient::SKIPPED, 'reason' => 'cancelled', 'updated_at' => now()]);
        StopCampaignMessages::dispatch($campaign->workspace_id, $campaign->id);
    }

    /**
     * Cierra un lote de los mensajes que esperaban de una campaña cancelada y devuelve el cupo de frecuencia a cada persona:
     * así la campaña corregida puede salirles hoy mismo. Devuelve cuántos cerró.
     */
    public function stopMessages(Workspace $workspace, Campaign $campaign, int $limit): int
    {
        $stop = app(StopQueuedMessage::class);
        $closed = 0;
        foreach (Message::query()->where('campaign_id', $campaign->id)->whereIn('status', ['queued', 'deferred'])->limit($limit)->get() as $message) {
            $closed += $stop->handle($workspace, $message, PolicyDecision::CANCELLED) ? 1 : 0;
        }

        return $closed;
    }

    /** Valor determinista de 0 a 99 por campaña, contacto y sorteo. */
    public static function bucket(string $campaignId, string $contactId, string $salt): int
    {
        return (int) (hexdec(substr(hash('sha256', $campaignId.':'.$contactId.':'.$salt), 0, 8)) % 100);
    }

    /** @param list<array{key: string, template_id: string|null, weight: int}> $variants */
    private static function pickVariant(array $variants, string $campaignId, string $contactId): string
    {
        $total = array_sum(array_column($variants, 'weight'));
        $point = self::bucket($campaignId, $contactId, 'variant') * $total / 100;
        $acc = 0;
        foreach ($variants as $v) {
            $acc += $v['weight'];
            if ($point < $acc) {
                return $v['key'];
            }
        }

        $last = end($variants);

        return $last === false ? 'A' : $last['key'];
    }
}
