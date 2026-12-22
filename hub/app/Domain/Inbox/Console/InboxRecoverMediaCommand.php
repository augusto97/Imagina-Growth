<?php

declare(strict_types=1);

namespace App\Domain\Inbox\Console;

use App\Domain\Inbox\Actions\RecoverMissingMedia;
use App\Domain\Workspaces\Models\Workspace;
use App\Support\Tenancy\CurrentWorkspace;
use Illuminate\Console\Command;
use Throwable;

/** Cada hora: los archivos de los chats que nunca se bajaron (0.79.0, `RecoverMissingMedia`). */
final class InboxRecoverMediaCommand extends Command
{
    protected $signature = 'igr:inbox:recover-media';

    protected $description = 'Vuelve a pedir las fotos, audios y documentos de los chats que nunca se bajaron';

    public function handle(CurrentWorkspace $current, RecoverMissingMedia $recover): int
    {
        $found = 0;
        Workspace::query()->chunkById(100, function ($workspaces) use ($current, $recover, &$found): void {
            foreach ($workspaces as $workspace) {
                try {
                    $current->run($workspace, function () use ($recover, $workspace, &$found): void {
                        $found += $recover->handle($workspace->id);
                    });
                } catch (Throwable $e) {
                    report($e); // un negocio con problemas no deja a los demás sin sus archivos
                }
            }
        });
        $this->line(__('Archivos pedidos otra vez: :count', ['count' => $found]));

        return self::SUCCESS;
    }
}
