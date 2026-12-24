<?php

declare(strict_types=1);

namespace App\Analytics\Semantic;

use App\Domain\Services\Leads\Support\BroughtLeads;
use App\Domain\Workspaces\Models\Workspace;
use App\Support\Cache\RequestMemo;
use App\Support\Tenancy\RedisKey;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

/**
 * Desde cuándo tiene historia un negocio (0.84.0, R18): su primera venta pagada o, sin tienda, el primer contacto del
 * embudo o el primer cobro por enlace. Lo usa `Period::since`: contra un tramo en el que el negocio casi no existía, un
 * porcentaje no dice nada («vendiste 497 % más» en una tienda de dos meses).
 */
final class HistoryStart
{
    /** Qué parte del tramo anterior puede faltar: la tienda que abrió el 2 de noviembre sí compara diciembre con noviembre. */
    private const MARGIN = 0.1;

    /** La primera venta de la tienda; sin ventas de tienda, el primer contacto o cobro del negocio. Null: sin historia. */
    public static function of(Workspace $workspace): ?CarbonImmutable
    {
        return self::sales($workspace) ?? self::services($workspace);
    }

    public static function sales(Workspace $workspace): ?CarbonImmutable
    {
        return self::first($workspace, 'sales', ['orders' => fn () => DB::table('orders')->where('workspace_id', $workspace->id)->where('is_paid', true)
            ->whereNotNull('paid_at')->orderBy('paid_at')->value('paid_at')]);
    }

    /** Un negocio que vende por el embudo, con citas o por enlace. */
    public static function services(Workspace $workspace): ?CarbonImmutable
    {
        return self::first($workspace, 'services', [
            // Sin índice por fecha de creación: se recorre el embudo del negocio a lo más una vez por hora.
            'leads' => fn () => Cache::remember(RedisKey::for($workspace->id, 'analytics:first-lead'), 3600, fn () => BroughtLeads::newHere(DB::table('leads')->where('workspace_id', $workspace->id))->min('created_at')),
            'charges' => fn () => DB::table('payment_links')->where('workspace_id', $workspace->id)->where('status', 'paid')->whereNotNull('paid_at')->orderBy('paid_at')->value('paid_at'),
        ]);
    }

    /** Si el negocio ya tenía historia cuando empezó ese tramo (o no tiene ninguna, y entonces no hay nada que distinga). */
    public static function covers(?CarbonImmutable $history, CarbonImmutable $from, CarbonImmutable $to): bool
    {
        return $history === null || $history <= $from->addDays(max(1, (int) round($from->diffInDays($to) * self::MARGIN)));
    }

    /** @param  array<string, callable(): mixed>  $sources */
    private static function first(Workspace $workspace, string $kind, array $sources): ?CarbonImmutable
    {
        return RequestMemo::current()->remember('analytics.history_start', $workspace->id.':'.$kind, function () use ($workspace, $sources): ?CarbonImmutable {
            $dates = array_filter(array_map(fn (callable $read) => $read(), array_values($sources)), is_string(...));

            return $dates === [] ? null : CarbonImmutable::parse(min($dates), 'UTC')->setTimezone($workspace->timezone ?: 'UTC');
        });
    }
}
