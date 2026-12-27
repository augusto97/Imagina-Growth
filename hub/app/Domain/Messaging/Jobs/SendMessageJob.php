<?php

declare(strict_types=1);

namespace App\Domain\Messaging\Jobs;

use App\Domain\Billing\Usage\UsageActivity;
use App\Domain\Campaigns\Actions\HoldCampaign;
use App\Domain\Campaigns\Models\Campaign;
use App\Domain\Consent\Policy\PolicyDecision;
use App\Domain\Consent\Policy\PolicyRequest;
use App\Domain\Consent\Policy\SendPolicy;
use App\Domain\Consent\Support\DeferralLog;
use App\Domain\Contacts\Models\Contact;
use App\Domain\Flows\Support\PurchaseSinceTrigger;
use App\Domain\Flows\Support\RunOver;
use App\Domain\Inbox\Actions\HeldSends;
use App\Domain\Inbox\Realtime\ChatPulse;
use App\Domain\Inbox\Support\ChatOrder;
use App\Domain\Inbox\Support\TeamStepsIn;
use App\Domain\Messaging\Channels\Data\OutgoingMessage;
use App\Domain\Messaging\Channels\DriverRegistry;
use App\Domain\Messaging\Channels\UsesOwnMessageId;
use App\Domain\Messaging\Email\Mailbox\MailCopies;
use App\Domain\Messaging\Email\Mailbox\MailFiles;
use App\Domain\Messaging\Email\Mailbox\MailLetter;
use App\Domain\Messaging\Enums\Channel;
use App\Domain\Messaging\Enums\MessageKind;
use App\Domain\Messaging\Models\ChannelAccount;
use App\Domain\Messaging\Models\Message;
use App\Domain\Messaging\OtherAssistant\OtherAssistantSignals;
use App\Domain\Messaging\Push\ShopperPush;
use App\Domain\Messaging\Sending\HoldMessage;
use App\Domain\Messaging\Sending\OpenChatMessage;
use App\Domain\Messaging\Sending\StopQueuedMessage;
use App\Domain\Messaging\Sending\WebhookProcessor;
use App\Domain\Messaging\Support\AdFreeWindow;
use App\Domain\Messaging\Support\ChannelFault;
use App\Domain\Messaging\Support\ChannelHealth;
use App\Domain\Messaging\Support\MessageEvents;
use App\Domain\Messaging\Support\MetaMarketingLimit;
use App\Domain\Messaging\Support\NumberedOptions;
use App\Domain\Messaging\Support\SecretText;
use App\Domain\Messaging\Support\SendCaps;
use App\Domain\Messaging\Support\SharedContent;
use App\Domain\Messaging\Support\TwilioOptOut;
use App\Domain\Messaging\Support\WhatsAppInteractive;
use App\Domain\Messaging\Support\WhatsAppRestriction;
use App\Domain\Notices\Support\PlatformMail;
use App\Domain\Workspaces\Models\Workspace;
use App\Support\Tenancy\CurrentWorkspace;
use App\Support\Tenancy\SetWorkspaceContext;
use App\Support\Tenancy\WorkspaceAware;
use Carbon\CarbonImmutable;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Support\Facades\Redis;
use Throwable;

/**
 * Envía un mensaje ya aprobado por SendPolicy (cola `messages:{canal}`).
 *
 * 0. Vuelve a preguntar si todavía debe salir (0.75.0): quien se dio de baja, ya compró o cuya campaña se canceló no lo
 *    recibe, y un aviso del navegador vencido se cierra (`StopQueuedMessage`, con el motivo). Con la campaña en pausa el
 *    mensaje espera sin fecha (`campaign_paused`) hasta que se reanude.
 * 1. Revisa otra vez la ventana legal justo antes del proveedor: si la cola se
 *    demoró y ya cerró, el mensaje queda `deferred` hasta la siguiente apertura
 *    (lo vuelve a encolar `igr:messages:requeue`, cada minuto).
 * 2. Lo de un chat sale en orden (0.84.0, `ChatOrder`): si el de antes sigue en la fila, lo espera. Lo que sale solo también espera lo
 *    que una persona mandó y todavía puede deshacer (0.88.0, `HeldSends::ahead`, antes de todo lo demás). Después, los topes de la
 *    cuenta: calentamiento del dominio y topes fijos del WhatsApp no oficial.
 * 3. Límite de velocidad por cuenta (Redis).
 * 4. Pasa a `sending` de forma atómica (un reintento nunca envía dos veces) y
 *    llama al driver. Un error transitorio vuelve a `queued` con espera; uno
 *    definitivo, 5 transitorios o una excepción del driver lo deja `failed` y
 *    devuelve el cupo de frecuencia. Si el proceso muere en medio, el mensaje
 *    queda en `sending` y lo resuelve `igr:messages:stuck` (ResolveStuckMessages).
 *    Con un proveedor que usa el ID del hub (`UsesOwnMessageId`, Infobip, 0.69.9)
 *    el ID queda en `provider_message_id` al pasar a `sending`: si su reporte
 *    llega durante la llamada y ya dejó el mensaje entregado o fallido, la
 *    respuesta del envío no lo pisa.
 *    Ya tomado, su cupo pasa al día en que sale (0.84.0, `waitsForQuota`): si se preparó otro día y hoy la persona ya
 *    recibió otra promoción, espera al siguiente día con cupo. Lo último antes de salir (0.94.0, `OpenChatMessage`): con el
 *    chat abierto, el paso que lo tiene prendido sale como mensaje del chat; si se cerró, como plantilla.
 * 5. Si la falla es de la cuenta y no de la persona (0.77.0, `ChannelFault`), se anota en `ChannelHealth` y el mensaje no se
 *    pierde: espera a que la cuenta vuelva (`HoldMessage`). Con la cuenta con problemas sale uno de prueba cada pocos minutos.
 * 6. Si se envió y el proveedor no contestó (0.78.0, `LostAnswer`), marketing no se repite y lo demás se repite una vez.
 */
final class SendMessageJob implements ShouldQueue, WorkspaceAware
{
    use Dispatchable, InteractsWithQueue, Queueable;

    public const MAX_PROVIDER_ATTEMPTS = 5;

    /** @var list<int> espera tras un error transitorio del proveedor */
    public const BACKOFF = [30, 120, 600, 1800];

    /** Estados que deja un reporte del proveedor llegado durante la llamada (`UsesOwnMessageId`): la respuesta no los pisa. */
    private const SETTLED_BY_REPORT = ['delivered', 'read', 'failed', 'bounced'];

    public int $timeout = 60;

    /** Intentos del worker; explícitos para no depender del supervisor de Horizon (perfil pequeño). */
    public int $tries = 5;

    public function __construct(public string $workspaceIdValue, public string $messageId) {}

    /**
     * La cola del envío (0.10.3): lo que se escribe en el chat (la bandeja y el agente con IA) va por `messages:live`,
     * que los procesos atienden antes que todo lo demás, para que una respuesta no espere detrás de una campaña, de
     * las proyecciones de la ingesta o de una llamada a la IA. Las campañas van por `messages:campaign` (0.75.0), detrás
     * de lo demás: una confirmación de cita o un aviso de pedido no hace fila detrás de 5.000 correos. El resto, por
     * `messages:{canal}`. Un código que alguien está esperando con el chat abierto (0.90.0) también va por `messages:live`.
     */
    public static function queueFor(string $channel, ?string $sourceType, ?MessageKind $kind = null): string
    {
        return match (true) {
            in_array($sourceType, ChatPulse::LIVE_SOURCES, true), $kind === MessageKind::Authentication => 'messages:live',
            $sourceType === 'campaign' => 'messages:campaign',
            default => 'messages:'.$channel,
        };
    }

    public function workspaceId(): string
    {
        return $this->workspaceIdValue;
    }

    /** @return list<object> */
    public function middleware(): array
    {
        return [new SetWorkspaceContext];
    }

    /** Los reintentos por límite de velocidad no cuentan como fallos: se reintenta durante un día. */
    public function retryUntil(): CarbonImmutable
    {
        return CarbonImmutable::now()->addDay();
    }

    /**
     * El trabajo se dio por perdido sin terminar (llevaba más de un día en la cola): el mensaje se cierra como vencido en vez
     * de quedar «en cola» para siempre con su campaña abierta (0.75.0). `failed()` corre sin el middleware del job.
     */
    public function failed(?Throwable $e = null): void
    {
        $workspace = Workspace::query()->find($this->workspaceIdValue);
        if ($workspace === null) {
            return;
        }
        app(CurrentWorkspace::class)->run($workspace, function () use ($workspace): void {
            $message = Message::query()->find($this->messageId);
            if ($message !== null) {
                app(StopQueuedMessage::class)->handle($workspace, $message, PolicyDecision::EXPIRED);
            }
        });
    }

    public function handle(SendPolicy $policy, DriverRegistry $drivers, MessageEvents $events, StopQueuedMessage $stop, ChannelHealth $health, HoldMessage $hold, OpenChatMessage $openChat): void
    {
        $message = Message::query()->find($this->messageId);
        if ($message === null || $message->status !== 'queued') {
            return;
        }
        $workspace = Workspace::query()->findOrFail($message->workspace_id);
        $account = $message->channel_account_id !== null ? ChannelAccount::query()->find($message->channel_account_id)
            // El respaldo por el correo de la plataforma no tiene cuenta guardada (lote 0.4.0, PlatformMail).
            : ($message->provider === PlatformMail::PROVIDER ? PlatformMail::account($workspace) : null);
        $contact = $message->contact_id !== null ? self::person($message->contact_id) : null;
        $payload = $message->payload ?? [];
        $request = new PolicyRequest($workspace, $contact, $message->channel, $message->kind, $message->source_type, $account, null, (bool) ($payload['test'] ?? false), $message->contact_id === null,
            to: is_string($payload['to'] ?? null) ? $payload['to'] : null, flowId: $message->flow_id);

        // Alguien del equipo acaba de escribir en ese chat y todavía lo puede deshacer (0.88.0): lo que sale solo espera a saberlo.
        if (HeldSends::ahead($message)) {
            $this->release(1);

            return;
        }

        // 0. ¿Todavía debe salir? Primero, así quien se dio de baja no queda aplazado otra noche.
        $reason = $this->stopReason($message, $request, $policy);
        if ($reason === PolicyDecision::CAMPAIGN_PAUSED) {
            // Solo si sigue en la fila: si la cancelaron en este instante, su cierre no se pisa.
            Message::query()->whereKey($message->id)->where('status', 'queued')->update(['status' => 'deferred', 'deferred_until' => null, 'policy_reason' => $reason, 'updated_at' => now()]);

            return;
        }
        if ($reason !== null) {
            $stop->handle($workspace, $message, $reason);

            return;
        }

        // Lo que no se guarda en `messages` (0.90.0, `SecretText`): si el código ya venció, no sale (llegaría uno que no sirve).
        $secret = ($payload['secret'] ?? false) === true ? SecretText::open($workspace->id, $message->id) : null;
        if ($secret === null && ($payload['secret'] ?? false) === true) {
            $stop->handle($workspace, $message, PolicyDecision::EXPIRED);

            return;
        }

        // 1. Ventana legal otra vez (una cola lenta no puede sacar marketing a las 19:01, ni recordar un pago: 0.93.0).
        $window = $policy->windowAllows(($payload['reminder'] ?? false) === true ? $request->as(MessageKind::Marketing) : $request);
        if (! $window->allowed()) {
            $message->forceFill(['status' => 'deferred', 'deferred_until' => $window->until, 'policy_reason' => $window->reason])->save();
            if (! $request->isTest) {
                DeferralLog::record($workspace, $window->reason);
            }
            ChatPulse::delivery($message);

            return;
        }
        // Meta está reconectando el número (cambio de celular, 0.75.0): espera en vez de fallar.
        if ($account !== null && $account->isReconnecting() && $account->acceptsSends()) {
            $message->forceFill(['status' => 'deferred', 'policy_reason' => PolicyDecision::CHANNEL_RECONNECTING,
                'deferred_until' => now()->addMinutes((int) config('igr-messaging.meta.reconnect.retry_minutes', 5))])->save();
            ChatPulse::delivery($message);

            return;
        }
        if ($account === null || ! $account->isActive()) {
            if ($account !== null && ($message->campaign_id !== null || $account->isDown()) && $hold->handle($workspace, $message, $account, PolicyDecision::CHANNEL_UNAVAILABLE)) {
                return;
            }
            $this->fail($message, $policy, $request, $events, __('La cuenta del canal ya no está activa.'), 'channel_unavailable');

            return;
        }

        // Meta le prohibió a la cuenta justo esto, o la cuenta tiene un problema y no le toca a este mensaje probar (0.77.0).
        if (WhatsAppRestriction::stops($account, $message)) {
            if (! $hold->handle($workspace, $message, $account, PolicyDecision::CHANNEL_RESTRICTED)) {
                $this->fail($message, $policy, $request, $events, WhatsAppRestriction::message($account, (string) ($workspace->timezone ?: 'America/Bogota')), PolicyDecision::CHANNEL_RESTRICTED);
            }

            return;
        }
        if (! $request->isTest && ! in_array($message->source_type, ChatPulse::LIVE_SOURCES, true)
            && ($until = ChannelHealth::holdUntil($account)) !== null && $hold->handle($workspace, $message, $account, PolicyDecision::CHANNEL_PROBLEM, $until)) {
            return;
        }

        if (MailFiles::gone($payload['files'] ?? null)) {
            $this->fail($message, $policy, $request, $events, __('Un archivo de este correo ya no está: vuelve a adjuntarlo.'), 'file_gone');

            return;
        }

        // El de antes de este chat todavía no sale: se le espera, para que no lleguen en otro orden (0.84.0).
        if (ChatOrder::waits($message)) {
            $this->release(1);

            return;
        }

        // 2. Topes de la cuenta (calentamiento, WhatsApp no oficial). Una respuesta del chat a quien escribió en las
        // últimas 24 h no cuenta para los topes del número no oficial (0.10.3).
        $capped = ! SendCaps::exempt($account, $message);
        $capUntil = $capped ? SendCaps::reserve($account, ! $message->kind->isCommercial()) : null;
        if ($capUntil !== null) {
            $message->forceFill(['status' => 'deferred', 'deferred_until' => $capUntil, 'policy_reason' => 'account_cap'])->save();
            DeferralLog::record($workspace, 'account_cap');
            ChatPulse::delivery($message);

            return;
        }

        // 3. Velocidad por cuenta.
        $driver = $drivers->for($account->provider);
        $rate = max(1, $driver->capabilities()->ratePerSecond);
        $allowed = Redis::connection()->throttle('ws:'.$workspace->id.':send:'.$account->id)->allow($rate)->every(1)->block(0)
            ->then(fn () => true, fn () => false);
        if ($allowed !== true) {
            $this->releaseCap($account, $capped);
            $this->release(1);

            return;
        }

        // 4. Envío, una sola vez. Con el ID del hub como ID del proveedor (Infobip), queda guardado antes de la llamada.
        $ownId = $driver instanceof UsesOwnMessageId;
        $claim = ['status' => 'sending', 'updated_at' => now()] + ($ownId ? ['provider_message_id' => $message->publicId()] : []);
        if (Message::query()->whereKey($message->id)->where('status', 'queued')->update($claim) !== 1) {
            $this->releaseCap($account, $capped);

            return;
        }
        $claimed = array_diff_key($claim, ['updated_at' => true]);
        $message->forceFill($claimed)->syncOriginalAttributes(array_keys($claimed));
        if ($this->waitsForQuota($workspace, $message, $policy, $request)) {
            $this->releaseCap($account, $capped);

            return;
        }
        $openChat->decide($message, $account, $contact);
        $payload = $message->payload ?? [];
        $body = ['html' => $payload['html'] ?? null, 'text' => $payload['text'] ?? null, 'wa' => (array) ($payload['wa']['components'] ?? [])];
        $body = $secret === null ? $body : SecretText::reveal($body, $secret);
        // La respuesta a un correo (0.96.0) sale con la firma y, debajo, el mensaje al que responde.
        $body = isset($payload['mail']) ? [...$body, ...MailLetter::whole($workspace, $payload, $body['html'], $body['text'])] : $body;
        try {
            $result = $driver->send($account, new OutgoingMessage(
                $message->publicId(),
                (string) ($payload['to'] ?? ''),
                $message->kind->isCommercial() && ! ($payload['test'] ?? false),
                isset($payload['subject']) ? (string) $payload['subject'] : null,
                isset($body['html']) ? (string) $body['html'] : null,
                isset($body['text']) ? (string) $body['text'] : null,
                (array) ($payload['headers'] ?? []),
                isset($payload['wa']['name']) ? (string) $payload['wa']['name'] : null,
                isset($payload['wa']['language']) ? (string) $payload['wa']['language'] : null,
                array_values((array) $body['wa']),
                isset($payload['messaging_tag']) ? (string) $payload['messaging_tag'] : null,
                WhatsAppInteractive::valid($payload['interactive'] ?? null) ? (array) $payload['interactive'] : null,
                self::media($payload['media'] ?? null),
                is_string($payload['context_id'] ?? null) && $payload['context_id'] !== '' ? $payload['context_id'] : null,
                SharedContent::location($payload['location'] ?? null),
                is_array($payload['push'] ?? null) ? self::push($payload['push']) : null,
                (int) ($payload['round'] ?? 0),
                NumberedOptions::fromPayload($payload),
                (array) ($payload['mail'] ?? []),
                MailCopies::still($workspace, $payload['cc'] ?? null), // alguien pudo darse de baja mientras esperaba
                array_values((array) ($payload['files'] ?? [])),
            ));
        } catch (Throwable $e) {
            // Una excepción del driver dejaba el mensaje en `sending` para siempre (F9): queda fallido con el motivo.
            report($e);
            $this->releaseCap($account, $capped);
            $this->fail($message, $policy, $request, $events, __('Error inesperado al enviar (:type).', ['type' => class_basename($e)]), 'driver_error');

            return;
        }

        $settled = $ownId ? Message::query()->whereKey($message->id)->value('status') : null;
        if (in_array($settled, self::SETTLED_BY_REPORT, true)) {
            // El reporte del proveedor llegó durante la llamada y ya dejó el mensaje entregado o fallido (WebhookProcessor
            // emitió sus eventos): la respuesta del envío no lo devuelve a `sent` ni a `queued`.
            if (in_array($settled, Message::FINAL, true)) {
                $this->releaseCap($account, $capped);
            } else {
                UsageActivity::touch($workspace->id);
            }

            return;
        }
        if ($result->ok) {
            $message->forceFill(['status' => 'sent', 'provider_message_id' => $result->providerMessageId, 'sent_at' => now(), 'failed_reason' => null, 'error_code' => null])->save();
            if ($secret !== null) {
                SecretText::forget($workspace->id, $message->id);
            }
            $health->worked($account, $message);
            // La primera respuesta a quien llegó de un anuncio abre la ventana gratis de Meta (0.45.0).
            AdFreeWindow::replied($message);
            ChatPulse::delivery($message);
            UsageActivity::touch($workspace->id);
            // Meta lo devolvió después de recibirlo (sin método de pago…) y salió otra vez: ya se contó como enviado (0.77.0).
            if (! ($payload['sent_before'] ?? false)) {
                $events->emit($workspace, $message, 'message.sent');
            }
            // Los estados que el proveedor avisó antes de esta respuesta (0.69.9): se aplican ahora, después de «enviado».
            if ($result->providerMessageId !== null && $result->providerMessageId !== '') {
                app(WebhookProcessor::class)->replayHeld($result->providerMessageId);
            }

            return;
        }
        if ($result->unconfirmed) {
            $this->unconfirmed($message, $policy, $request, $events, (string) $result->error, $result->errorCode);

            return;
        }
        $this->releaseCap($account, $capped);
        if ($result->retryAt !== null) {
            // El proveedor dijo hasta cuándo no recibe (tope diario de calentamiento): se aplaza sin gastar intentos.
            $message->forceFill(['status' => 'deferred', 'deferred_until' => $result->retryAt, 'policy_reason' => 'provider_cap', 'failed_reason' => $result->error, 'error_code' => $result->errorCode])->save();
            ChatPulse::delivery($message);

            return;
        }
        $attempts = (int) ($payload['attempts'] ?? 0) + 1;
        if ($result->retryable && $attempts < self::MAX_PROVIDER_ATTEMPTS) {
            $payload['attempts'] = $attempts;
            $message->forceFill(['status' => 'queued', 'payload' => $payload, 'failed_reason' => $result->error, 'error_code' => $result->errorCode])->save();
            $waits = in_array($message->source_type, ChatPulse::LIVE_SOURCES, true) ? ChatOrder::BACKOFF : self::BACKOFF;
            $this->release($waits[min($attempts - 1, count($waits) - 1)]);

            return;
        }
        $fault = ChannelFault::of($account->provider, $result);
        if ($fault !== null) {
            $health->failed($account, $fault);
            if ($hold->handle($workspace, $message, $account, PolicyDecision::CHANNEL_PROBLEM, error: $result->error, code: $result->errorCode, rejected: true)) {
                return;
            }
        } elseif (app(HoldCampaign::class)->byTemplate($workspace, $message, $result->errorCode)) {
            // La plantilla no sirve para nadie: la campaña queda en pausa y este espera con los demás.
            $message->forceFill(['status' => 'deferred', 'deferred_until' => null, 'policy_reason' => PolicyDecision::CAMPAIGN_PAUSED, 'failed_reason' => $result->error, 'error_code' => $result->errorCode])->save();

            return;
        } elseif ($hold->pausedTemplate($workspace, $message, $account, $result->errorCode, $result->error)) {
            return;
        } elseif ($openChat->backToTemplate($message, $account)) {
            // Como mensaje del chat Meta no lo quiso (0.94.0): sale como plantilla.
            $this->release(1);

            return;
        }
        $this->fail($message, $policy, $request, $events, (string) $result->error, $result->errorCode);
    }

    /**
     * Se envió y el proveedor no contestó (0.78.0): la misma regla de `ResolveStuckMessages`, porque tampoco se sabe si llegó.
     * Marketing no se repite; lo demás, una sola vez en total. El cupo de la persona y el de la cuenta quedan usados por si salió.
     */
    private function unconfirmed(Message $message, SendPolicy $policy, PolicyRequest $request, MessageEvents $events, string $error, ?string $code): void
    {
        $payload = $message->payload ?? [];
        if (! $message->kind->isCommercial() && (int) ($payload['stuck_recoveries'] ?? 0) === 0) {
            $payload['stuck_recoveries'] = 1;
            $message->forceFill(['status' => 'queued', 'payload' => $payload, 'error_code' => $code, 'failed_reason' => $error.' '.__('Se reintenta una vez.')])->save();
            $this->release(self::BACKOFF[0]);

            return;
        }
        $this->fail($message, $policy, $request, $events, $error.' '.__('No se reintenta para no enviarlo dos veces.'), $code, releaseQuota: false);
    }

    /** Por qué este mensaje ya no debe salir (un motivo de PolicyDecision), o null. Las pruebas salen siempre. */
    private function stopReason(Message $message, PolicyRequest $request, SendPolicy $policy): ?string
    {
        if ($request->isTest) {
            return null;
        }
        if ($message->campaign_id !== null) {
            $campaign = Campaign::query()->find($message->campaign_id, ['id', 'workspace_id', 'status', 'send_until']);
            $status = $campaign?->status;
            if ($status === Campaign::CANCELLED) {
                return PolicyDecision::CANCELLED;
            }
            // «Solo hoy» no llega el lunes (0.78.0): también lo que esperaba en la fila.
            if ($campaign?->isLate(now()) === true) {
                return PolicyDecision::TOO_LATE;
            }
            // Detenida por el canal, uno de los que esperan sale de prueba (0.77.0, `HoldCampaign`).
            if ($status === Campaign::PAUSED && ! (($message->payload ?? [])['probe'] ?? false)) {
                return PolicyDecision::CAMPAIGN_PAUSED;
            }
        }
        // La IA lo escribió y, mientras esperaba, alguien del equipo respondió, tomó el chat o la apagó (0.84.0).
        if (TeamStepsIn::whileQueued($message)) {
            return PolicyDecision::TEAM_FIRST;
        }
        // Un aviso del navegador vale lo que dice su `ttl` (un día; el del carrito, 12 horas). Uno más viejo se descarta: así
        // los que se acumularon cuando nadie atendía `messages:push` no llegan de golpe.
        if ($message->channel === Channel::Push) {
            $ttl = max(60, (int) (($message->payload ?? [])['push']['ttl'] ?? ShopperPush::DEFAULT_TTL));
            if (CarbonImmutable::instance($message->queued_at ?? $message->created_at ?? now())->addSeconds($ttl)->isPast()) {
                return PolicyDecision::EXPIRED;
            }
        }
        $blocked = $policy->recheck($request) ?? ((($message->payload ?? [])['reminder'] ?? false) === true ? $policy->recheckReminder($request) : null);
        if ($blocked !== null) {
            return $blocked;
        }

        // El pedido por el que empezó la automatización se canceló o se borró mientras esperaba (0.78.0), la cotización ya tuvo respuesta,
        // venció o la retiraron (0.92.0), o ya pasó lo que no pasaba (0.93.0), sea o no comercial.
        $over = RunOver::silencesMessage($message);
        if ($over !== null) {
            return $over;
        }

        return $request->kind->isCommercial() && PurchaseSinceTrigger::happened($message) ? PolicyDecision::ALREADY_BOUGHT : null;
    }

    /**
     * Una promoción al día, contada el día en que sale (0.84.0, `SendPolicy::onDeparture`). El mensaje ya es de este proceso: si
     * se preparó otro día, su cupo pasa a hoy; si hoy la persona ya recibió otra, vuelve a esperar y el motivo queda a la
     * vista. Devuelve true si no debe salir todavía.
     */
    private function waitsForQuota(Workspace $workspace, Message $message, SendPolicy $policy, PolicyRequest $request): bool
    {
        $quota = $policy->onDeparture($request, $message->quotaAt());
        if ($quota === null) {
            return false;
        }
        if ($quota->allowed()) {
            $message->forceFill(['quota_at' => now()])->save();

            return false;
        }
        $message->forceFill(['status' => 'deferred', 'deferred_until' => $quota->until, 'policy_reason' => $quota->reason])->save();
        DeferralLog::record($workspace, $quota->reason);
        ChatPulse::delivery($message);

        return true;
    }

    /** El contacto del mensaje; si se fusionó mientras esperaba, el que quedó. */
    private static function person(string $id): ?Contact
    {
        $contact = Contact::query()->find($id);
        for ($hops = 0; $contact !== null && is_string($contact->getAttribute('merged_into_id')) && $hops < 5; $hops++) {
            $contact = Contact::query()->find($contact->getAttribute('merged_into_id'));
        }

        return $contact;
    }

    /** Devuelve el cupo del tope solo si este envío lo tomó. */
    private function releaseCap(ChannelAccount $account, bool $capped): void
    {
        if ($capped) {
            SendCaps::release($account);
        }
    }

    private function fail(Message $message, SendPolicy $policy, PolicyRequest $request, MessageEvents $events, string $reason, ?string $code, bool $releaseQuota = true): void
    {
        $message->forceFill(['status' => 'failed', 'failed_reason' => mb_substr($reason, 0, 500), 'error_code' => $code])->save();
        // Otra herramienta tiene el chat en Meta (0.87.0): se anota antes, para que el chat ya lo diga.
        app(OtherAssistantSignals::class)->rejected($message, $code);
        ChatPulse::delivery($message);
        if ($releaseQuota) {
            $policy->release($request, $message->quotaAt());
        }
        $workspace = Workspace::query()->findOrFail($message->workspace_id);
        $events->emit($workspace, $message, 'message.failed', ['reason' => mb_substr($reason, 0, 500), 'error_code' => $code]);
        // El tope de Meta por persona también puede llegar en la respuesta del envío (0.69.9), no solo en el aviso.
        if ($message->channel === Channel::WhatsApp && MetaMarketingLimit::matches($code)) {
            MetaMarketingLimit::record($workspace, $message);
        }
        // Twilio 21610: la persona respondió STOP a ese número; su marketing por SMS queda revocado (0.69.9).
        if (TwilioOptOut::applies($message, $code)) {
            app(TwilioOptOut::class)->apply($workspace, $message);
        }
    }

    /**
     * El aviso del navegador guardado por el despachador (0.57.0).
     *
     * @param  array<mixed>  $push
     * @return array{title: string, body: string, url: string|null, image: string|null, ttl: int, topic: string|null}
     */
    private static function push(array $push): array
    {
        return [
            'title' => (string) ($push['title'] ?? ''),
            'body' => (string) ($push['body'] ?? ''),
            'url' => is_string($push['url'] ?? null) ? $push['url'] : null,
            'image' => is_string($push['image'] ?? null) ? $push['image'] : null,
            'ttl' => (int) ($push['ttl'] ?? 86400),
            'topic' => is_string($push['topic'] ?? null) ? $push['topic'] : null,
        ];
    }

    /**
     * El archivo suelto del mensaje (encabezado de una plantilla compuesta como texto, o un archivo o una nota de voz
     * de la bandeja), o null.
     *
     * @return array{type: string, url: string, filename?: string, voice?: bool}|null
     */
    private static function media(mixed $media): ?array
    {
        if (! is_array($media) || ! is_string($media['type'] ?? null) || ! is_string($media['url'] ?? null) || $media['url'] === '') {
            return null;
        }

        return ['type' => $media['type'], 'url' => $media['url']] + (is_string($media['filename'] ?? null) && $media['filename'] !== '' ? ['filename' => $media['filename']] : [])
            + ($media['type'] === 'audio' && ($media['voice'] ?? false) === true ? ['voice' => true] : []);
    }
}
