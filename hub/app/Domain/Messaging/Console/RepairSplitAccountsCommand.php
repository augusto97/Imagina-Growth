<?php

declare(strict_types=1);

namespace App\Domain\Messaging\Console;

use App\Domain\Messaging\Actions\JoinSplitAccounts;
use App\Domain\Messaging\Models\ChannelAccount;
use App\Domain\Messaging\Models\ChannelAccountMerge;
use App\Domain\Workspaces\Models\Workspace;
use App\Support\Ids\PrefixedId;
use App\Support\Tenancy\CurrentWorkspace;
use Illuminate\Console\Command;
use Throwable;

/**
 * Los números y las páginas que quedaron en dos cuentas por desconectarlos y volverlos a conectar antes de la 0.77.0
 * (`JoinSplitAccounts`). El programador lo corre cada hora, por tandas, hasta terminar: después de actualizar nadie tiene que
 * hacer nada, y repetirlo no cambia nada. `--undo=cha_…` devuelve a la cuenta vieja lo que se le había unido.
 */
final class RepairSplitAccountsCommand extends Command
{
    protected $signature = 'igr:channels:repair-splits {--limit=2000 : Chats por vuelta} {--undo= : ID de la cuenta que desapareció (cha_…)}';

    protected $description = 'Une el historial de un número o una página que quedó en dos cuentas al volver a conectarlo';

    public function handle(JoinSplitAccounts $join, CurrentWorkspace $current): int
    {
        if (is_string($this->option('undo')) && $this->option('undo') !== '') {
            return $this->undo($join, $current, $this->option('undo'));
        }
        $left = max(1, (int) $this->option('limit'));
        $joined = 0;
        $chats = 0;
        $failed = 0;
        $split = ChannelAccount::withoutWorkspaceScope()->from('channel_accounts as a')->where('a.status', 'disconnected')->whereIn('a.provider', JoinSplitAccounts::PROVIDERS)
            ->whereExists(fn ($q) => $q->selectRaw('1')->from('channel_accounts as b')->whereColumn('b.workspace_id', 'a.workspace_id')->whereColumn('b.provider', 'a.provider')->whereColumn('b.id', '<>', 'a.id'))
            ->orderBy('a.id')->get(['a.id', 'a.workspace_id']);
        foreach ($split as $row) {
            if ($left <= 0) {
                break;
            }
            $workspace = Workspace::query()->find($row->workspace_id);
            if ($workspace === null) {
                continue;
            }
            try {
                $done = $current->run($workspace, function () use ($join, $row, $left): ?int {
                    $old = ChannelAccount::query()->find($row->id);
                    $kept = $old !== null ? JoinSplitAccounts::keeper($old) : null;

                    return $old === null || $kept === null ? null : $join->handle($old, $kept, $left);
                });
                if ($done !== null) {
                    $joined++;
                    $chats += $done;
                    $left -= $done;
                }
            } catch (Throwable $e) {
                // Una que falla no detiene a las demás: se reporta y se intenta en la próxima vuelta.
                report($e);
                $failed++;
            }
        }
        $this->line("Cuentas unidas: {$joined}; chats que pasaron: {$chats}; con error: {$failed}");

        return self::SUCCESS;
    }

    private function undo(JoinSplitAccounts $join, CurrentWorkspace $current, string $account): int
    {
        $id = PrefixedId::decode(ChannelAccount::ID_PREFIX, $account);
        $batch = $id !== null ? ChannelAccountMerge::withoutWorkspaceScope()->where('dropped_id', $id)->whereNull('reverted_at')->first() : null;
        $workspace = $batch !== null ? Workspace::query()->find($batch->workspace_id) : null;
        $done = $batch !== null && $workspace !== null && $current->run($workspace, function () use ($join, $batch): bool {
            $kept = ChannelAccount::query()->find($batch->kept_id);

            return $kept !== null && $join->undo($kept, $batch->dropped_id);
        });
        $this->line($done ? 'Listo: lo de esa cuenta volvió a su lugar.' : 'No hay nada que deshacer con esa cuenta.');

        return $done ? self::SUCCESS : self::FAILURE;
    }
}
