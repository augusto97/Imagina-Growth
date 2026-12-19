<?php

declare(strict_types=1);

namespace App\Domain\Messaging\Http\Webhooks;

use App\Domain\Messaging\Channels\DriverRegistry;
use App\Domain\Messaging\Models\ChannelAccount;
use App\Domain\Messaging\Sending\WebhookProcessor;
use App\Support\Http\WebhookGuard;
use App\Support\Ids\PrefixedId;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Mensajes entrantes de Zender (API anterior), verificados con el secreto del webhook que genera Zender y el dueño pega
 * en la tarjeta del canal (`ChannelController::zenderWebhook`): Zender lo manda en el campo `secret` de cada aviso. Sin
 * secreto pegado, todo aviso se rechaza.
 */
final class ZenderWebhookController
{
    public function __invoke(Request $request, string $account, DriverRegistry $drivers, WebhookProcessor $processor): Response
    {
        $id = PrefixedId::decode(ChannelAccount::ID_PREFIX, $account);
        $model = $id !== null ? ChannelAccount::withoutWorkspaceScope()->where('provider', 'zender')->find($id) : null;
        $secret = $model?->credential('webhook_secret');
        if ($model === null || $secret === null || ! hash_equals($secret, (string) $request->input('secret'))) {
            return WebhookGuard::reject($request, 'zender', 403);
        }
        if (($limited = WebhookGuard::overAccount($request, 'zender', (string) $model->id)) !== null) {
            return $limited;
        }
        $processor->apply($drivers->for('zender')->handleWebhook($request, $model), ['zender'], $model);

        return response('', 200);
    }
}
