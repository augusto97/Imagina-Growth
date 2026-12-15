<?php

declare(strict_types=1);

namespace App\Domain\Messaging\Channels\Drivers;

use App\Domain\Messaging\Channels\ChannelCapabilities;
use App\Domain\Messaging\Channels\ChannelDriver;
use App\Domain\Messaging\Channels\Data\OutgoingMessage;
use App\Domain\Messaging\Channels\Data\SendResult;
use App\Domain\Messaging\Channels\Data\WebhookBatch;
use App\Domain\Messaging\Enums\MessageKind;
use App\Domain\Messaging\Models\ChannelAccount;
use App\Domain\Messaging\Push\PushEndpoint;
use App\Domain\Messaging\Push\PushHttpClient;
use App\Domain\Messaging\Push\PushPayload;
use App\Domain\Messaging\Push\PushToken;
use App\Domain\Messaging\Push\ShopperPush;
use App\Domain\Messaging\Push\ShopperPushAccounts;
use App\Domain\Sites\Models\Site;
use App\Domain\Workspaces\Models\Workspace;
use App\Domain\Workspaces\Support\BrandKit;
use Carbon\CarbonImmutable;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Minishlink\WebPush\Subscription;
use Minishlink\WebPush\WebPush;
use Psr\Http\Client\ClientInterface;
use Psr\Http\Message\ResponseInterface;
use Throwable;

/**
 * Avisos del navegador a compradores (0.57.0, modulos.md M07): Web Push (RFC 8030/8291/8292) con
 * `minishlink/web-push`, las llaves VAPID **del sitio** (`ShopperPushAccounts`) y la carga cifrada en `aes128gcm`.
 * `to` es el ID público de la suscripción (`sps_…`), que se busca siempre con el `workspace_id` de la cuenta.
 *
 * - El endpoint se revisa otra vez contra `PushEndpoint::HOSTS` (solo https) antes de llamar: nunca se llama a otro
 *   host (SSRF). El HTTP va por `PushHttpClient` (`SafeHttp`, sin redirecciones).
 * - `TTL` de `push.ttl` (86.400 por defecto; el carrito 43.200), `Urgency: normal` y `Topic` (`cart-…`, `watch-…`): un
 *   aviso nuevo del mismo tema reemplaza al anterior que el navegador no había mostrado.
 * - 2xx → enviado (`Location` o un ULID); 404/410 → suscripción `expired` y `push_expired`; 429 → `SendResult::later`
 *   (`Retry-After` o una hora, sin gastar intentos) y `config.rate_limited_at`; 413 → `push_too_large`; otros 4xx →
 *   `push_rejected`; 5xx o la red → fallo reintentable (el reintento normal del job, `SendMessageJob::BACKOFF`).
 */
final class WebPushDriver implements ChannelDriver
{
    public const PROVIDER = 'web_push';

    /** Espera cuando el servicio de push responde 429 sin `Retry-After`, y el máximo que se respeta. */
    public const RATE_LIMIT_WAIT = 3600;

    public const RATE_LIMIT_MAX_WAIT = 86400;

    public function __construct(private readonly ?ClientInterface $http = null) {}

    public function send(ChannelAccount $account, OutgoingMessage $message): SendResult
    {
        $sub = ShopperPush::find((string) $account->workspace_id, $message->to);
        if ($sub === null || ! $sub->isActive() || $sub->site_id !== $account->external_id) {
            return SendResult::failed(__('La suscripción del navegador ya no está activa.'), 'push_gone');
        }
        if (! PushEndpoint::allowed($sub->endpoint)) {
            return SendResult::failed(__('El servicio de avisos del navegador no está permitido.'), 'push_rejected');
        }
        $vapid = ShopperPushAccounts::vapid($account);
        $site = Site::query()->withoutGlobalScopes()->where('workspace_id', $account->workspace_id)->whereKey($sub->site_id)->first();
        if ($vapid === null || $site === null) {
            return SendResult::failed(__('Los avisos del navegador de este sitio no están listos.'), 'channel_unavailable');
        }
        $push = $message->push ?? [];
        $workspace = Workspace::query()->find($account->workspace_id);
        $payload = PushPayload::build([
            'title' => $push['title'] ?? '',
            'body' => $push['body'] ?? (string) $message->text,
            'url' => $push['url'] ?? null,
            'image' => $push['image'] ?? null,
            'topic' => $push['topic'] ?? null,
        ], $workspace !== null ? (BrandKit::logoUrl($workspace) ?: null) : null, PushToken::offUrl($site, $sub->publicId()));
        $keys = (array) $sub->keys;
        $options = ['TTL' => max(0, min(2419200, (int) ($push['ttl'] ?? ShopperPush::DEFAULT_TTL))), 'urgency' => 'normal']
            + (($topic = PushPayload::topic($push['topic'] ?? null)) !== null ? ['topic' => $topic] : []);

        try {
            // Con el log (como la bandeja): un aviso de la librería (sin GMP o BCMath) no corta el envío.
            $client = new WebPush(['VAPID' => $vapid], ['TTL' => ShopperPush::DEFAULT_TTL], $this->http ?? new PushHttpClient, logger: Log::channel());
            $report = $client->sendOneNotification(Subscription::create([
                'endpoint' => $sub->endpoint,
                'publicKey' => (string) ($keys['p256dh'] ?? ''),
                'authToken' => (string) ($keys['auth'] ?? ''),
                'contentEncoding' => 'aes128gcm',
            ]), $payload, $options);
        } catch (Throwable $e) {
            // Nunca se registra la llave privada ni el endpoint: solo el tipo de error.
            Log::warning('igr.push.send_error', ['account' => $account->id, 'error' => class_basename($e)]);

            return SendResult::failed(__('No se pudo preparar el aviso del navegador.'), 'push_error');
        }

        $response = $report->getResponse();
        $status = $response?->getStatusCode();
        if ($report->isSuccess()) {
            $sub->forceFill(['last_sent_at' => now(), 'failures' => 0])->save();
            $location = $response?->getHeaderLine('Location') ?? '';

            return SendResult::sent($location !== '' ? mb_substr($location, 0, 191) : 'push:'.strtoupper((string) Str::ulid()));
        }
        if ($status === null || $status >= 500) {
            return SendResult::failed(__('El servicio de avisos del navegador no respondió.'), 'push_unavailable', retryable: true);
        }
        if ($status === 404 || $status === 410) {
            ShopperPush::expire($sub);

            return SendResult::failed(__('El navegador ya no acepta avisos de esta tienda.'), 'push_expired');
        }
        if ($status === 429) {
            ShopperPushAccounts::markRateLimited($account);

            return SendResult::later(CarbonImmutable::now()->addSeconds(self::retryAfter($response)), __('El navegador frenó los avisos por un tiempo.'), 'push_rate_limited');
        }
        $sub->forceFill(['failures' => $sub->failures + 1])->save();
        if ($status === 413) {
            return SendResult::failed(__('El aviso es demasiado grande.'), 'push_too_large');
        }

        return SendResult::failed(__('El servicio de avisos del navegador rechazó el aviso (:status).', ['status' => $status]), 'push_rejected');
    }

    public function handleWebhook(Request $request, ?ChannelAccount $account): WebhookBatch
    {
        return new WebhookBatch;
    }

    public function syncTemplates(ChannelAccount $account): int
    {
        return 0;
    }

    /** Los avisos del navegador no le cuestan nada al negocio. */
    public function estimateCost(ChannelAccount $account, string $country, MessageKind $kind): float
    {
        return 0.0;
    }

    public function capabilities(): ChannelCapabilities
    {
        return new ChannelCapabilities(
            official: true,
            marketing: true,
            templates: false,
            freeText: true,
            buttons: false,
            lists: false,
            templateButtons: false,
            templateMediaHeader: false,
            media: ['image'],
            location: false,
            contactCard: false,
            reactions: false,
            window24h: false,
            maxText: PushPayload::BODY_MAX,
            ratePerSecond: 50,
        );
    }

    /** Segundos de `Retry-After` (número o fecha HTTP) entre un minuto y un día; sin él, una hora. */
    private static function retryAfter(?ResponseInterface $response): int
    {
        $value = trim((string) $response?->getHeaderLine('Retry-After'));
        $seconds = null;
        if ($value !== '' && ctype_digit($value)) {
            $seconds = (int) $value;
        } elseif ($value !== '' && ($at = strtotime($value)) !== false) {
            $seconds = $at - time();
        }

        return $seconds === null ? self::RATE_LIMIT_WAIT : max(60, min(self::RATE_LIMIT_MAX_WAIT, $seconds));
    }
}
