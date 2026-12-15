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
use App\Support\Ids\PrefixedId;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Reportes de entrega y SMS entrantes de Infobip (`POST /webhooks/infobip/{cuenta}/{token}`) y de BulkGate
 * (`GET|POST /webhooks/bulkgate/{cuenta}/{token}`), 0.58.0. Ninguno de los dos firma lo que manda: vale el token de la
 * URL (`WebhookUrlToken`), que se revisa antes de buscar la cuenta (un token malo no dice si la cuenta existe) → 401.
 * Una cuenta borrada o desconectada responde 410. Responde rápido: lo pesado va a las colas por los eventos del dominio.
 */
final class SmsWebhookController
{
    /**
     * El límite de peticiones de las dos rutas (`AppServiceProvider`): por cuenta de la URL y no por IP, porque los
     * avisos de todos los clientes de un proveedor salen de las mismas IP. Holgado: un envío grande trae un reporte por
     * mensaje (10 por segundo son 600 por minuto) y los dos proveedores reintentan lo que no recibe un 2xx.
     */
    public const LIMITER = 'sms-webhooks';

    public const PER_MINUTE = 1800;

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
        if ($id === null || ! WebhookUrlToken::validId((string) $id, $token)) {
            return response('', 401);
        }
        $model = ChannelAccount::withoutWorkspaceScope()->where('provider', $provider)->find($id);
        if ($model === null || $model->status === 'disconnected') {
            return response('', 410);
        }
        $batch = $this->drivers->for($provider)->handleWebhook($request, $model);
        // La tarjeta deja de decir «falta configurar el aviso» con el primero que llega: en BulkGate, cualquiera (también
        // la prueba del portal al guardar la URL); en Infobip, un entrante, porque los reportes llegan sin configurar nada.
        if ($provider === BulkGateSmsDriver::PROVIDER || $batch->inbound !== []) {
            WebhookSeen::mark($model);
        }
        $this->processor->apply($batch, [$provider], $model);

        return response('', 200);
    }
}
