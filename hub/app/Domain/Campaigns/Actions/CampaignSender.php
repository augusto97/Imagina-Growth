<?php

declare(strict_types=1);

namespace App\Domain\Campaigns\Actions;

use App\Domain\Approvals\ApprovalGate;
use App\Domain\Campaigns\Audience\AudienceQuery;
use App\Domain\Campaigns\Jobs\PrepareCampaignJob;
use App\Domain\Campaigns\Jobs\StopCampaignMessages;
use App\Domain\Campaigns\Models\Campaign;
use App\Domain\Campaigns\Models\CampaignRecipient;
use App\Domain\Campaigns\Pace\CampaignPace;
use App\Domain\Campaigns\Queries\VariantScores;
use App\Domain\Campaigns\Support\CampaignCoupon;
use App\Domain\Campaigns\Support\DailyRoom;
use App\Domain\Campaigns\Support\HeldRecipients;
use App\Domain\Campaigns\Support\SendSchedule;
use App\Domain\Campaigns\WithoutCoupon\CouponNeed;
use App\Domain\Campaigns\WithoutCoupon\PlainGroup;
use App\Domain\Commerce\Coupons\BuyingHabits;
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
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Throwable;

/**
 * Motor de envío de campañas (modulos.md M10). Lo mueve `igr:campaigns:tick`
 * cada minuto:
 *
 * 1. `start` y `materialize`: al llegar su hora queda «Preparando…» (0.84.0) y, en segundo plano, congela la audiencia en
 *    `campaign_recipients` con el sorteo del grupo de control y de la variante (deterministas por campaña y contacto) y la
 *    hora de cada uno. Si mientras tanto alguien la cancela, la pausa o la edita, la lista se quita y no sale nada.
 * 2. `sendDue`: despacha por lotes a los que ya les toca. La clave de
 *    idempotencia `campaign:{id}:{contact}` impide reenviar si un lote se repite.
 *    Aplazado → se reprograma en `until`; negado → queda con su motivo.
 * 3. `pickWinner`: con A/B, pasadas `wait_hours` desde que la muestra salió (0.78.0) elige la variante con más clics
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
 *
 * Con «No enviar después de…» (0.78.0, `send_until`) lo que no alcanzó a salir se omite con ese motivo (`closeLate`), y con
 * `daily_cap` sale como mucho a esas personas cada 24 horas.
 *
 * Con ritmo (0.93.0, `Pace\CampaignPace`), antes de tomar a nadie se pregunta a cuántas personas más les puede llegar ahora: la tanda, el
 * horario que se eligió, los chats que esperan y cómo cayó lo que ya salió. Sin él, nada de eso se mira.
 *
 * Con el cupón solo para quien lo necesita (0.94.0, `WithoutCoupon\CouponNeed`), la lista congela a quién le toca cada mensaje
 * (`coupon_group`), con las compras hasta la revisión: comprar mientras sale no lo cambia. Quien compra sin descuento recibe el suyo, no
 * entra en la prueba A/B ni gasta un cupón, y una tienda que no responde no lo frena.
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

    /** Intentos de preparar el mensaje de una persona cuando algo inesperado falla (0.78.0), y los minutos entre uno y otro. */
    public const DISPATCH_ATTEMPTS = 3;

    public const DISPATCH_RETRY_MINUTES = 5;

    /** La prueba A/B se mide cuando salió esta parte de la muestra (los que faltan pueden estar aplazados varios días)… */
    public const AB_SAMPLE_OUT = 0.8;

    /** …o, si no, estas horas después del primer envío, además de la espera: el resto no se queda sin la campaña. */
    public const AB_MAX_HOURS = 24;

    /** Fallas seguidas de la tienda que pausan la campaña. */
    public const COUPON_PAUSE_AFTER = 5;

    /** Personas por bloque al armar la lista: entre uno y otro se mira si alguien detuvo la campaña (0.84.0). */
    public const LIST_CHUNK = 1000;

    /** Segundos que una tarea tiene la lista para ella sola; si se corta, otra la retoma después. */
    public const PREPARE_SECONDS = 330;

    /** Veces que se intenta armar la lista antes de devolver la campaña a borrador con un aviso. */
    public const PREPARE_ATTEMPTS = 8;

    public function __construct(
        private readonly AudienceQuery $audience,
        private readonly MessageDispatcher $dispatcher,
        private readonly SendPolicy $policy,
        private readonly IssueCampaignCoupon $coupons,
        private readonly HoldCampaign $hold,
        private readonly CampaignPace $pace,
    ) {}

    /** Cuántos destinatarios toma un lote de esta campaña. */
    public static function batchFor(Campaign $campaign): int
    {
        return CampaignCoupon::enabled($campaign) ? self::COUPON_BATCH : self::BATCH;
    }

    /**
     * Empieza a prepararla (0.84.0): queda «Preparando…» al instante y la lista se arma en segundo plano. Solo si sigue en uno de
     * esos estados: si alguien la cambió mientras tanto, no hace nada y devuelve false.
     *
     * @param  list<string>  $from
     * @param  array<string, mixed>  $changes
     * @param  bool  $review  la revisión que se guardó es de antes: se hace otra vez, también en segundo plano
     */
    public function start(Campaign $campaign, array $from, array $changes = [], bool $review = false): bool
    {
        $changes['stats'] = self::withoutPrepare(array_key_exists('stats', $changes) ? $changes['stats'] : $campaign->stats);
        if (! $campaign->moveTo(Campaign::PREPARING, $from, $changes)) {
            return false;
        }
        PrepareCampaignJob::dispatch($campaign->workspace_id, $campaign->id, $review);

        return true;
    }

    /**
     * Arma la lista de una campaña programada o «Preparando…» y la deja enviándose. Devuelve a cuántas personas puso.
     *
     * Una sola tarea a la vez por campaña; la que no alcanza a entrar se va y `igr:campaigns:tick` la retoma si hace falta. Si
     * alguien la detuvo y la volvió a aprobar mientras se armaba la lista vieja, aquí mismo se pide la nueva.
     */
    public function materialize(Workspace $workspace, Campaign $campaign, ?CarbonImmutable $now = null): int
    {
        $now = ($now ?? CarbonImmutable::now())->utc();
        $inserted = Cache::lock('ws:'.$workspace->id.':campaign:'.$campaign->id.':prepare', self::PREPARE_SECONDS)
            ->get(fn (): ?int => $this->buildList($workspace, $campaign, $now));
        if ($inserted === null && $campaign->refresh()->status === Campaign::PREPARING) {
            PrepareCampaignJob::dispatch($workspace->id, $campaign->id);
        }

        return (int) $inserted;
    }

    /** @return int|null cuántas personas puso; null si alguien la detuvo mientras se armaba (la lista se quita) */
    private function buildList(Workspace $workspace, Campaign $campaign, CarbonImmutable $now): ?int
    {
        $mark = $this->claim($workspace, $campaign);
        // Los grupos al día, y si falta uno no sale (0.78.0).
        if ($mark === null || ! app(PrepareCampaignGroups::class)->handle($workspace, $campaign)) {
            return 0;
        }
        // Si alguien la aprobó, sale lo que aprobó (0.94.0): si cambió, o son muchas más personas, vuelve a borrador con un aviso.
        if (! app(ApprovalGate::class)->leaves($workspace, $campaign)) {
            return 0;
        }
        self::dropList($campaign); // lo que dejó una preparación que se cortó: vale la lista de ahora
        $variants = $campaign->variantList();
        $ab = $campaign->hasAbTest();
        $samplePct = $ab ? max(1, min(100, (int) ($campaign->ab_config['sample_pct'] ?? 20))) : 100;
        $need = CouponNeed::enabled($campaign) ? CouponNeed::rule($campaign) : null;
        $habits = $need === null ? null : new BuyingHabits($workspace->id);
        $asOf = CouponNeed::asOf($campaign, $now);
        $inserted = 0;
        $stopped = false;
        $this->audience->query($workspace, $campaign->audience ?? [])
            ->select(['c.id', 'c.country', 'c.timezone', 'c.preferred_hour'])
            // Por clave (c.id > último), no por OFFSET: con 100.000 contactos el OFFSET recorría todo otra vez en cada página (R12).
            ->chunkById(self::LIST_CHUNK, function ($contacts) use ($workspace, $campaign, $mark, $variants, $ab, $samplePct, $need, $habits, $asOf, $now, &$inserted, &$stopped): bool {
                if (! self::prepares($campaign->id, $mark)->exists()) {
                    $stopped = true;

                    return false;
                }
                $bought = $habits?->of(array_values(array_map(strval(...), $contacts->pluck('id')->all())), $asOf) ?? [];
                $rows = [];
                foreach ($contacts as $c) {
                    $id = (string) $c->id;
                    $holdout = self::inHoldout($campaign, $id);
                    $group = $need === null ? null : ($need->buysAtFullPrice($bought[$id] ?? null) ? CouponNeed::PLAIN : CouponNeed::COUPON);
                    $plain = $group === CouponNeed::PLAIN; // su mensaje es otro: no entra en la prueba A/B
                    $inSample = $plain || ! $ab || self::bucket($campaign->id, $id, 'sample') < $samplePct;
                    $status = $holdout ? CampaignRecipient::SKIPPED : ($inSample ? CampaignRecipient::PENDING : CampaignRecipient::HELD);
                    $rows[] = [
                        'workspace_id' => $workspace->id,
                        'campaign_id' => $campaign->id,
                        'contact_id' => $id,
                        'variant' => $holdout || $plain || ! $inSample ? null : self::pickVariant($variants, $campaign->id, $id),
                        'coupon_group' => $group,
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

                return true;
            }, 'c.id', 'id');
        // Empieza a enviarse solo si sigue siendo esta preparación (0.84.0): en ese mismo instante alguien pudo cancelarla.
        $stats = self::withoutPrepare($campaign->stats);
        $started = ! $stopped && self::prepares($campaign->id, $mark)->update([
            'status' => Campaign::SENDING, 'started_at' => $now, 'updated_at' => now(),
            'stats' => $stats === null ? null : json_encode($stats, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR),
        ]) === 1;
        if (! $started) {
            self::dropList($campaign);
        }
        $campaign->refresh();

        return $started ? $inserted : null;
    }

    /**
     * Se queda con la preparación. La marca (`stats.prepare.id`) dice, mientras se arma la lista, si alguien la canceló, la pausó
     * o la editó, aunque después la haya aprobado otra vez. Tras varios intentos fallidos vuelve a borrador con un aviso.
     */
    private function claim(Workspace $workspace, Campaign $campaign): ?string
    {
        $campaign->refresh();
        $tries = (int) ($campaign->stats['prepare']['tries'] ?? 0) + 1;
        if ($tries > self::PREPARE_ATTEMPTS) {
            app(PrepareCampaignGroups::class)->giveUp($workspace, $campaign);

            return null;
        }
        $mark = (string) Str::ulid();

        return $campaign->moveTo(Campaign::PREPARING, [Campaign::SCHEDULED, Campaign::PREPARING], ['stats' => ['prepare' => ['id' => $mark, 'tries' => $tries]] + ($campaign->stats ?? [])]) ? $mark : null;
    }

    /** @return Builder<Campaign> la campaña, si la sigue preparando esta misma tarea */
    private static function prepares(string $campaignId, string $mark): Builder
    {
        return Campaign::query()->whereKey($campaignId)->where('status', Campaign::PREPARING)->where('stats->prepare->id', $mark);
    }

    /** Quita la lista de una campaña que no llegó a empezar. Lo que ya tuviera un mensaje no se toca. */
    private static function dropList(Campaign $campaign): void
    {
        do {
            $deleted = CampaignRecipient::query()->where('campaign_id', $campaign->id)->whereNull('message_id')->limit(5000)->delete();
        } while ($deleted === 5000);
    }

    /**
     * `stats` sin la marca de quien arma la lista (null si no queda nada).
     *
     * @param  array<string, mixed>|null  $stats
     * @return array<string, mixed>|null
     */
    private static function withoutPrepare(?array $stats): ?array
    {
        unset($stats['prepare']);

        return $stats === [] ? null : $stats;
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
        if ($this->closeLate($campaign, $now)) {
            return 0;
        }
        app(PlainGroup::class)->sync($workspace, $campaign, $now);
        $limit = min(self::batchFor($campaign), DailyRoom::left($campaign, $now) ?? PHP_INT_MAX);
        if ($limit < 1) {
            return 0; // ya salió a las de hoy: sigue cuando se cumplan 24 horas
        }
        $coupon = CampaignCoupon::enabled($campaign);
        $storeDown = $coupon && self::couponPausedUntil($campaign, $now) !== null;
        if ($storeDown && ! CouponNeed::enabled($campaign)) {
            return 0; // la tienda falló hace poco: espera antes de volver a pedirle cupones
        }
        $blocker = $this->hold->blocker($workspace, $campaign);
        if ($blocker !== null) {
            $this->hold->pause($workspace, $campaign, $blocker);

            return 0;
        }
        $room = null;
        if ($campaign->pace !== null) {
            $room = min($limit, $this->pace->room($workspace, $campaign, $now));
            if ($room < 1) {
                return 0; // la tanda ya salió, no es la hora elegida o el equipo tiene muchos chats sin responder (0.93.0)
            }
            $limit = self::batchFor($campaign); // a quien no se le puede escribir no gasta el lugar de otra persona en la tanda
        }
        $due = CampaignRecipient::query()->where('campaign_id', $campaign->id)
            ->whereIn('status', [CampaignRecipient::PENDING, CampaignRecipient::DEFERRED])
            ->where('scheduled_for', '<=', $now)
            ->when($storeDown, fn (Builder $q) => $q->where('coupon_group', CouponNeed::PLAIN)) // a ellos no les hace falta la tienda
            ->when($room !== null, fn (Builder $q) => CampaignPace::firstToClose($q, $workspace, $now))
            ->orderBy('scheduled_for')->orderBy('id')->limit($limit)->get();
        $channel = Channel::from($campaign->channel);
        // El número elegido o, en automático, el del último chat de cada persona (0.77.0): el mismo para el cupón y el envío.
        $sender = $channel === Channel::WhatsApp && $campaign->channel_account_id === null ? new WhatsAppSender($workspace->id) : null;
        $sender?->preload(array_values(array_map(strval(...), $due->pluck('contact_id')->all())));
        $fixed = $campaign->channel_account_id !== null ? ChannelAccount::query()->find($campaign->channel_account_id) : ($sender === null && $coupon ? ChannelAccount::defaultFor($channel) : null);
        $processed = $lowQuality = $out = 0;
        foreach ($due as $recipient) {
            if ($room !== null && $out >= $room) {
                break; // la tanda está completa
            }
            // Si la pausaron o la cancelaron a mitad del lote, no se preparan los que faltan.
            if ($processed > 0 && $processed % 25 === 0 && Campaign::query()->whereKey($campaign->id)->value('status') !== Campaign::SENDING) {
                break;
            }
            $processed++;
            $plain = $recipient->coupon_group === CouponNeed::PLAIN;
            $templateId = $plain ? CouponNeed::templateId($campaign) : $campaign->templateFor($recipient->variant);
            $from = $sender !== null && $templateId !== null ? $sender->pick($recipient->contact_id, $templateId, true, 'campaign') : $fixed;
            $context = ['campana' => ['nombre' => $campaign->name, 'variante' => $recipient->variant]];
            if ($coupon && ! $plain) {
                $gate = $this->couponGate($workspace, $campaign, $recipient, $channel, $from, $now);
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
                $attempts = $recipient->attempts + 1;
                Log::warning('igr.campaign.dispatch_failed', ['campaign' => $campaign->id, 'recipient' => $recipient->id, 'attempt' => $attempts]);
                // Dos intentos más (0.78.0): la clave de idempotencia impide que le llegue dos veces.
                $recipient->forceFill(['attempts' => $attempts, 'reason' => 'dispatch_error'] + ($attempts < self::DISPATCH_ATTEMPTS
                    ? ['status' => CampaignRecipient::DEFERRED, 'scheduled_for' => $now->addMinutes(self::DISPATCH_RETRY_MINUTES * $attempts)]
                    : ['status' => CampaignRecipient::FAILED]))->save();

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
                DispatchResult::DEFERRED => $recipient->forceFill(self::deferral($campaign, $result->until, $result->reason)),
                default => $recipient->forceFill(['status' => CampaignRecipient::DENIED, 'reason' => $result->reason]),
            };
            $recipient->save();
            $out += $result->status === DispatchResult::QUEUED ? 1 : 0;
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

    /**
     * Aplazar a una persona, u omitirla ya si su turno cae después de la hora límite de la campaña (0.78.0).
     *
     * @return array<string, mixed>
     */
    private static function deferral(Campaign $campaign, ?CarbonImmutable $until, ?string $reason): array
    {
        return $until !== null && $campaign->isLate($until)
            ? ['status' => CampaignRecipient::SKIPPED, 'reason' => PolicyDecision::TOO_LATE]
            : ['status' => CampaignRecipient::DEFERRED, 'scheduled_for' => $until, 'reason' => $reason];
    }

    /**
     * Pasó «No enviar después de…» (0.78.0): los que faltan se omiten con ese motivo y lo que esperaba en la fila se cierra.
     * Devuelve si la hora ya pasó.
     */
    public function closeLate(Campaign $campaign, ?CarbonImmutable $now = null): bool
    {
        if (! $campaign->isLate(($now ?? CarbonImmutable::now())->utc())) {
            return false;
        }
        $leftOut = CampaignRecipient::query()->where('campaign_id', $campaign->id)
            ->whereIn('status', [CampaignRecipient::PENDING, CampaignRecipient::DEFERRED, CampaignRecipient::HELD])
            ->update(['status' => CampaignRecipient::SKIPPED, 'reason' => PolicyDecision::TOO_LATE, 'updated_at' => now()]);
        if ($leftOut > 0 && $campaign->pace !== null) {
            CampaignPace::tellLeftOut($campaign, $leftOut);
        }
        if (Message::query()->where('campaign_id', $campaign->id)->whereIn('status', ['queued', 'deferred'])->exists()) {
            StopCampaignMessages::dispatch($campaign->workspace_id, $campaign->id);
        }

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
    private function couponGate(Workspace $workspace, Campaign $campaign, CampaignRecipient $recipient, Channel $channel, ?ChannelAccount $from, CarbonImmutable $now): ?array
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

            return self::deferral($campaign, $decision->until ?? $now->addHour(), $decision->reason);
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
        if ($campaign->moveTo(Campaign::PAUSED, [Campaign::SENDING], ['stats' => array_merge($campaign->stats ?? [], ['coupon' => $state + ['paused_at' => $now->toIso8601String()]])])) {
            app(RecordAuditLog::class)->handle('campaign.coupon_paused', $campaign, ['failures' => $failures], $workspace->id);
        }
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
        if (! $campaign->hasAbTest() || $campaign->started_at === null) {
            return $campaign->winner_variant;
        }
        $now = ($now ?? CarbonImmutable::now())->utc();
        if ($campaign->winner_variant === null) {
            $wait = max(1, (int) ($campaign->ab_config['wait_hours'] ?? 4));
            if (! $force && ! $this->sampleMeasured($campaign, $wait, $now)) {
                return null;
            }
            $this->decideWinner($campaign, $now);
        }
        // También si ya se había elegido: un corte a mitad dejaba a los demás en espera para siempre (0.84.0).
        $this->releaseHeld($workspace, $campaign, (string) $campaign->winner_variant, $now);

        return $campaign->winner_variant;
    }

    /** Mide las versiones y guarda la ganadora, una sola vez aunque dos procesos lo hagan a la vez. */
    private function decideWinner(Campaign $campaign, CarbonImmutable $now): void
    {
        $scores = VariantScores::for($campaign);
        $metric = ($campaign->ab_config['metric'] ?? 'clicks') === 'revenue' ? 'revenue_per_sent' : 'click_rate';
        $points = [];
        foreach ($campaign->variantList() as $v) {
            $points[$v['key']] = ($scores[$v['key']]['sent'] ?? 0) > 0 ? (float) $scores[$v['key']][$metric] : -1.0;
        }
        $top = $points === [] ? -1.0 : max($points);
        $best = array_keys($points, $top, true);
        // Un empate no es una ganadora (0.78.0): el resto recibe la primera y el reporte lo dice.
        $result = ['outcome' => match (true) {
            $top < 0 => 'no_data',
            count($best) > 1 => 'tie',
            default => 'winner',
        }, 'tied' => count($best) > 1 ? array_map(strval(...), $best) : []];
        $stats = array_merge($campaign->stats ?? [], ['ab' => $result + ['metric' => $metric, 'scores' => $scores, 'decided_at' => $now->toIso8601String()]]);
        Campaign::query()->whereKey($campaign->id)->whereNull('winner_variant')->update([
            'winner_variant' => (string) ($best[0] ?? 'A'), 'stats' => json_encode($stats, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR), 'updated_at' => now(),
        ]);
        $campaign->refresh();
    }

    /** Suelta a quienes esperaban la versión ganadora (`HeldRecipients`). Los del mensaje sin cupón no la esperan: los suelta `PlainGroup`. */
    private function releaseHeld(Workspace $workspace, Campaign $campaign, string $winner, CarbonImmutable $now): void
    {
        HeldRecipients::release($workspace, $campaign, $now, fn ($q) => $q->whereNull('r.coupon_group')->orWhere('r.coupon_group', CouponNeed::COUPON), ['variant' => $winner]);
    }

    /**
     * ¿La muestra ya salió y pasó la espera? (0.78.0) Antes la espera contaba desde que se preparaba la lista, hasta 26 horas
     * antes del primer envío, y se elegía ganadora sin que nadie hubiera recibido nada.
     */
    private function sampleMeasured(Campaign $campaign, int $wait, CarbonImmutable $now): bool
    {
        $sample = self::sample($campaign, $wait);
        if ($sample['deadline'] === null) {
            return $sample['waiting'] === 0; // a nadie de la muestra se le pudo escribir: no hay nada que esperar
        }

        return ($sample['decides_at'] ?? $sample['deadline'])->lessThanOrEqualTo($now);
    }

    /**
     * En qué va la muestra de la prueba A/B: a cuántas personas les llegó, cuántas faltan, cuántas hacen falta para medir y cuándo se elige la
     * versión (`decides_at`, si ya se sabe) o, como tarde, `deadline`; los dos en null si todavía no le llega a nadie. Con ella se dice
     * también cuándo termina una campaña por tandas (0.93.0, `Pace\PaceForecast`).
     *
     * @return array{sent: int, waiting: int, needed: int, decides_at: CarbonImmutable|null, deadline: CarbonImmutable|null}
     */
    public static function sample(Campaign $campaign, int $wait): array
    {
        $sample = fn () => DB::table('campaign_recipients as r')->leftJoin('messages as m', 'm.id', '=', 'r.message_id')
            ->where('r.campaign_id', $campaign->id)->where('r.is_holdout', false)->whereNotNull('r.variant');
        $waiting = $sample()->where(fn ($q) => $q->whereIn('r.status', [CampaignRecipient::PENDING, CampaignRecipient::DEFERRED])->orWhereIn('m.status', ['queued', 'deferred', 'sending']))->count();
        $out = fn () => $sample()->where('r.status', CampaignRecipient::SENT)->where(fn ($q) => $q->whereNull('m.id')->orWhereNotIn('m.status', ['queued', 'deferred', 'sending', 'failed', 'bounced']));
        $sent = $out()->count();
        $needed = (int) ceil(($sent + $waiting) * self::AB_SAMPLE_OUT);
        if ($sent === 0) {
            return ['sent' => 0, 'waiting' => $waiting, 'needed' => $needed, 'decides_at' => null, 'deadline' => null];
        }
        $at = fn (int $position): CarbonImmutable => CarbonImmutable::parse((string) $out()->selectRaw('COALESCE(m.sent_at, m.created_at, r.updated_at) AS at')
            ->orderBy('at')->offset($position - 1)->limit(1)->value('at'), 'UTC');
        $deadline = $at(1)->addHours(self::AB_MAX_HOURS + $wait);

        return ['sent' => $sent, 'waiting' => $waiting, 'needed' => $needed, 'decides_at' => $sent >= $needed ? $at($needed)->addHours($wait)->min($deadline) : null, 'deadline' => $deadline];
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

        return $campaign->moveTo(Campaign::SENT, [Campaign::SENDING], ['finished_at' => ($now ?? CarbonImmutable::now())->utc()]);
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
        // Los del mensaje sin cupón que Meta devolvió esperan otra cosa: que la plantilla sirva o que alguien decida (0.94.0, `PlainGroup`).
        $returned = isset($campaign->coupon_need['wait']) ? PlainGroup::returned($campaign)->pluck('id')->all() : [];

        return Message::query()->where('campaign_id', $campaign->id)->where('status', 'deferred')->whereNull('deferred_until')->whereNotIn('id', $returned)
            ->update(['deferred_until' => now(), 'updated_at' => now()]);
    }

    /** Devuelve false si ya no se podía cancelar (terminó o alguien la devolvió a borrador). */
    public function cancel(Campaign $campaign): bool
    {
        // Primero el estado: desde aquí el job de envío ya no deja salir ninguno y, si se estaba armando la lista, se quita.
        if (! $campaign->moveTo(Campaign::CANCELLED, [Campaign::SCHEDULED, Campaign::PREPARING, Campaign::SENDING, Campaign::PAUSED], ['finished_at' => now()])) {
            return false;
        }
        CampaignRecipient::query()->where('campaign_id', $campaign->id)
            ->whereIn('status', [CampaignRecipient::PENDING, CampaignRecipient::DEFERRED, CampaignRecipient::HELD])
            ->update(['status' => CampaignRecipient::SKIPPED, 'reason' => 'cancelled', 'updated_at' => now()]);
        StopCampaignMessages::dispatch($campaign->workspace_id, $campaign->id);

        return true;
    }

    /**
     * Cierra un lote de los mensajes que esperaban de una campaña cancelada (o que pasó su hora límite) y devuelve el cupo de
     * frecuencia a cada persona: así la campaña corregida puede salirles hoy mismo. Devuelve cuántos cerró.
     */
    public function stopMessages(Workspace $workspace, Campaign $campaign, int $limit, string $reason = PolicyDecision::CANCELLED): int
    {
        $stop = app(StopQueuedMessage::class);
        $closed = 0;
        foreach (Message::query()->where('campaign_id', $campaign->id)->whereIn('status', ['queued', 'deferred'])->limit($limit)->get() as $message) {
            $closed += $stop->handle($workspace, $message, $reason) ? 1 : 0;
        }

        return $closed;
    }

    /** ¿Esta persona queda en el grupo de control? El mismo sorteo en la revisión y al enviar (0.84.0). */
    public static function inHoldout(Campaign $campaign, string $contactId): bool
    {
        return $campaign->holdout_pct > 0 && self::bucket($campaign->id, $contactId, 'holdout') < $campaign->holdout_pct;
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
