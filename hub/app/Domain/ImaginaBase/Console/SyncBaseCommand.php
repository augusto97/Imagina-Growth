<?php

declare(strict_types=1);

namespace App\Domain\ImaginaBase\Console;

use App\Domain\ImaginaBase\Actions\PushToBase;
use App\Domain\ImaginaBase\Jobs\SyncToBase;
use App\Domain\ImaginaBase\Models\BaseConnection;
use App\Domain\ImaginaBase\Models\BaseSync;
use App\Domain\Workspaces\Models\Workspace;
use App\Support\Console\KeepGoing;
use App\Support\Tenancy\CurrentWorkspace;
use Illuminate\Console\Command;

/**
 * `igr:base:sync` (0.64.0): una vuelta del envío a Imagina Base por cada sincronización encendida de una conexión
 * activa y sin pausa (cada minuto). `--full` vuelve a empezar desde el principio (solo va lo que cambió, por las
 * huellas): así un cambio que no tocó `updated_at` (una relación que llegó después, un campo propio) termina en Base. Se
 * corre una vez al día a las 04:17.
 */
final class SyncBaseCommand extends Command
{
    protected $signature = 'igr:base:sync {--full : Vuelve a revisar todos los registros} {--workspace=* : Solo estos espacios de trabajo (ws_…)} {--sync : En este proceso, sin la cola}';

    protected $description = 'Envía a Imagina Base lo que cambió en los clientes, leads y pedidos sincronizados.';

    public function handle(PushToBase $push, CurrentWorkspace $current): int
    {
        $only = array_values(array_filter(array_map(fn ($id) => Workspace::findByPublicId((string) $id)?->id, (array) $this->option('workspace'))));
        $active = BaseConnection::withoutWorkspaceScope()->where('status', 'active')->when($only !== [], fn ($q) => $q->whereIn('workspace_id', $only))->pluck('id');
        $count = 0;
        foreach ($active->chunk(200) as $chunk) {
            $syncs = BaseSync::withoutWorkspaceScope()->whereIn('connection_id', $chunk->all())->where('enabled', true)
                ->where(fn ($q) => $q->whereNull('paused_until')->orWhere('paused_until', '<=', now()))->get();
            // Una sincronización que falla no detiene las demás (0.84.0).
            KeepGoing::each('base.sync', $syncs, function (BaseSync $sync) use ($push, $current, &$count): void {
                if ($this->option('full')) {
                    $sync->forceFill(['cursor_at' => null, 'cursor_id' => null])->save();
                }
                if ($this->option('sync')) {
                    $workspace = Workspace::query()->find($sync->workspace_id);
                    if ($workspace !== null) {
                        $current->run($workspace, fn () => $push->handle($sync));
                    }
                } else {
                    SyncToBase::dispatch($sync->id, $sync->workspace_id);
                }
                $count++;
            }, fn (BaseSync $sync): array => ['workspace' => $sync->workspace_id, 'sync' => $sync->id]);
        }
        $this->info(trans_choice('{0} Nada que sincronizar.|{1} Una sincronización en marcha.|[2,*] :count sincronizaciones en marcha.', $count, ['count' => $count]));

        return self::SUCCESS;
    }
}
