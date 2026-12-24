<?php

declare(strict_types=1);

namespace App\Domain\Cases\Console;

use App\Domain\Cases\Models\SupportCase;
use App\Domain\Cases\Support\CaseMark;
use App\Support\Console\KeepGoing;
use Illuminate\Console\Command;
use Illuminate\Support\Collection;

/**
 * Cada noche, vuelve a contar los casos de quien tiene uno abierto o tuvo uno que cambió hace poco (0.91.0): si un cambio no alcanzó a anotarse en la
 * ficha, nadie se queda sin promociones para siempre ni las recibe mientras reclama. Solo mira los casos, nunca toda la lista de contactos.
 */
final class CaseMarksCommand extends Command
{
    private const RECENT_DAYS = 3;

    protected $signature = 'igr:cases:marks';

    protected $description = 'Corrige en las fichas quién tiene un caso abierto';

    public function handle(): int
    {
        $people = 0;
        SupportCase::withoutWorkspaceScope()->whereNotNull('contact_id')
            ->where(fn ($q) => $q->whereIn('status', SupportCase::OPEN)->orWhere('updated_at', '>=', now()->subDays(self::RECENT_DAYS)))
            ->select(['id', 'workspace_id', 'contact_id'])->chunkById(500, function (Collection $cases) use (&$people): void {
                foreach ($cases->groupBy('workspace_id') as $workspaceId => $of) {
                    KeepGoing::run('cases.marks', function () use ($workspaceId, $of, &$people): void {
                        CaseMark::refresh((string) $workspaceId, $of->pluck('contact_id')->all());
                        $people += $of->pluck('contact_id')->unique()->count();
                    }, ['workspace' => (string) $workspaceId]);
                }
            });
        $this->line($people.' personas revisadas.');

        return self::SUCCESS;
    }
}
