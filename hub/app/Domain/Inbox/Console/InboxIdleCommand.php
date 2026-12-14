<?php

declare(strict_types=1);

namespace App\Domain\Inbox\Console;

use App\Domain\Inbox\Actions\CloseIdleChats;
use App\Domain\Inbox\Support\ServiceLevel;
use App\Domain\Workspaces\Models\Workspace;
use App\Support\Tenancy\CurrentWorkspace;
use Illuminate\Console\Command;
use Throwable;

/**
 * Cierre por inactividad (0.47.0, `CloseIdleChats`): cada 10 minutos, en los espacios que lo prendieron, manda «¿Sigues
 * ahí?» y cierra los chats que el cliente dejó de contestar.
 */
final class InboxIdleCommand extends Command
{
    protected $signature = 'igr:inbox:idle {--limit=500}';

    protected $description = 'Recuerda y cierra los chats de la bandeja en los que el cliente dejó de responder';

    public function handle(CurrentWorkspace $current, CloseIdleChats $close): int
    {
        $limit = max(1, (int) $this->option('limit'));
        $reminded = 0;
        $closed = 0;
        // Los ajustes viven en el JSON del espacio: primero los que lo mencionan, después la regla decide.
        $workspaces = Workspace::query()->where('settings', 'like', '%"idle"%')->get();
        foreach ($workspaces as $workspace) {
            if (! ServiceLevel::of($workspace)['idle']['enabled']) {
                continue;
            }
            $counts = ['reminded' => 0, 'closed' => 0];
            try {
                $current->run($workspace, function () use ($close, $workspace, $limit, &$counts): void {
                    $counts = $close->handle($workspace, $limit);
                });
                $reminded += $counts['reminded'];
                $closed += $counts['closed'];
            } catch (Throwable $e) {
                report($e);
            }
        }
        $this->info(__(':reminded recordatorios y :closed chats cerrados por inactividad.', ['reminded' => $reminded, 'closed' => $closed]));

        return self::SUCCESS;
    }
}
