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
 * La página de empresa de LinkedIn (0.66.0, `Channel::LinkedIn`): una cuenta por página elegida en la conexión de
 * LinkedIn (`Comments\Support\LinkedInPageAccount`), solo para traer sus comentarios a «Comentarios» y contestarlos en
 * público (`Comments\Support\LinkedInComments`). LinkedIn no deja escribirle por privado a quien comenta: este driver no
 * manda mensajes y no aparece en Ajustes → Canales.
 */
final class LinkedInPageDriver implements ChannelDriver
{
    public const PROVIDER = 'linkedin_page';

    public function send(ChannelAccount $account, OutgoingMessage $message): SendResult
    {
        return SendResult::failed('LinkedIn no deja enviar mensajes a quien comenta.', 'not_supported');
    }

    public function handleWebhook(Request $request, ?ChannelAccount $account): WebhookBatch
    {
        return new WebhookBatch;
    }

    public function syncTemplates(ChannelAccount $account): int
    {
        return 0;
    }

    public function estimateCost(ChannelAccount $account, string $country, MessageKind $kind): ?float
    {
        return null;
    }

    public function capabilities(): ChannelCapabilities
    {
        return new ChannelCapabilities(
            official: true, marketing: false, templates: false, freeText: false, buttons: false, lists: false,
            templateButtons: false, templateMediaHeader: false, media: [], location: false, contactCard: false,
            reactions: false, window24h: false, maxText: 1250, ratePerSecond: 1,
        );
    }
}
