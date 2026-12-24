<?php

declare(strict_types=1);

namespace App\Domain\Flows\Console;

use App\Domain\Flows\Jobs\SuggestFlowChangeJob;
use App\Domain\Flows\Models\Flow;
use App\Domain\Flows\Models\FlowSuggestion;
use Illuminate\Console\Command;

/**
 * Una vez al día, después del estado de cada automatización: cómo les fue a las mejoras aplicadas y, el lunes, la de la semana (0.89.0). Encola
 * un trabajo por negocio, separados unos segundos.
 */
final class SuggestFlowChangesCommand extends Command
{
    protected $signature = 'igr:flows:suggest';

    protected $description = 'Busca la mejora de la semana de las automatizaciones y mide las aplicadas';

    /** Segundos entre un negocio y el siguiente, hasta una hora para todos. */
    private const EVERY = 3;

    public function handle(): int
    {
        $ids = Flow::withoutWorkspaceScope()->where('status', Flow::ACTIVE)->distinct()->pluck('workspace_id')
            ->merge(FlowSuggestion::withoutWorkspaceScope()->whereIn('status', [FlowSuggestion::OPEN, FlowSuggestion::DRAFTED, FlowSuggestion::WAITING])
                ->orWhere(fn ($q) => $q->where('status', FlowSuggestion::APPLIED)->whereNull('result_at'))->distinct()->pluck('workspace_id'))->unique()->values();
        foreach ($ids as $i => $id) {
            SuggestFlowChangeJob::dispatch((string) $id)->delay(now()->addSeconds(($i * self::EVERY) % 3600));
        }
        $this->line("Negocios por revisar: {$ids->count()}");

        return self::SUCCESS;
    }
}
