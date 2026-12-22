<?php

declare(strict_types=1);

namespace App\Domain\Billing\Usage;

use App\Domain\Api\Support\ApiMeter;
use App\Domain\Workspaces\Models\Workspace;
use Illuminate\Support\Facades\DB;

/**
 * Calcula y guarda el uso del periodo de un espacio de trabajo (`usage_counters`), y
 * después revisa los avisos al 80 % y al 100 % y el estado de cobro del negocio y de su cuenta.
 * Corre cada 5 minutos para los espacios con actividad (`igr:billing:usage --changed`, sin volver a contar los contactos
 * activos: esa cuenta es la consulta más cara y va en la vuelta de cada hora), cada hora para todos y bajo demanda
 * desde el panel.
 */
final class ComputeUsage
{
    public function __construct(
        private readonly UsageCalculator $calculator,
        private readonly UsageAlerts $alerts,
        private readonly EvaluateBillingStatus $status,
    ) {}

    /**
     * @param  bool  $countContacts  false: reutiliza los contactos activos ya guardados del periodo (si los hay) en vez
     *                               de contarlos otra vez. Lo usa la vuelta de cada 5 minutos; la de cada hora cuenta todo.
     * @return array<string, int>
     */
    public function handle(Workspace $workspace, ?string $period = null, bool $evaluate = true, bool $countContacts = true): array
    {
        $period ??= UsageCalculator::currentPeriod($workspace);
        $known = $countContacts ? null : DB::table('usage_counters')->where('workspace_id', $workspace->id)->where('period', $period)->whereNotNull('computed_at')->value('contacts');
        // `api_requests` sale del medidor de la API pública y MCP (contador por mes en Redis).
        $values = $this->calculator->compute($workspace, $period, $known === null ? null : (int) $known)
            + ['api_requests' => ApiMeter::count($workspace, $period)];
        DB::table('usage_counters')->upsert(
            [['workspace_id' => $workspace->id, 'period' => $period, 'computed_at' => now()] + $values],
            ['workspace_id', 'period'],
            [...UsageCalculator::METRICS, 'api_requests', 'computed_at'],
        );
        if ($evaluate && $period === UsageCalculator::currentPeriod($workspace)) {
            $this->alerts->check($workspace, $period);
            $account = $workspace->account()->first();
            if ($account !== null) {
                $this->status->handle($account, only: $workspace);
            }
        }

        return $values;
    }
}
