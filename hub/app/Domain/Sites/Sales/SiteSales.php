<?php

declare(strict_types=1);

namespace App\Domain\Sites\Sales;

use App\Domain\Sites\Addresses\StoreAddress;
use App\Domain\Sites\Models\Site;
use App\Domain\Workspaces\Actions\RecordAuditLog;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Si las ventas de una tienda que se quitó siguen contando (0.84.0, S36 y S37). Quien cambió de dominio antes de esta versión
 * quedó con dos tiendas y la historia importada dos veces: al quitar la vieja, los pedidos repetidos dejan de contar y los que
 * solo están en ella se quedan. Se puede cambiar cuando se quiera (`RecountSiteSales`).
 *
 * Es el mismo pedido si coinciden el número interno, el valor, la moneda y la fecha en la tienda.
 */
final class SiteSales
{
    public const KEEP = 'keep';

    public const REPEATED = 'repeated';

    public const ALL = 'all';

    public const CHOICES = [self::KEEP, self::REPEATED, self::ALL];

    public function __construct(private readonly RecordAuditLog $audit) {}

    /** @return array{orders: int, repeated: int, repeated_in: string|null, excluded: string|null, excluded_orders: int} */
    public function summary(Site $site): array
    {
        $counts = DB::table('orders')->where('workspace_id', $site->workspace_id)->where('site_id', $site->id)
            ->selectRaw("COALESCE(SUM(status <> 'trash' OR excluded_status IS NOT NULL), 0) AS total, COALESCE(SUM(excluded_status IS NOT NULL), 0) AS excluded")->first();
        $repeated = $this->repeatedBySite($site);
        $most = $repeated === [] ? null : Site::query()->find((string) array_key_first($repeated));

        return [
            'orders' => (int) ($counts->total ?? 0),
            'repeated' => $repeated === [] ? 0 : (int) reset($repeated),
            'repeated_in' => $most === null ? null : (StoreAddress::parse($most->url)?->label() ?? $most->host),
            'excluded' => $site->sales_excluded,
            'excluded_orders' => (int) ($counts->excluded ?? 0),
        ];
    }

    /** Guarda qué cuenta de una tienda ya quitada y rehace sus pedidos por tandas. */
    public function decide(Site $site, string $choice): void
    {
        if ($site->removed_at === null) {
            throw ValidationException::withMessages(['sales' => __('Esta tienda sigue en tu lista. Elimínala primero y ahí eliges si sus ventas cuentan.')]);
        }
        $excluded = $choice === self::KEEP ? null : $choice;
        if ($excluded === $site->sales_excluded) {
            return;
        }
        $this->audit->handle($excluded === null ? 'site.sales_included' : 'site.sales_excluded', $site, ['host' => $site->host, 'sales' => $choice], $site->workspace_id);
        $this->apply($site, $excluded);
    }

    /** La tienda vuelve: sus ventas también. */
    public function include(Site $site): void
    {
        if ($site->sales_excluded !== null) {
            $this->apply($site, null);
        }
    }

    private function apply(Site $site, ?string $excluded): void
    {
        $site->forceFill(['sales_excluded' => $excluded, 'sales_excluded_at' => $excluded === null ? null : now()])->save();
        RecountSiteSales::dispatch($site->workspace_id, $site->id)->afterCommit();
    }

    /** @return array<string, int> tienda => pedidos de `$site` que también están ahí y cuentan, de más a menos */
    private function repeatedBySite(Site $site): array
    {
        $others = Site::query()->whereKeyNot($site->id)->pluck('id')->all();
        if ($others === []) {
            return [];
        }

        return DB::table('orders AS o')
            ->join('orders AS t', fn ($join) => $join->on('t.external_id', '=', 'o.external_id')->on('t.total', '=', 'o.total')->on('t.currency', '=', 'o.currency')->on('t.created_at', '=', 'o.created_at')
                ->whereIn('t.site_id', $others)->where('t.status', '<>', 'trash'))
            ->where('o.workspace_id', $site->workspace_id)->where('t.workspace_id', $site->workspace_id)->where('o.site_id', $site->id)
            ->where(fn ($q) => $q->where('o.status', '<>', 'trash')->orWhereNotNull('o.excluded_status'))
            ->groupBy('t.site_id')->orderByDesc('n')->selectRaw('t.site_id, COUNT(*) AS n')->pluck('n', 'site_id')->map(fn ($n) => (int) $n)->all();
    }
}
