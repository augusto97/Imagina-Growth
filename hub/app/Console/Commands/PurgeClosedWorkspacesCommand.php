<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Domain\Workspaces\Actions\PurgeClosedWorkspace;
use App\Domain\Workspaces\Models\Workspace;
use App\Domain\Workspaces\Support\WorkspaceClosure;
use App\Support\Pii\Pii;
use Illuminate\Console\Command;
use Throwable;

/**
 * Borra por completo los negocios cerrados hace 60 días (0.34.0, revisión de módulos A14; cumplimiento.md §10). Corre
 * cada noche (routes/console.php). Uno que falla no detiene a los demás y se reintenta la noche siguiente.
 */
final class PurgeClosedWorkspacesCommand extends Command
{
    protected $signature = 'igr:workspaces:purge-closed {--dry-run : Solo dice cuáles borraría}';

    protected $description = 'Borra los datos de los negocios cerrados cuyo plazo de 60 días ya pasó';

    public function handle(PurgeClosedWorkspace $purge): int
    {
        $due = Workspace::query()->where('status', WorkspaceClosure::STATUS)->whereNotNull('purge_at')->where('purge_at', '<=', now())->get();
        if ($this->option('dry-run')) {
            $this->line(json_encode(['due' => $due->map(fn (Workspace $w) => $w->publicId())->all()], JSON_THROW_ON_ERROR));

            return self::SUCCESS;
        }
        $failed = 0;
        foreach ($due as $workspace) {
            try {
                $result = $purge->handle($workspace);
                $this->line($workspace->publicId().': '.($result['rows'] ?? 0));
            } catch (Throwable $e) {
                $failed++;
                report($e);
                $this->error($workspace->publicId().': '.Pii::error($e));
            }
        }

        return $failed === 0 ? self::SUCCESS : self::FAILURE;
    }
}
