<?php

declare(strict_types=1);

namespace App\Domain\Messaging\Channels;

use App\Domain\Messaging\Models\ChannelAccount;
use App\Domain\Messaging\Models\Message;

/**
 * Un proveedor que le puede mostrar a la persona que ya leyeron su mensaje (0.80.0): WhatsApp oficial (las dos marcas azules),
 * Messenger e Instagram. Marcar el último marca también los anteriores.
 */
interface ShowsSeen
{
    public function seen(ChannelAccount $account, Message $inbound): void;
}
