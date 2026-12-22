<?php

declare(strict_types=1);

namespace App\Domain\Messaging\Console;

use App\Domain\Messaging\Actions\RecoverInboundWithoutChat;
use App\Domain\Workspaces\Models\Workspace;
use Illuminate\Console\Command;
use Throwable;

/** Cada hora: los mensajes que entraron y quedaron sin chat aparecen en la bandeja (0.75.0; ver RecoverInboundWithoutChat). */
final class RecoverInboundCommand extends Command
{
    protected $signature = 'igr:messages:recover-inbound';

    protected $description = 'Une a su chat los mensajes entrantes que se guardaron sin conversación';

    public function handle(RecoverInboundWithoutChat $recover): int
    {
        $found = 0;
        Workspace::query()->chunkById(100, function ($workspaces) use ($recover, &$found): void {
            foreach ($workspaces as $workspace) {
                try {
                    $found += $recover->handle($workspace);
                } catch (Throwable $e) {
                    report($e); // un negocio con problemas no deja a los demás sin sus mensajes
                }
            }
        });
        $this->line("Mensajes unidos a su chat: {$found}");

        return self::SUCCESS;
    }
}
