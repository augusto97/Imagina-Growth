<?php

declare(strict_types=1);

namespace App\Domain\Messaging\Channels;

use App\Domain\Messaging\Models\ChannelAccount;
use App\Domain\Messaging\Models\Message;

/**
 * Un proveedor que puede mostrar «escribiendo…» mientras se prepara la respuesta (0.6.0): WhatsApp oficial, el chat de la web y,
 * desde la 0.80.0, Messenger e Instagram. Es un gesto, no un envío: si falla, no pasa nada.
 */
interface ShowsTyping
{
    /**
     * @param  Message  $inbound  lo último que escribió la persona
     * @param  bool  $seen  si el negocio deja ver que leyó el mensaje (0.80.0, `ReadReceipts`)
     */
    public function typing(ChannelAccount $account, Message $inbound, bool $seen = true): void;
}
