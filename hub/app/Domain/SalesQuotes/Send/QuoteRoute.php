<?php

declare(strict_types=1);

namespace App\Domain\SalesQuotes\Send;

use App\Domain\Messaging\Enums\Channel;
use App\Domain\Messaging\Models\ChannelAccount;
use App\Domain\Messaging\Models\Conversation;
use App\Domain\Templates\Models\Template;

/** Un camino por el que hoy se le puede mandar una cotización a esa persona (0.92.0, `QuoteMessenger::routes`). */
final readonly class QuoteRoute
{
    /**
     * @param  'chat'|'whatsapp'|'template'|'email'  $via  `chat`: un chat abierto; `whatsapp`: un número no oficial con el que todavía no ha conversado;
     *                                                     `template`: la plantilla aprobada; `email`: su correo
     * @param  Conversation|null  $chat  donde queda el mensaje; sin él, al mandarlo se abre uno
     */
    public function __construct(public string $via, public ChannelAccount $account, public ?Conversation $chat = null, public ?Template $template = null) {}

    /** Lo que manda el panel al elegirlo: si ya no es el mismo camino, no sale por otro sin avisar. */
    public function key(): string
    {
        return $this->via === 'email' ? 'email' : $this->via.':'.($this->chat ?? $this->account)->publicId();
    }

    public function channel(): Channel
    {
        return $this->account->channel;
    }
}
