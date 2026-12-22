<?php

declare(strict_types=1);

namespace App\Domain\Inbox\Push;

use App\Domain\Inbox\Models\PushSubscription;
use App\Domain\Messaging\Push\PushEndpoint;
use App\Domain\Messaging\Push\PushHttpClient;
use App\Domain\Workspaces\Models\Workspace;
use App\Domain\Workspaces\Support\TeamMembership;
use Illuminate\Support\Facades\Log;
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
 */
final class WebPushNotifier implements PushNotifier
{
    public function __construct(private readonly ?WebPush $client = null) {}

    public function notify(string $workspaceId, string $userId, PushMessage $message): int
    {
        if (! TeamMembership::has($workspaceId, $userId)) {
            return 0; // salió del equipo (0.75.0)
        }
        $subs = PushSubscription::withoutWorkspaceScope()->where('workspace_id', $workspaceId)->where('user_id', $userId)->get();
        if ($subs->isEmpty()) {
            return 0;
        }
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
        foreach ($push->flush() as $report) {
            $sub = $byEndpoint[$report->getEndpoint()] ?? null;
            if ($report->isSuccess()) {
                $sent++;
                $sub?->forceFill(['last_used_at' => now()])->save();
            } elseif ($report->isSubscriptionExpired()) {
                $sub?->delete();
            }
        }

        return $sent;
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
