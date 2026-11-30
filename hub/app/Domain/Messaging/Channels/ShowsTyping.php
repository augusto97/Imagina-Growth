<?php

declare(strict_types=1);

namespace App\Domain\Messaging\Channels;

use App\Domain\Messaging\Models\ChannelAccount;

/**
 * Un proveedor que puede mostrar «escribiendo…» mientras se prepara la respuesta (0.6.0). Hoy, WhatsApp oficial
 * (Cloud API): marca leído el mensaje de la persona y muestra el indicador hasta 25 s o hasta que llega la respuesta.
 * Es un gesto, no un envío: si falla, no pasa nada.
 */
interface ShowsTyping
{
    /** @param string $providerMessageId el ID del mensaje de la persona en el proveedor (wamid…) */
    public function typing(ChannelAccount $account, string $providerMessageId): void;
}
