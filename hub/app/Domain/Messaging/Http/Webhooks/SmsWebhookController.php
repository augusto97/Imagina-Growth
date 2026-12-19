<?php

declare(strict_types=1);

namespace App\Domain\Messaging\Http\Webhooks;

use App\Domain\Messaging\Channels\DriverRegistry;
use App\Domain\Messaging\Channels\Drivers\BulkGateSmsDriver;
use App\Domain\Messaging\Channels\Drivers\InfobipSmsDriver;
use App\Domain\Messaging\Models\ChannelAccount;
use App\Domain\Messaging\Sending\WebhookProcessor;
use App\Domain\Messaging\Support\WebhookSeen;
use App\Domain\Messaging\Support\WebhookUrlToken;
use App\Support\Http\WebhookGuard;
use App\Support\Ids\PrefixedId;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Reportes de entrega y SMS entrantes de Infobip (`POST /webhooks/infobip/{cuenta}/{token}`) y de BulkGate
 * (`GET|POST /webhooks/bulkgate/{cuenta}/{token}`), 0.58.0. Ninguno de los dos firma lo que manda: vale el token de la
 * URL (`WebhookUrlToken`, aleatorio y rotable por cuenta desde la 0.67.0). Un token malo responde 401 y cuenta por red
 * (`WebhookGuard`); con el token bueno, una cuenta desconectada, de otro proveedor o borrada (con la URL derivada de
 * antes) responde 410. Responde rápido: lo pesado va a las colas por los eventos del dominio.
 *
 * Al regenerar la URL de Infobip, el token anterior sigue sirviendo 48 horas solo para los reportes de entrega de los SMS
 * ya enviados, que llevan la URL vieja (0.69.9, `WebhookUrlToken::validPrevious`).
 *
 * Tope por cuenta **después** de revisar el token (`igr-hooks.per_minute.sms`, 1.800 por minuto): no por IP, porque los
 * avisos de todos los clientes de un proveedor salen de las mismas IP, y la basura con un token malo no gasta el cupo de
 * la cuenta. Holgado: un envío grande trae un reporte por mensaje y los dos proveedores reintentan lo que no recibe 2xx.
 */
final class SmsWebhookController
{
    public const HOOK = 'sms';

    public function __construct(private readonly DriverRegistry $drivers, private readonly WebhookProcessor $processor) {}

    public function infobip(Request $request, string $account, string $token): Response
    {
        return $this->handle($request, InfobipSmsDriver::PROVIDER, $account, $token);
    }

    public function bulkgate(Request $request, string $account, string $token): Response
    {
        return $this->handle($request, BulkGateSmsDriver::PROVIDER, $account, $token);
    }

    private function handle(Request $request, string $provider, string $publicId, string $token): Response
    {
        $id = PrefixedId::decode(ChannelAccount::ID_PREFIX, $publicId);
        $model = $id !== null && strlen($token) === WebhookUrlToken::LENGTH ? ChannelAccount::withoutWorkspaceScope()->find($id) : null;
        $valid = $model !== null ? WebhookUrlToken::valid($model, $token) : ($id !== null && WebhookUrlToken::validId((string) $id, $token));
        // El token de antes de «Regenerar la URL» sirve 48 horas para los reportes de Infobip de lo ya enviado (0.69.9).
        $previous = ! $valid && $model !== null && $provider === InfobipSmsDriver::PROVIDER && $model->provider === $provider
            && WebhookUrlToken::validPrevious($model, $token);
        if (! $valid && ! $previous) {
            return WebhookGuard::reject($request, self::HOOK, 401);
        }
        if ($model === null || $model->provider !== $provider || $model->status === 'disconnected') {
            return response('', 410);
        }
        if (($limited = WebhookGuard::overAccount($request, self::HOOK, (string) $model->id)) !== null) {
            return $limited;
        }
        $batch = $this->drivers->for($provider)->handleWebhook($request, $model);
        if ($previous) {
            // Con la URL vieja solo entran reportes de entrega: un entrante o una baja tienen que llegar por la nueva.
            $batch->inbound = [];
            $batch->optOuts = [];
        }
        // La tarjeta deja de decir «falta configurar el aviso» con el primero que llega: en BulkGate, cualquiera (también
        // la prueba del portal al guardar la URL); en Infobip, un entrante, porque los reportes llegan sin configurar nada.
        if ($provider === BulkGateSmsDriver::PROVIDER || $batch->inbound !== []) {
            WebhookSeen::mark($model);
        }
        $this->processor->apply($batch, [$provider], $model);

        return response('', 200);
    }
}
