<?php

declare(strict_types=1);

namespace App\Domain\Inbox\Console;

use App\Domain\Messaging\Inbound\UnfinishedInbound;
use Illuminate\Console\Command;

/** Cada 5 minutos: termina los mensajes que se guardaron y se cortaron antes de quedar en la bandeja (0.84.0, `UnfinishedInbound`). */
final class InboxFinishInboundCommand extends Command
{
    protected $signature = 'igr:inbox:finish-inbound';

    protected $description = 'Termina los mensajes entrantes que se guardaron y no alcanzaron a quedar en la bandeja';

    public function handle(UnfinishedInbound $unfinished): int
    {
        $this->line(__('Mensajes terminados: :count', ['count' => $unfinished->finish()]));

        return self::SUCCESS;
    }
}
