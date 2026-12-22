<?php

declare(strict_types=1);

namespace App\Domain\Inbox\Push;

use App\Domain\Inbox\Models\PushSubscription;
use App\Domain\Messaging\Push\PushEndpoint;
use App\Domain\Messaging\Push\PushHttpClient;
use App\Domain\Workspaces\Support\TeamMembership;
use Illuminate\Support\Facades\Log;
use Minishlink\WebPush\Subscription;
use Minishlink\WebPush\WebPush;
use Throwable;

/**
 * Web Push real (`minishlink/web-push`) con las llaves VAPID del hub
 * (`config/services.php` → `webpush`: `IGR_PUSH_VAPID_PUBLIC_KEY`,
 * `IGR_PUSH_VAPID_PRIVATE_KEY`, generadas con `igr:push:vapid`). El cuerpo solo lleva el título y el enlace (sin texto del
 * mensaje ni datos del contacto). Las suscripciones vencidas (404/410) se borran.
 *
 * Como en la tienda (`WebPushDriver`, revisión 2026-12): solo se llama a los servicios de push de los navegadores
 * (`PushEndpoint::allowed`) y con llaves válidas; una suscripción guardada antes con otro host o llaves malas se borra
 * sin llamar. El HTTP va por `PushHttpClient` (`SafeHttp`: DNS revisado, sin redirecciones, tiempos cortos).
 */
final class WebPushNotifier implements PushNotifier
{
    public function __construct(private readonly ?WebPush $client = null) {}

    public function notify(string $workspaceId, string $userId, string $title, string $url, array $actions = []): int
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
        $payload = self::payload($title, $url, $actions);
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
            ]), $payload, ['TTL' => 3600, 'urgency' => 'high']);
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

    /**
     * Lo que va cifrado al navegador: el título, el enlace y hasta dos botones (0.19.0), nunca el texto ni datos del
     * cliente.
     *
     * @param  list<array{action: string, title: string}>  $actions
     */
    public static function payload(string $title, string $url, array $actions = []): string
    {
        $buttons = array_map(fn (array $a) => ['action' => $a['action'], 'title' => mb_substr($a['title'], 0, 24)], array_slice($actions, 0, 2));

        return (string) json_encode(array_filter(['title' => mb_substr($title, 0, 80), 'url' => $url, 'actions' => $buttons]), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    }
}
