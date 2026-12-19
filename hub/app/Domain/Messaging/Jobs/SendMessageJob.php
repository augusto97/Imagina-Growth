<?php

declare(strict_types=1);

namespace App\Domain\Messaging\Jobs;

use App\Domain\Billing\Usage\UsageActivity;
use App\Domain\Consent\Policy\PolicyRequest;
use App\Domain\Consent\Policy\SendPolicy;
use App\Domain\Consent\Support\DeferralLog;
use App\Domain\Contacts\Models\Contact;
use App\Domain\Inbox\Realtime\ChatPulse;
use App\Domain\Messaging\Channels\Data\OutgoingMessage;
use App\Domain\Messaging\Channels\DriverRegistry;
use App\Domain\Messaging\Channels\UsesOwnMessageId;
use App\Domain\Messaging\Enums\Channel;
use App\Domain\Messaging\Models\ChannelAccount;
use App\Domain\Messaging\Models\Message;
use App\Domain\Messaging\Sending\WebhookProcessor;
use App\Domain\Messaging\Support\AdFreeWindow;
use App\Domain\Messaging\Support\MessageEvents;
use App\Domain\Messaging\Support\MetaMarketingLimit;
use App\Domain\Messaging\Support\SendCaps;
use App\Domain\Messaging\Support\SharedContent;
use App\Domain\Messaging\Support\TwilioOptOut;
use App\Domain\Messaging\Support\WhatsAppInteractive;
use App\Domain\Notices\Support\PlatformMail;
use App\Domain\Workspaces\Models\Workspace;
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
 * 1. Revisa otra vez la ventana legal justo antes del proveedor: si la cola se
 *    demoró y ya cerró, el mensaje queda `deferred` hasta la siguiente apertura
 *    (lo vuelve a encolar `igr:messages:requeue`, cada minuto).
 * 2. Topes de la cuenta: calentamiento del dominio y topes fijos del WhatsApp no oficial.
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
     * las proyecciones de la ingesta o de una llamada a la IA. El resto, por `messages:{canal}`.
     */
    public static function queueFor(string $channel, ?string $sourceType): string
    {
        return in_array($sourceType, ChatPulse::LIVE_SOURCES, true) ? 'messages:live' : 'messages:'.$channel;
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

    public function handle(SendPolicy $policy, DriverRegistry $drivers, MessageEvents $events): void
    {
        $message = Message::query()->find($this->messageId);
        if ($message === null || $message->status !== 'queued') {
            return;
        }
        $workspace = Workspace::query()->findOrFail($message->workspace_id);
        $account = $message->channel_account_id !== null ? ChannelAccount::query()->find($message->channel_account_id)
            // El respaldo por el correo de la plataforma no tiene cuenta guardada (lote 0.4.0, PlatformMail).
            : ($message->provider === PlatformMail::PROVIDER ? PlatformMail::account($workspace) : null);
        $contact = $message->contact_id !== null ? Contact::query()->find($message->contact_id) : null;
        $payload = $message->payload ?? [];
        $request = new PolicyRequest($workspace, $contact, $message->channel, $message->kind, $message->source_type, $account, null, (bool) ($payload['test'] ?? false), $contact === null,
            to: is_string($payload['to'] ?? null) ? $payload['to'] : null);

        // 1. Ventana legal otra vez (una cola lenta no puede sacar marketing a las 19:01).
        $window = $policy->windowAllows($request);
        if (! $window->allowed()) {
            $message->forceFill(['status' => 'deferred', 'deferred_until' => $window->until, 'policy_reason' => $window->reason])->save();
            if (! $request->isTest) {
                DeferralLog::record($workspace, $window->reason);
            }
            ChatPulse::delivery($message);

            return;
        }
        if ($account === null || ! $account->isActive()) {
            $this->fail($message, $policy, $request, $events, __('La cuenta del canal ya no está activa.'), 'channel_unavailable');

            return;
        }

        // 2. Topes de la cuenta (calentamiento, WhatsApp no oficial). Una respuesta del chat a quien escribió en las
        // últimas 24 h no cuenta para los topes del número no oficial (0.10.3).
        $capped = ! SendCaps::exempt($account, $message);
        $capUntil = $capped ? SendCaps::reserve($account) : null;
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
        try {
            $result = $driver->send($account, new OutgoingMessage(
                $message->publicId(),
                (string) ($payload['to'] ?? ''),
                $message->kind->isCommercial() && ! ($payload['test'] ?? false),
                isset($payload['subject']) ? (string) $payload['subject'] : null,
                isset($payload['html']) ? (string) $payload['html'] : null,
                isset($payload['text']) ? (string) $payload['text'] : null,
                (array) ($payload['headers'] ?? []),
                isset($payload['wa']['name']) ? (string) $payload['wa']['name'] : null,
                isset($payload['wa']['language']) ? (string) $payload['wa']['language'] : null,
                array_values((array) ($payload['wa']['components'] ?? [])),
                isset($payload['messaging_tag']) ? (string) $payload['messaging_tag'] : null,
                WhatsAppInteractive::valid($payload['interactive'] ?? null) ? (array) $payload['interactive'] : null,
                self::media($payload['media'] ?? null),
                is_string($payload['context_id'] ?? null) && $payload['context_id'] !== '' ? $payload['context_id'] : null,
                SharedContent::location($payload['location'] ?? null),
                is_array($payload['push'] ?? null) ? self::push($payload['push']) : null,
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
            $message->forceFill(['status' => 'sent', 'provider_message_id' => $result->providerMessageId, 'sent_at' => now()])->save();
            // La primera respuesta a quien llegó de un anuncio abre la ventana gratis de Meta (0.45.0).
            AdFreeWindow::replied($message);
            ChatPulse::delivery($message);
            UsageActivity::touch($workspace->id);
            $events->emit($workspace, $message, 'message.sent');
            // Los estados que el proveedor avisó antes de esta respuesta (0.69.9): se aplican ahora, después de «enviado».
            if ($result->providerMessageId !== null && $result->providerMessageId !== '') {
                app(WebhookProcessor::class)->replayHeld($result->providerMessageId);
            }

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
            $this->release(self::BACKOFF[min($attempts - 1, count(self::BACKOFF) - 1)]);

            return;
        }
        $this->fail($message, $policy, $request, $events, (string) $result->error, $result->errorCode);
    }

    /** Devuelve el cupo del tope solo si este envío lo tomó. */
    private function releaseCap(ChannelAccount $account, bool $capped): void
    {
        if ($capped) {
            SendCaps::release($account);
        }
    }

    private function fail(Message $message, SendPolicy $policy, PolicyRequest $request, MessageEvents $events, string $reason, ?string $code): void
    {
        $message->forceFill(['status' => 'failed', 'failed_reason' => mb_substr($reason, 0, 500), 'error_code' => $code])->save();
        ChatPulse::delivery($message);
        $policy->release($request, CarbonImmutable::instance($message->queued_at ?? now()));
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
