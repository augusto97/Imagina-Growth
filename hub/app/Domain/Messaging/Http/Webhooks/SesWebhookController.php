<?php

declare(strict_types=1);

namespace App\Domain\Messaging\Http\Webhooks;

use App\Domain\Messaging\Channels\DriverRegistry;
use App\Domain\Messaging\Sending\WebhookProcessor;
use App\Domain\Messaging\Support\SnsMessageVerifier;
use App\Support\Http\WebhookGuard;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Http;
use Symfony\Component\HttpFoundation\Response;

/**
 * Eventos de SES por Amazon SNS (entregas, rebotes, quejas, aperturas). Se
 * verifica la firma de SNS; la confirmación de la suscripción se acepta sola.
 *
 * 403 si la firma, el tema o la hora no sirven; 503 (con `Retry-After`) si el certificado de AWS no se pudo descargar
 * ahora: SNS reintenta los 5xx y da por perdido todo lo demás, y un rebote o una queja no se puede perder.
 */
final class SesWebhookController
{
    private const RETRY_AFTER = 60;

    public function __invoke(Request $request, SnsMessageVerifier $verifier, DriverRegistry $drivers, WebhookProcessor $processor): Response
    {
        $message = json_decode($request->getContent(), true);
        $check = is_array($message) ? $verifier->check($message) : SnsMessageVerifier::INVALID;
        if ($check === SnsMessageVerifier::UNAVAILABLE) {
            return response('', 503)->header('Retry-After', (string) self::RETRY_AFTER);
        }
        if (! is_array($message) || $check !== SnsMessageVerifier::VALID) {
            return WebhookGuard::reject($request, 'ses', 403);
        }
        $type = (string) ($message['Type'] ?? '');
        if ($type === 'SubscriptionConfirmation') {
            $url = (string) ($message['SubscribeURL'] ?? '');
            if (preg_match('#^https://sns\.[a-z0-9-]+\.amazonaws\.com(\.cn)?/#', $url) === 1) {
                Http::timeout(10)->get($url);
            }

            return response('', 200);
        }
        if ($type === 'Notification') {
            $processor->apply($drivers->for('ses')->handleWebhook($request, null), ['ses']);
        }

        return response('', 200);
    }
}
