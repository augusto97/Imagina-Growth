<?php

declare(strict_types=1);

namespace App\Domain\Messaging\Http\Webhooks;

use App\Domain\Capture\LeadAds\MetaLeadgenWebhook;
use App\Domain\Messaging\Channels\DriverRegistry;
use App\Domain\Messaging\Comments\MetaCommentWebhook;
use App\Domain\Messaging\Sending\WebhookProcessor;
use App\Support\Http\WebhookGuard;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Webhook de la app de Meta: verificación de la suscripción (GET) y eventos
 * firmados con X-Hub-Signature-256 (POST). El campo `object` dice de dónde vienen:
 * `whatsapp_business_account` (Cloud API), `page` (Messenger, y los clientes
 * potenciales de Meta Lead Ads en el campo `leadgen`) o `instagram`
 * (Instagram Direct, Fase 5). Los comentarios (`feed` de la página y `comments` de Instagram, 0.32.0, C12) los mira
 * `MetaCommentWebhook`.
 */
final class MetaWebhookController
{
    public function verify(Request $request): Response
    {
        $token = config('igr-messaging.meta.webhook_verify_token');
        if ($request->query('hub_mode') === 'subscribe' && is_string($token) && $token !== '' && hash_equals($token, (string) $request->query('hub_verify_token'))) {
            return response((string) $request->query('hub_challenge'), 200)->header('Content-Type', 'text/plain');
        }

        return response('', 403);
    }

    public function handle(Request $request, DriverRegistry $drivers, WebhookProcessor $processor, MetaLeadgenWebhook $leadgen, MetaCommentWebhook $comments): Response
    {
        if (! self::validSignature($request)) {
            return WebhookGuard::reject($request, 'meta', 403); // cuenta por red; los avisos firmados no pasan por aquí
        }
        // Meta Lead Ads: los cambios `leadgen` de una página llegan por aquí con el resto del objeto `page`.
        $leadgen->handle($request->all());
        // Comentarios con una palabra de las reglas (0.32.0, C12): se encola el mensaje privado.
        $comments->handle($request->all());
        $provider = match ($request->input('object')) {
            'page' => 'meta_messenger',
            'instagram' => 'meta_instagram',
            default => 'meta_cloud',
        };
        $processor->apply($drivers->for($provider)->handleWebhook($request, null), [$provider]);

        return response('EVENT_RECEIVED', 200);
    }

    public static function validSignature(Request $request): bool
    {
        $secret = config('igr-messaging.meta.app_secret');
        $header = (string) $request->header('X-Hub-Signature-256');
        if (! is_string($secret) || $secret === '' || ! str_starts_with($header, 'sha256=')) {
            return false;
        }

        return hash_equals('sha256='.hash_hmac('sha256', $request->getContent(), $secret), $header);
    }
}
