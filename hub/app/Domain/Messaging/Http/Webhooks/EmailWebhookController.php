<?php

declare(strict_types=1);

namespace App\Domain\Messaging\Http\Webhooks;

use App\Domain\Messaging\Channels\DriverRegistry;
use App\Domain\Messaging\Channels\VerifiesWebhooks;
use App\Domain\Messaging\Email\WebhookReplay;
use App\Domain\Messaging\Models\ChannelAccount;
use App\Domain\Messaging\Sending\WebhookProcessor;
use App\Support\Http\WebhookGuard;
use App\Support\Ids\PrefixedId;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;
use Throwable;

/**
 * Avisos del correo por API (0.58.0): `POST /webhooks/email/{proveedor}/{cuenta}` para Brevo, Mailgun, Postmark,
 * Resend y SendGrid (la ruta solo acepta esos cinco). Cada driver verifica su firma o su credencial sobre el cuerpo
 * crudo (`VerifiesWebhooks`); los estados se aplican solo a los mensajes de esa cuenta (`WebhookProcessor`).
 *
 * - 410 si la cuenta no existe, es de otro proveedor o se desconectó: el proveedor deja de insistir (Mailgun para con
 *   406 [verificar] si también con 410).
 * - 401 si la firma no sirve, está vencida o la entrega ya llegó.
 * - 429 si la cuenta pasó su tope por minuto, y 500 si aplicar el aviso falla: en los dos casos la entrega se suelta
 *   (`WebhookReplay::release`) para que el reintento del proveedor con el mismo cuerpo no se tome por una repetición.
 * - 200 vacío en lo demás: los clics del proveedor se ignoran (los cuenta el hub con sus enlaces).
 */
final class EmailWebhookController
{
    public function __invoke(Request $request, string $provider, string $account, DriverRegistry $drivers, WebhookProcessor $processor): Response
    {
        $id = PrefixedId::decode(ChannelAccount::ID_PREFIX, $account);
        $model = $id !== null ? ChannelAccount::withoutWorkspaceScope()->where('provider', $provider)->find($id) : null;
        if ($model === null || $model->status === 'disconnected') {
            return response('', 410);
        }
        $driver = $drivers->for($provider);
        if (! $driver instanceof VerifiesWebhooks || ! $driver->verifyWebhook($request, $model)) {
            return WebhookGuard::reject($request, 'email', 401);
        }
        if (($limited = WebhookGuard::overAccount($request, 'email', (string) $model->id)) !== null) {
            WebhookReplay::release($request);

            return $limited;
        }
        try {
            $processor->apply($driver->handleWebhook($request, $model), [$provider], $model);
        } catch (Throwable $e) {
            WebhookReplay::release($request);

            throw $e;
        }

        return response('', 200);
    }
}
