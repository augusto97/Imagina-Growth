<?php

declare(strict_types=1);

namespace App\Domain\Messaging\Http\Webhooks;

use App\Domain\Messaging\Channels\DriverRegistry;
use App\Domain\Messaging\Channels\VerifiesWebhooks;
use App\Domain\Messaging\Models\ChannelAccount;
use App\Domain\Messaging\Sending\WebhookProcessor;
use App\Support\Http\WebhookGuard;
use App\Support\Ids\PrefixedId;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Avisos del correo por API (0.58.0): `POST /webhooks/email/{proveedor}/{cuenta}` para Brevo, Mailgun, Postmark,
 * Resend y SendGrid (la ruta solo acepta esos cinco). Cada driver verifica su firma o su credencial sobre el cuerpo
 * crudo (`VerifiesWebhooks`); los estados se aplican solo a los mensajes de esa cuenta (`WebhookProcessor`).
 *
 * - 410 si la cuenta no existe, es de otro proveedor o se desconectó: el proveedor deja de insistir (Mailgun para con
 *   406 [verificar] si también con 410).
 * - 401 si la firma no sirve, está vencida o la entrega ya llegó.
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
            return $limited;
        }
        $processor->apply($driver->handleWebhook($request, $model), [$provider], $model);

        return response('', 200);
    }
}
