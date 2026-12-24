<?php

declare(strict_types=1);

namespace App\Domain\Sites\Sales;

use App\Domain\Contacts\Jobs\RecalculateContactStats;
use App\Domain\Sheets\Exports\ExportEvents;
use App\Domain\Sites\Models\Site;
use App\Support\Tenancy\SetWorkspaceContext;
use App\Support\Tenancy\WorkspaceAware;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\Middleware\WithoutOverlapping;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Rehace qué pedidos de una tienda cuentan (0.84.0, `SiteSales`), por tandas. Uno que deja de contar queda como los que la
 * tienda borró (`trash`), con su estado guardado para volver. Lo que se le había atribuido a un pedido repetido (el mensaje,
 * el anuncio, el referido) pasa al que sigue contando. No emite eventos: no manda nada a Meta ni a Google, no mueve puntos ni
 * dispara automatizaciones. Repetirlo no cambia lo que ya está bien.
 */
final class RecountSiteSales implements ShouldQueue, WorkspaceAware
{
    use Dispatchable, InteractsWithQueue, Queueable;

    private const BATCH = 500;

    /** Lo atribuido a un pedido (docs/modelo-de-datos.md, `orders`). */
    private const ATTRIBUTION = [
        'channel_first', 'channel_last', 'utm_last', 'attributed_message_id', 'attributed_flow_id', 'attributed_campaign_id', 'attributed_referral_id',
        'attributed_affiliate_id', 'attributed_widget_id', 'attributed_widget_variant', 'attributed_reco_kind', 'attributed_banner_id',
    ];

    public int $timeout = 1800;

    public int $tries = 20;

    public int $maxExceptions = 2;

    /** @param  bool  $cascade  revisar también las otras tiendas quitadas que no cuentan sus repetidos */
    public function __construct(public string $workspaceIdValue, public string $siteId, public bool $cascade = true)
    {
        $this->onQueue('analytics');
    }

    public function workspaceId(): string
    {
        return $this->workspaceIdValue;
    }

    /** @return list<object> */
    public function middleware(): array
    {
        return [new SetWorkspaceContext, (new WithoutOverlapping('site-sales:'.$this->siteId))->releaseAfter(60)->expireAfter(1900)];
    }

    public function handle(): void
    {
        $site = Site::query()->find($this->siteId);
        if ($site === null) {
            return;
        }
        $mode = $site->sales_excluded;
        $others = array_values(Site::query()->whereKeyNot($site->id)->pluck('id')->map(fn (mixed $id): string => (string) $id)->all());
        $last = '';
        do {
            $orders = DB::table('orders')->where('workspace_id', $site->workspace_id)->where('site_id', $site->id)->where('id', '>', $last)->orderBy('id')->limit(self::BATCH)
                ->get(['id', 'external_id', 'contact_id', 'status', 'total', 'currency', 'created_at', 'excluded_status', ...self::ATTRIBUTION]);
            $last = (string) ($orders->last()->id ?? $last);
            $twins = $mode === SiteSales::REPEATED ? $this->twins($site, $orders, $others) : [];
            $out = $orders->filter(fn (object $o): bool => $o->excluded_status === null && $o->status !== 'trash' && ($mode === SiteSales::ALL || isset($twins[$o->id])));
            $in = $orders->filter(fn (object $o): bool => $o->excluded_status !== null && $mode !== SiteSales::ALL && ! isset($twins[$o->id]));
            // Por si alguien cambió la respuesta mientras tanto: sigue el trabajo que se encoló con esa.
            if (Site::query()->whereKey($site->id)->value('sales_excluded') !== $mode) {
                return;
            }
            DB::transaction(function () use ($site, $out, $in, $twins): void {
                $table = fn () => DB::table('orders')->where('workspace_id', $site->workspace_id);
                // MariaDB asigna de izquierda a derecha. `updated_at` es la última modificación en la tienda: no se toca.
                $table()->whereIn('id', $out->pluck('id'))->update([
                    'excluded_status' => DB::raw('status'), 'excluded_paid' => DB::raw('is_paid'), 'status' => 'trash', 'is_paid' => false,
                    'updated_at' => DB::raw('updated_at'), 'projected_at' => now(),
                ]);
                // Si la tienda ya mandó otro estado, ese es el que vale.
                $table()->whereIn('id', $in->where('status', 'trash')->pluck('id'))->update([
                    'status' => DB::raw('excluded_status'), 'is_paid' => DB::raw('excluded_paid'), 'updated_at' => DB::raw('updated_at'), 'projected_at' => now(),
                ]);
                $table()->whereIn('id', $in->pluck('id'))->update(['excluded_status' => null, 'excluded_paid' => null, 'updated_at' => DB::raw('updated_at')]);
                foreach ($out as $order) {
                    if (isset($twins[$order->id])) {
                        $this->handOver($site, $order, $twins[$order->id]);
                    }
                }
            });
            $contacts = $out->merge($in)->pluck('contact_id')->merge(array_map(fn (object $t) => $t->contact_id, array_intersect_key($twins, $out->keyBy('id')->all())));
            foreach ($contacts->filter()->unique() as $contactId) {
                RecalculateContactStats::dispatch($site->workspace_id, (string) $contactId);
            }
        } while ($orders->count() === self::BATCH);
        ExportEvents::sales($site->workspace_id);

        if ($this->cascade) {
            foreach (Site::query()->whereIn('id', $others)->where('sales_excluded', SiteSales::REPEATED)->pluck('id') as $id) {
                self::dispatch($this->workspaceIdValue, (string) $id, false);
            }
        }
    }

    /**
     * El mismo pedido en otra tienda del negocio, donde sí cuenta.
     *
     * @param  Collection<int, \stdClass>  $orders
     * @param  list<string>  $others
     * @return array<string, \stdClass> id del pedido => el que se queda
     */
    private function twins(Site $site, Collection $orders, array $others): array
    {
        if ($others === [] || $orders->isEmpty()) {
            return [];
        }
        $candidates = DB::table('orders')->where('workspace_id', $site->workspace_id)->whereIn('site_id', $others)->whereIn('external_id', $orders->pluck('external_id'))
            ->where('status', '<>', 'trash')->get(['id', 'external_id', 'contact_id', 'total', 'currency', 'created_at', ...self::ATTRIBUTION])->groupBy('external_id');
        $twins = [];
        foreach ($orders as $order) {
            $twin = $candidates->get($order->external_id)?->first(fn (object $t): bool => $t->total === $order->total && $t->currency === $order->currency && $t->created_at === $order->created_at);
            if ($twin !== null) {
                $twins[(string) $order->id] = $twin;
            }
        }

        return $twins;
    }

    /** Lo atribuido y la comisión del pedido repetido pasan al que se queda, si no los tenía. */
    private function handOver(Site $site, \stdClass $order, \stdClass $twin): void
    {
        $give = array_filter(array_intersect_key((array) $order, array_flip(self::ATTRIBUTION)), fn (mixed $value, string $key): bool => $value !== null && $twin->{$key} === null, ARRAY_FILTER_USE_BOTH);
        if ($give !== []) {
            DB::table('orders')->where('workspace_id', $site->workspace_id)->where('id', $twin->id)->update($give + ['updated_at' => DB::raw('updated_at')]);
        }
        foreach (['referrals', 'affiliate_conversions'] as $table) {
            if (! DB::table($table)->where('workspace_id', $site->workspace_id)->where('order_id', $twin->id)->exists()) {
                DB::table($table)->where('workspace_id', $site->workspace_id)->where('order_id', $order->id)->update(['order_id' => $twin->id]);
            }
        }
    }
}
