<?php

declare(strict_types=1);

namespace App\Domain\Messaging\Channels;

use App\Domain\Contacts\Models\Contact;
use App\Domain\Messaging\Models\ChannelAccount;
use App\Domain\Messaging\Support\ChatBlock;

/** Un proveedor que deja bloquear a una persona para que no vuelva a escribir (0.80.0): WhatsApp oficial, Messenger e Instagram. */
interface BlocksPeople
{
    /** @return ChatBlock::PROVIDER|ChatBlock::WINDOW|ChatBlock::FAILED */
    public function block(ChannelAccount $account, Contact $contact): string;

    /** Devuelve si quedó desbloqueada en el proveedor. */
    public function unblock(ChannelAccount $account, Contact $contact): bool;
}
