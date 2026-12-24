<?php

declare(strict_types=1);

namespace App\Domain\Commerce\Jobs;

use App\Domain\Commerce\Actions\FillMissingRates;
use App\Domain\Commerce\Projectors\FxConverter;
use App\Domain\Commerce\Support\CurrencyChange;
use App\Domain\Intelligence\Models\Insight;
use App\Domain\Segments\Actions\RecomputeSegment;
use App\Domain\Segments\Models\Segment;
use App\Domain\Sheets\Exports\ExportEvents;
use App\Domain\Workspaces\Models\Workspace;
use App\Support\Tenancy\CurrentWorkspace;
use App\Support\Tenancy\SetWorkspaceContext;
use App\Support\Tenancy\WorkspaceAware;
use Carbon\CarbonImmutable;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Support\Facades\DB;

/**
 * Pasa a la moneda nueva del negocio (0.76.0, `Support\CurrencyChange`) los pedidos, los carritos, los totales de cada
 * cliente y lo que sale de ellos. No emite eventos: ni conversiones a Meta o Google, ni automatizaciones. Cada paso sale
 * de los montos originales (o se hace una sola vez), así que si se corta, repetirlo termina lo que faltó;
 * `igr:fx:fill-missing` retoma cada noche el que haya quedado a medias.
 */
final class ChangeCurrency implements ShouldBeUnique, ShouldQueue, WorkspaceAware
{
    use Dispatchable, InteractsWithQueue, Queueable;

    public int $timeout = 1800;

    public int $tries = 3;

    public int $uniqueFor = 5700;

    public function __construct(public string $workspaceIdValue)
    {
        $this->onQueue('analytics');
    }

    public function uniqueId(): string
    {
        return $this->workspaceIdValue;
    }

    public function workspaceId(): string
    {
        return $this->workspaceIdValue;
    }

    /** @return list<object> */
    public function middleware(): array
    {
        return [new SetWorkspaceContext];
    }

    public function handle(FillMissingRates $fill, FxConverter $fx, RecomputeSegment $segments, CurrentWorkspace $current): void
    {
        $workspace = $current->get();
        if (! CurrencyChange::running($workspace)) {
            return;
        }
        $started = CarbonImmutable::parse((string) $workspace->setting(CurrencyChange::SETTING.'.started_at'));
        $fill->handle($workspace, 500, true);
        $this->contacts($workspace->id);
        $this->chats($workspace->id, $fx, $started);
        // Los hallazgos hablan de montos de antes: los abiertos se cierran y el detector los vuelve a calcular esta noche.
        Insight::query()->where('created_at', '<', $started)->whereNotNull('estimated_impact_ws')->update([
            'estimated_impact_ws' => null,
            'status' => DB::raw("CASE WHEN status IN ('new', 'seen', 'snoozed') THEN 'expired' ELSE status END"),
        ]);
        foreach (Segment::query()->get() as $segment) {
            $segments->handle($segment, emit: false);
        }
        // Lo que se guarda en una hoja de Google también pasa a la moneda nueva (0.90.0).
        ExportEvents::currency($workspace->id);
        self::note($workspace->id, 'finished_at', now()->toIso8601String());
    }

    /** Lo comprado por cada cliente. El valor futuro vuelve a salir con las predicciones de esta noche. */
    private function contacts(string $workspaceId): void
    {
        $last = '';
        while (true) {
            $ids = DB::table('contacts')->where('workspace_id', $workspaceId)->where('id', '>', $last)
                ->where(fn ($q) => $q->where('orders_count', '>', 0)->orWhereNotNull('predicted_clv_12m_ws'))
                ->orderBy('id')->limit(1000)->pluck('id')->all();
            if ($ids === []) {
                return;
            }
            $last = (string) end($ids);
            $in = implode(',', array_fill(0, count($ids), '?'));
            DB::update(
                "UPDATE contacts c LEFT JOIN (SELECT contact_id, SUM(COALESCE(total_ws, 0)) AS revenue, COUNT(*) AS n FROM orders
                    WHERE workspace_id = ? AND is_paid = 1 AND contact_id IN ({$in}) GROUP BY contact_id) o ON o.contact_id = c.id
                 SET c.revenue_total_ws = COALESCE(o.revenue, 0), c.aov_ws = COALESCE(ROUND(o.revenue / o.n, 2), 0), c.predicted_clv_12m_ws = NULL, c.updated_at = NOW()
                 WHERE c.workspace_id = ? AND c.id IN ({$in})",
                [$workspaceId, ...$ids, $workspaceId, ...$ids],
            );
        }
    }

    /**
     * El valor de las ventas de los chats calificados y de los chats recuperados es un número suelto, sin su moneda: pasa
     * con la tasa de hoy y una sola vez (la marca se guarda en la misma transacción). Sin tasa queda vacío.
     */
    private function chats(string $workspaceId, FxConverter $fx, CarbonImmutable $started): void
    {
        DB::transaction(function () use ($workspaceId, $fx, $started): void {
            $change = (array) Workspace::query()->lockForUpdate()->findOrFail($workspaceId)->setting(CurrencyChange::SETTING);
            if (isset($change['chats_at'])) {
                return;
            }
            $rate = $fx->rate((string) $change['from'], (string) $change['to'], $started);
            // Con `$rate` null el producto también es null.
            DB::update('UPDATE ai_conversation_scores SET outcome_value_ws = ROUND(outcome_value_ws * ?, 2) WHERE workspace_id = ? AND scored_at < ? AND outcome_value_ws IS NOT NULL', [$rate, $workspaceId, $started]);
            DB::update('UPDATE chat_recoveries SET value_ws = ROUND(value_ws * ?, 2) WHERE workspace_id = ? AND sent_at < ? AND value_ws IS NOT NULL', [$rate, $workspaceId, $started]);
            self::note($workspaceId, 'chats_at', now()->toIso8601String());
        });
    }

    /**
     * Solo esa clave, sin pisar los demás ajustes que alguien guarde al mismo tiempo.
     *
     * @param  'chats_at'|'finished_at'  $key
     */
    private static function note(string $workspaceId, string $key, string $value): void
    {
        DB::update("UPDATE workspaces SET settings = JSON_SET(settings, '$.".CurrencyChange::SETTING.".{$key}', ?) WHERE id = ?", [$value, $workspaceId]);
    }
}
