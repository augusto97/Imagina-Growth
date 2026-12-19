<?php

declare(strict_types=1);

namespace App\Domain\Messaging\Http\Webhooks;

use App\Domain\Messaging\Channels\DriverRegistry;
use App\Domain\Messaging\Channels\Drivers\TwilioSmsDriver;
use App\Domain\Messaging\Models\ChannelAccount;
use App\Domain\Messaging\Sending\WebhookProcessor;
use App\Domain\Messaging\Support\WebhookSeen;
use App\Support\Http\WebhookGuard;
use App\Support\Ids\PrefixedId;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Estados y SMS entrantes de Twilio, verificados con X-Twilio-Signature. Los estados llegan solos (`StatusCallback`); los
 * entrantes, si el cliente pegó esta URL en su número de Twilio (0.69.9, «A message comes in»).
 */
final class TwilioWebhookController
{
    public function __invoke(Request $request, string $account, DriverRegistry $drivers, WebhookProcessor $processor): Response
    {
        $id = PrefixedId::decode(ChannelAccount::ID_PREFIX, $account);
        $model = $id !== null ? ChannelAccount::withoutWorkspaceScope()->where('provider', 'twilio')->find($id) : null;
        $token = $model?->credential('auth_token');
        if ($model === null || $token === null || ! TwilioSmsDriver::validSignature($request, $token)) {
            return WebhookGuard::reject($request, 'twilio', 403);
        }
        if (($limited = WebhookGuard::overAccount($request, 'twilio', (string) $model->id)) !== null) {
            return $limited;
        }
        $batch = $drivers->for(TwilioSmsDriver::PROVIDER)->handleWebhook($request, $model);
        // La tarjeta deja de decir que falta pegar la URL con el primer entrante (0.69.9): los estados llegan sin pegarla.
        if ($batch->inbound !== []) {
            WebhookSeen::mark($model);
        }
        $processor->apply($batch, [TwilioSmsDriver::PROVIDER], $model);

        return response('<?xml version="1.0" encoding="UTF-8"?><Response/>', 200)->header('Content-Type', 'text/xml');
    }
}
