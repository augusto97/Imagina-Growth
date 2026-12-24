<?php

declare(strict_types=1);

namespace App\Domain\Inbox\Push;

use App\Domain\Inbox\Jobs\ResendPush;
use App\Domain\Inbox\Models\PushSubscription;
use App\Domain\Messaging\Models\Conversation;
use App\Domain\Messaging\Push\PushEndpoint;
use App\Domain\Messaging\Push\PushHttpClient;
use App\Domain\Workspaces\Models\Workspace;
use App\Domain\Workspaces\Support\TeamMembership;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Minishlink\WebPush\Subscription;
use Minishlink\WebPush\WebPush;
use Throwable;

/**
 * Web Push real (`minishlink/web-push`) con las llaves VAPID del hub
 * (`config/services.php` → `webpush`: `IGR_PUSH_VAPID_PUBLIC_KEY`,
 * `IGR_PUSH_VAPID_PRIVATE_KEY`, generadas con `igr:push:vapid`). El contenido (`PushMessage`) va cifrado de extremo a extremo
 * con las llaves de cada navegador (`aes128gcm`, RFC 8291): ni Google, ni Apple, ni Mozilla pueden leerlo, y aquí no se
 * registra. Las suscripciones vencidas (404/410) se borran.
 *
 * Como en la tienda (`WebPushDriver`, revisión 2026-12): solo se llama a los servicios de push de los navegadores
 * (`PushEndpoint::allowed`) y con llaves válidas; una suscripción guardada antes con otro host o llaves malas se borra
 * sin llamar. El HTTP va por `PushHttpClient` (`SafeHttp`: DNS revisado, sin redirecciones, tiempos cortos).
 *
 * **Si el servicio falla un momento (0.84.0)** —429, 5xx o sin red— el aviso se repite en ese navegador a los 15 segundos, al
 * minuto y a los 5 (`ResendPush`), o cuando el servicio diga. Lo que no se pudo entregar queda en el registro con el servicio y
 * el código, sin la dirección ni lo que decía.
 */
final class WebPushNotifier implements PushNotifier
{
    /** Más que todos los intentos juntos: para saber si después salió otro aviso con la misma etiqueta. */
    private const REMEMBER_SECONDS = 3600;

    public function __construct(private readonly ?WebPush $client = null) {}

    public function notify(string $workspaceId, string $userId, PushMessage $message, ?string $only = null): int
    {
        if (! TeamMembership::has($workspaceId, $userId)) {
            return 0; // salió del equipo (0.75.0)
        }
        $subs = PushSubscription::withoutWorkspaceScope()->where('workspace_id', $workspaceId)->where('user_id', $userId)
            ->when($only !== null, fn ($q) => $q->where('endpoint_hash', $only))->get();
        if ($subs->isEmpty()) {
            return 0;
        }
        $mark = Str::random(12);
        if ($message->tag !== null) {
            Cache::put(self::lastKey($workspaceId, $userId, $message->tag), $mark, self::REMEMBER_SECONDS);
        }

        return $this->deliver($workspaceId, $userId, $message, $subs, $mark, 0);
    }

    /**
     * Otra vez, solo en los navegadores que faltan (`ResendPush`). No sale si después ya le llegó otro del mismo chat, cita o lead,
     * si el chat ya se leyó o si la persona salió del equipo.
     *
     * @param  list<string>  $subscriptions
     */
    public function resend(string $workspaceId, string $userId, PushMessage $message, array $subscriptions, string $mark, int $attempt): int
    {
        if (! TeamMembership::has($workspaceId, $userId)
            || ($message->tag !== null && Cache::get(self::lastKey($workspaceId, $userId, $message->tag), $mark) !== $mark)
            || ($message->unread !== null && ! Conversation::query()->whereKey($message->unread)->where('unread_count', '>', 0)->exists())) {
            return 0;
        }
        $subs = PushSubscription::withoutWorkspaceScope()->where('workspace_id', $workspaceId)->where('user_id', $userId)->whereKey($subscriptions)->get();

        return $subs->isEmpty() ? 0 : $this->deliver($workspaceId, $userId, $message, $subs, $mark, $attempt);
    }

    /** @param  Collection<int, PushSubscription>  $subs */
    private function deliver(string $workspaceId, string $userId, PushMessage $message, Collection $subs, string $mark, int $attempt): int
    {
        try {
            $push = $this->client ?? self::client();
        } catch (Throwable $e) {
            Log::warning('igr.push.misconfigured', ['error' => class_basename($e)]);

            return 0;
        }
        $payload = $message->payload();
        // Quien atiende varios negocios en este navegador necesita saber de cuál es cada aviso (0.78.0).
        $shared = PushSubscription::withoutWorkspaceScope()->where('user_id', $userId)->where('workspace_id', '!=', $workspaceId)
            ->whereIn('endpoint_hash', $subs->pluck('endpoint_hash'))->pluck('endpoint_hash')->all();
        $named = $shared !== [] ? $message->payload((string) Workspace::query()->whereKey($workspaceId)->value('name')) : $payload;
        $byEndpoint = [];
        foreach ($subs as $sub) {
            $keys = (array) $sub->keys;
            if (! PushEndpoint::allowed($sub->endpoint) || ! PushEndpoint::validKey($keys['p256dh'] ?? null, PushEndpoint::P256DH_BYTES)
                || ! PushEndpoint::validKey($keys['auth'] ?? null, PushEndpoint::AUTH_BYTES)) {
                // Nunca se llama a otro host (SSRF): se borra y la persona vuelve a activar los avisos. Sin el endpoint en el log.
                Log::warning('igr.push.endpoint_refused', ['subscription' => $sub->publicId()]);
                $sub->delete();

                continue;
            }
            $byEndpoint[$sub->endpoint] = $sub;
            $push->queueNotification(Subscription::create([
                'endpoint' => $sub->endpoint,
                'publicKey' => (string) ($keys['p256dh'] ?? ''),
                'authToken' => (string) ($keys['auth'] ?? ''),
                'contentEncoding' => 'aes128gcm', // RFC 8291: la que usan los navegadores actuales
            ]), in_array($sub->endpoint_hash, $shared, true) ? $named : $payload, ['TTL' => 3600, 'urgency' => 'high']);
        }
        if ($byEndpoint === []) {
            return 0;
        }
        $sent = 0;
        $again = [];
        $wait = ResendPush::WAITS[$attempt] ?? null;
        foreach ($push->flush() as $report) {
            $sub = $byEndpoint[$report->getEndpoint()] ?? null;
            if ($report->isSuccess()) {
                $sent++;
                $sub?->forceFill(['last_used_at' => now()])->save();

                continue;
            }
            if ($report->isSubscriptionExpired()) {
                $sub?->delete();

                continue;
            }
            $status = $report->getResponse()?->getStatusCode();
            // Sin respuesta (red), 429 y 5xx se arreglan solos; un 400 o un 403, no.
            if ($wait !== null && $sub !== null && ($status === null || $status === 429 || $status >= 500)) {
                $again[] = $sub->id;
                $asked = (int) $report->getResponse()?->getHeaderLine('Retry-After');
                $wait = max($wait, min($asked, ResendPush::MAX_WAIT));

                continue;
            }
            Log::warning('igr.push.failed', ['service' => (string) parse_url($report->getEndpoint(), PHP_URL_HOST), 'status' => $status, 'tries' => $attempt + 1]);
        }
        if ($again !== []) {
            ResendPush::dispatch($workspaceId, $userId, $again, $message->toArray(), $mark, $attempt + 1)->delay(now()->addSeconds((int) $wait));
        }

        return $sent;
    }

    private static function lastKey(string $workspaceId, string $userId, string $tag): string
    {
        return 'ws:'.$workspaceId.':push-last:'.$userId.':'.sha1($tag);
    }

    public static function configured(): bool
    {
        return (string) config('services.webpush.public_key') !== '' && (string) config('services.webpush.private_key') !== '';
    }

    private static function client(): WebPush
    {
        return new WebPush(['VAPID' => [
            'subject' => (string) config('services.webpush.subject', 'mailto:soporte@imagina.cloud'),
            'publicKey' => (string) config('services.webpush.public_key'),
            'privateKey' => (string) config('services.webpush.private_key'),
        ]], ['TTL' => 3600], new PushHttpClient, logger: app('log')->channel());
    }
}
