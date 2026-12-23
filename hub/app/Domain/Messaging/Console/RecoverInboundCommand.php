<?php

declare(strict_types=1);

namespace App\Domain\Messaging\Console;

use App\Domain\Messaging\Actions\RecoverInboundWithoutChat;
use App\Domain\Messaging\Inbound\UnfinishedInbound;
use App\Domain\Workspaces\Models\Workspace;
use Illuminate\Console\Command;
use Throwable;

/** Cada hora: los mensajes que entraron y quedaron sin chat (0.75.0; `RecoverInboundWithoutChat`) o sin que su chat se enterara (0.84.0; `UnfinishedInbound`). */
final class RecoverInboundCommand extends Command
{
    protected $signature = 'igr:messages:recover-inbound';

    protected $description = 'Une a su chat los mensajes entrantes que se guardaron sin conversación';

    public function handle(RecoverInboundWithoutChat $recover, UnfinishedInbound $unfinished): int
    {
        $found = 0;
        $shown = 0;
        Workspace::query()->chunkById(100, function ($workspaces) use ($recover, $unfinished, &$found, &$shown): void {
            foreach ($workspaces as $workspace) {
                try {
                    $found += $recover->handle($workspace);
                    $shown += $unfinished->uncounted($workspace);
                } catch (Throwable $e) {
                    report($e); // un negocio con problemas no deja a los demás sin sus mensajes
                }
            }
        });
        $this->line("Mensajes unidos a su chat: {$found} · chats que no se veían: {$shown}");

        return self::SUCCESS;
    }
}
