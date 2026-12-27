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
 * Una dirección que recibe correos (0.96.0, docs/diseno/correo-que-entra.md §2). No envía: el despachador cambia la cuenta por el correo del
 * negocio antes de llegar aquí (`Email\Mailbox\MailReply`). Sus capacidades son las de escribir en ese chat.
 */
final class MailboxDriver implements ChannelDriver
{
    /** Lo que cabe en un mensaje. Un correo no tiene tope, pero uno más largo que esto no lo escribió nadie. */
    public const MAX_TEXT = 20000;

    public function send(ChannelAccount $account, OutgoingMessage $message): SendResult
    {
        return SendResult::failed(__('Esta dirección solo recibe correos. Las respuestas salen por el correo del negocio.'), 'receive_only', false);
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

    public function capabilities(): ChannelCapabilities
    {
        return new ChannelCapabilities(
            official: true,
            marketing: false,
            templates: false,
            freeText: true,
            buttons: false,
            lists: false,
            templateButtons: false,
            templateMediaHeader: false,
            media: ['image', 'document', 'video', 'audio'],
            location: false,
            contactCard: false,
            reactions: false,
            window24h: false,
            maxText: self::MAX_TEXT,
            ratePerSecond: 5,
        );
    }
}
