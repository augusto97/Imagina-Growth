<?php

declare(strict_types=1);

namespace App\Domain\Messaging\Calls\Console;

use App\Domain\Messaging\Calls\Actions\SyncCallingSettings;
use App\Domain\Messaging\Calls\Support\CallingAccount;
use App\Domain\Messaging\Models\ChannelAccount;
use App\Domain\Workspaces\Models\Workspace;
use App\Support\Console\KeepGoing;
use App\Support\Tenancy\CurrentWorkspace;
use Illuminate\Console\Command;

/**
 * Corre los festivos del horario de llamadas (0.35.0): Meta guarda hasta 20 días especiales y rechaza los pasados, así
 * que cada semana se vuelve a mandar el horario de los números con llamadas si cambió (el siguiente festivo entra a la
 * lista). Solo con el interruptor de la plataforma encendido.
 */
final class SyncCallHoursCommand extends Command
{
    protected $signature = 'igr:calls:sync-hours';

    protected $description = 'Vuelve a mandar a Meta el horario de llamadas de WhatsApp con los próximos festivos';

    public function handle(SyncCallingSettings $sync, CurrentWorkspace $current): int
    {
        if (! CallingAccount::platformOn()) {
            $this->line('Las llamadas de WhatsApp están apagadas en la plataforma.');

            return self::SUCCESS;
        }
        $ids = ChannelAccount::withoutWorkspaceScope()->where('provider', 'meta_cloud')->where('status', 'active')->distinct()->pluck('workspace_id');
        $sent = 0;
        KeepGoing::each('calls.sync_hours', $ids, function (string $id) use ($current, $sync, &$sent): void {
            $workspace = Workspace::query()->find($id);
            $sent += $workspace === null ? 0 : (int) $current->run($workspace, fn () => $sync->resync($workspace));
        }, fn (string $id): array => ['workspace' => $id]);
        $this->info("Horarios enviados: {$sent}");

        return self::SUCCESS;
    }
}
