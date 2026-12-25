<?php

declare(strict_types=1);

namespace App\Domain\Sites\Console;

use App\Domain\Sites\Jobs\ReviewWebLineJob;
use App\Domain\Sites\Models\WebInstall;
use Illuminate\Console\Command;

/**
 * Una vez al día por web, mira si el código sigue puesto (0.95.0, `ReviewWebLine`). Corre cada diez minutos y toma las que ya les toca, cada una a su hora
 * (`WebInstall::nextCheck`): así no se abren todas a la vez. La siguiente se fija antes de mandar el trabajo: otra vuelta no la repite.
 */
final class ReviewWebLinesCommand extends Command
{
    private const BATCH = 100;

    protected $signature = 'igr:sites:web-line';

    protected $description = 'Revisa que el código siga puesto en las webs que no tienen el plugin';

    public function handle(): int
    {
        $sent = 0;
        foreach (WebInstall::withoutWorkspaceScope()->where('next_check_at', '<=', now()->utc())->orderBy('next_check_at')->limit(self::BATCH)->get() as $install) {
            $mine = WebInstall::withoutWorkspaceScope()->whereKey($install->id)->where('next_check_at', $install->next_check_at?->utc())
                ->update(['next_check_at' => WebInstall::nextCheck($install->site_id)->utc()]) === 1;
            if ($mine) {
                ReviewWebLineJob::dispatch($install->workspace_id, $install->site_id);
                $sent++;
            }
        }
        $this->info("Webs por mirar: {$sent}");

        return self::SUCCESS;
    }
}
