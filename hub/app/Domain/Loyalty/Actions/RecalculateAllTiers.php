<?php

declare(strict_types=1);

namespace App\Domain\Loyalty\Actions;

use App\Domain\Loyalty\Models\LoyaltyProgram;
use App\Domain\Loyalty\Models\LoyaltyTier;
use App\Support\Tenancy\CurrentWorkspace;
use Carbon\CarbonImmutable;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * Recalcula el nivel de quienes pueden tener uno: los que ya tienen (pueden
 * bajar) y los que compraron o tienen puntos en los últimos 12 meses. Lo usan el
 * job nocturno y el guardado de los niveles en el panel.
 *
 * Por lotes de 1.000 (0.42.0): las métricas de cada lote salen en dos consultas agrupadas
 * (`EvaluateTier::metricsFor`) y solo quien cambia de nivel escribe; antes eran cuatro consultas por contacto.
 */
final class RecalculateAllTiers
{
    public const CHUNK = 1000;

    public function __construct(private readonly EvaluateTier $tiers, private readonly CurrentWorkspace $current) {}

    /** @return int contactos que cambiaron de nivel */
    public function handle(LoyaltyProgram $program, ?CarbonImmutable $now = null): int
    {
        $now ??= CarbonImmutable::now();
        $tierList = LoyaltyTier::query()->where('program_id', $program->id)->orderBy('rank')->get();
        $base = DB::table('contacts')->where('workspace_id', $this->current->id())->whereNull('merged_into_id')->whereNull('deleted_at');
        if ($tierList->isEmpty()) {
            // Sin niveles: nadie queda con uno viejo.
            return $this->clear($base->whereNotNull('tier_id'));
        }
        if (! $program->isActive()) {
            // Un nivel borrado deja de existir para sus contactos (con el programa activo, la vuelta de abajo les pone el suyo).
            $this->clear($base->whereNotNull('tier_id')->whereNotIn('tier_id', $tierList->pluck('id')->all()));

            return 0;
        }
        $since = $now->subMonths(12);
        $changed = 0;
        $base->where(fn ($q) => $q->whereNotNull('tier_id')->orWhere('last_order_at', '>=', $since)->orWhere('points_balance', '>', 0))
            // Por clave: el callback cambia tier_id, que está en el filtro; con OFFSET se saltaban contactos (R12).
            ->select(['id', 'tier_id'])->chunkById(self::CHUNK, function ($rows) use ($tierList, $now, &$changed): void {
                $ids = [];
                foreach ($rows as $row) {
                    $ids[] = (string) $row->id;
                }
                try {
                    $metrics = EvaluateTier::metricsFor($ids, $now);
                } catch (Throwable $e) {
                    report($e);

                    return;
                }
                foreach ($rows as $row) {
                    try {
                        $previous = $row->tier_id !== null ? (string) $row->tier_id : null;
                        if ($this->tiers->apply((string) $row->id, $previous, $metrics[(string) $row->id], $tierList)['changed']) {
                            $changed++;
                        }
                    } catch (Throwable $e) {
                        report($e);
                    }
                }
            });

        return $changed;
    }

    /** Los deja sin nivel y le avisa a la tienda (0.78.0): antes se borraba solo en el hub y conservaban los precios VIP. */
    private function clear(Builder $stale): int
    {
        $cleared = 0;
        $stale->select(['id'])->chunkById(self::CHUNK, function ($rows) use (&$cleared): void {
            $ids = array_values($rows->map(fn ($row): string => (string) $row->id)->all());
            DB::table('contacts')->where('workspace_id', $this->current->id())->whereIn('id', $ids)->update(['tier_id' => null]);
            $this->tiers->tellSites($ids, null);
            $cleared += count($ids);
        });

        return $cleared;
    }
}
