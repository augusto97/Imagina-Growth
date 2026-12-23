<?php

declare(strict_types=1);

namespace App\Domain\Services\Leads\Jobs;

use App\Domain\Commerce\Models\Order;
use App\Domain\Services\Leads\Actions\ChangeLeadStage;
use App\Domain\Services\Leads\Models\Lead;
use App\Domain\Services\Leads\Models\LeadActivity;
use App\Domain\Services\Leads\Models\LeadSettings;
use App\Domain\Services\Leads\Support\HandWonLead;
use App\Domain\Services\Leads\Support\Pipelines;
use App\Domain\Workspaces\Models\Workspace;
use App\Support\Money\Decimal;
use App\Support\Tenancy\RedisKey;
use App\Support\Tenancy\SetWorkspaceContext;
use App\Support\Tenancy\WorkspaceAware;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

/**
 * El lead pasa solo a ganado cuando la persona paga un pedido (0.41.0, modulos.md M18): el lead abierto que ya tenía
 * cuando pagó (creado antes de `paid_at`) va a la primera etapa ganada de su embudo, con el total del pedido como valor
 * y el pedido en `won_order_id` (ChangeLeadStage no manda la conversión offline y «Dinero generado» cuenta la venta como
 * pedido, no como lead). Nada si el pedido no está pagado o es `cancelled`, `failed`, `refunded` o `trash`, si no tiene contacto,
 * si un lead ya lo usó o con «Pasa a ganado cuando paga un pedido» apagado en Leads → Ajustes. Un pedido, un lead.
 *
 * Si el equipo sacó de ganado el lead que ganó este pedido, no lo vuelve a ganar ni le busca otro (0.84.0): manda lo que decidió el
 * equipo, y el pedido sigue contando solo.
 *
 * Sin lead abierto, el que ya se había ganado a mano por esa venta (`HandWonLead`, 0.76.0) se enlaza al pedido y toma su
 * total: no se vuelve a ganar (ni eventos ni conversión), solo deja de sumar aparte.
 */
final class WinLeadFromOrder implements ShouldQueue, WorkspaceAware
{
    use Dispatchable, InteractsWithQueue, Queueable;

    /** Estados de un pedido pagado que no son una venta (los de MoneyGenerated). */
    public const NOT_SALES = ['cancelled', 'failed', 'refunded', 'trash'];

    public int $tries = 3;

    public function __construct(public string $workspaceIdValue, public string $siteId, public string $externalId) {}

    public function workspaceId(): string
    {
        return $this->workspaceIdValue;
    }

    /** @return list<object> */
    public function middleware(): array
    {
        return [new SetWorkspaceContext];
    }

    public function handle(ChangeLeadStage $change): void
    {
        $workspace = Workspace::query()->find($this->workspaceIdValue);
        $order = Order::query()->where('site_id', $this->siteId)->where('external_id', $this->externalId)->first();
        if ($workspace === null || $order === null || ! self::isSale($order) || LeadSettings::for($workspace->id)->getAttribute('win_on_order') === false) {
            return;
        }
        Cache::lock(RedisKey::for($workspace->id, 'leadorder:'.$order->id), 30)->block(10, function () use ($workspace, $order, $change): void {
            if (Lead::query()->where('won_order_id', $order->id)->exists() || Lead::query()->where('contact_id', $order->contact_id)->where('last_win->order', $order->id)->exists()) {
                return;
            }
            $lead = Lead::query()->where('contact_id', $order->contact_id)->whereNull('won_at')->whereNull('lost_at')
                ->where('created_at', '<=', $order->paid_at)->orderByDesc('created_at')->first();
            if ($lead === null) {
                $this->linkHandWon($order);

                return;
            }
            $won = Pipelines::firstOfKind(Pipelines::for($lead), 'won');
            if ($won === null) {
                return;
            }
            DB::transaction(fn () => $change->handle($workspace, $lead, $won, 'system', 'system', (string) ($order->total_ws ?? '0'), null,
                ['id' => (string) $order->id, 'number' => $order->number !== null ? (string) $order->number : null]));
        });
    }

    /** La venta que el equipo ya había marcado como ganada y que ahora se paga con este pedido. */
    private function linkHandWon(Order $order): void
    {
        $value = Decimal::of((string) ($order->total_ws ?? '0'));
        $lead = $order->contact_id !== null && $order->paid_at !== null ? HandWonLead::for($order->contact_id, $order->paid_at, $value, 'order') : null;
        if ($lead === null) {
            return;
        }
        DB::transaction(function () use ($lead, $order, $value): void {
            $lead->forceFill(['won_order_id' => $order->id, 'won_by_payment' => false, 'value_ws' => $value])->save();
            LeadActivity::log($lead, 'value', 'system', ['value' => $value, 'order' => (string) ($order->number ?? '')]);
        });
    }

    /** ¿Este pedido cuenta como una venta para cerrar un lead? */
    public static function isSale(Order $order): bool
    {
        return $order->paid_at !== null && $order->contact_id !== null && ! in_array((string) $order->status, self::NOT_SALES, true);
    }
}
