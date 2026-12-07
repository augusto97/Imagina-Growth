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
use Illuminate\Http\Request;

/**
 * WhatsApp de la demo (`igr:seed-demo --validacion`, docs/validacion-clientes.md §5): no llama a nadie. Enviar es dar
 * el mensaje por enviado, así quien prueba la bandeja responde un chat sin un número conectado y sin que salga nada
 * hacia las personas inventadas de la demo. En producción no envía ni finge: falla siempre, como la demo misma.
 */
final class DemoDriver implements ChannelDriver
{
    public const PROVIDER = 'demo';

    public function send(ChannelAccount $account, OutgoingMessage $message): SendResult
    {
        if (app()->isProduction()) {
            return SendResult::failed('La cuenta de demostración no envía en producción.', 'demo_only');
        }

        return SendResult::sent('demo:out:'.$message->messageId);
    }

    public function handleWebhook(Request $request, ?ChannelAccount $account): WebhookBatch
    {
        return new WebhookBatch;
    }

    public function syncTemplates(ChannelAccount $account): int
    {
        return 0;
    }

    public function estimateCost(ChannelAccount $account, string $country, MessageKind $kind): float
    {
        return 0.0;
    }

    /** Como un WhatsApp oficial que solo manda texto: la bandeja se ve igual que con un número de verdad. */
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
            media: [],
            location: false,
            contactCard: false,
            reactions: false,
            window24h: true,
            maxText: 4096,
            ratePerSecond: 50,
        );
    }
}
