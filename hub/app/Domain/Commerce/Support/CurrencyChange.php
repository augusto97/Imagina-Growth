<?php

declare(strict_types=1);

namespace App\Domain\Commerce\Support;

use App\Domain\Flows\Console\DateTriggersCommand;
use App\Domain\Flows\Models\Flow;
use App\Domain\Segments\Models\Segment;
use App\Domain\Workspaces\Models\Workspace;
use App\Support\Money\ExchangeRates;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Cambiar la moneda del negocio (0.76.0). Los pedidos y los carritos guardan lo que se pagó en su moneda y se rehacen con
 * la tasa de su día (`Jobs\ChangeCurrency`). Lo que solo existe en la moneda de antes (saldos a favor, cobros por enlace,
 * ventas escritas a mano, reglas con montos) no se puede pasar sin inventar: con algo de eso el cambio no se deja hacer y
 * se dice qué falta.
 *
 * El avance queda en `workspaces.settings.currency_change`: `{from, to, started_at, finished_at}`.
 */
final class CurrencyChange
{
    public const SETTING = 'currency_change';

    /** Condiciones de grupos que comparan un monto en la moneda del negocio (`Segments\Definition\Fields`). */
    private const MONEY_FIELDS = '"field"\s*:\s*"(total_spent|aov|predicted_clv_12m|wallet_balance)"';

    public function __construct(private readonly ExchangeRates $rates) {}

    /** ¿Hay un cambio a medio hacer? Las cifras pueden estar unas en la moneda de antes y otras en la nueva. */
    public static function running(Workspace $workspace): bool
    {
        $change = $workspace->setting(self::SETTING);

        return is_array($change) && ($change['finished_at'] ?? null) === null;
    }

    /** Para la llave de las cifras guardadas en caché: al cambiar la moneda y al terminar el recálculo se vuelven a pedir. */
    public static function stamp(Workspace $workspace): string
    {
        return $workspace->currency.$workspace->setting(self::SETTING.'.finished_at', '');
    }

    /**
     * Qué pasaría al cambiar a `$to`: cuánto se vuelve a calcular, qué queda escrito a mano y qué lo impide.
     *
     * @return array{from: string, to: string, orders: int, carts: int, typed_leads: int, blocked: list<array{reason: string, count: int, since?: string|null, currency?: string}>}
     */
    public function preview(Workspace $workspace, string $to): array
    {
        $from = strtoupper((string) $workspace->currency);
        $to = strtoupper($to);
        $of = fn (string $table) => DB::table($table)->where('workspace_id', $workspace->id);
        $typed = fn () => $of('leads')->whereNull('won_order_id')->where('value_ws', '>', 0);
        $blocked = $from === $to ? [] : [
            ...(self::running($workspace) ? [['reason' => 'running', 'count' => 1]] : []),
            ...$this->withoutRate($workspace, $to),
            ['reason' => 'payment_account', 'count' => $of('payment_accounts')->where('currency', '<>', $to)->count()],
            ['reason' => 'charges', 'count' => $of('payment_links')->where('status', 'paid')->where('currency', '<>', $to)->count()],
            ['reason' => 'won_leads', 'count' => $typed()->whereNotNull('won_at')->count()],
            ['reason' => 'wallet', 'count' => $of('contacts')->where('wallet_balance_ws', '>', 0)->count()],
            ['reason' => 'points', 'count' => $of('loyalty_programs')->where('status', 'active')->count()],
            ['reason' => 'flows', 'count' => $this->moneyFlows($workspace)],
        ];

        return [
            'from' => $from,
            'to' => $to,
            'orders' => $of('orders')->where('total', '>', 0)->count(),
            'carts' => $of('carts')->where('subtotal', '>', 0)->count(),
            'typed_leads' => $typed()->whereNull('won_at')->count(),
            'blocked' => array_values(array_filter($blocked, fn (array $b) => $b['count'] > 0)),
        ];
    }

    /**
     * Deja anotado el cambio que se va a guardar, o falla con lo que lo impide.
     *
     * @return array{from: string, to: string, started_at: string, finished_at: null}
     */
    public function start(Workspace $workspace, string $to): array
    {
        $preview = $this->preview($workspace, $to);
        if ($preview['blocked'] !== []) {
            throw ValidationException::withMessages(['currency' => __('Todavía no se puede cambiar la moneda a :currency: hay montos que no se pueden pasar solos. Entra a Configuración → Tu negocio y elige la moneda para ver qué falta.', ['currency' => $preview['to']])]);
        }

        return ['from' => $preview['from'], 'to' => $preview['to'], 'started_at' => now()->toIso8601String(), 'finished_at' => null];
    }

    /**
     * Las ventas que hoy suman y dejarían de sumar porque el día en que se pagaron no hay tasa hacia la moneda nueva.
     *
     * @return list<array{reason: string, count: int, since: string|null, currency: string}>
     */
    private function withoutRate(Workspace $workspace, string $to): array
    {
        $sales = fn () => DB::table('orders')->where('workspace_id', $workspace->id)->where('is_paid', true)->where('total_ws', '>', 0);
        $out = [];
        foreach ($sales()->where('currency', '<>', $to)->distinct()->pluck('currency') as $currency) {
            $a = $this->rates->knownSince((string) $currency);
            $b = $this->rates->knownSince($to);
            $since = $a === null || $b === null ? null : max($a, $b);
            $count = $sales()->where('currency', $currency)->when($since !== null, fn ($q) => $q->whereRaw('COALESCE(paid_at, created_at) < ?', [$since]))->count();
            $out[] = ['reason' => 'rates', 'count' => $count, 'since' => $since, 'currency' => (string) $currency];
        }

        return $out;
    }

    /** Automatizaciones prendidas que empiezan por un monto: con la moneda nueva, el mismo número metería a otra gente. */
    private function moneyFlows(Workspace $workspace): int
    {
        $segments = DB::table('segments')->where('workspace_id', $workspace->id)->pluck('definition', 'id')
            ->filter(fn ($definition) => preg_match('/'.self::MONEY_FIELDS.'/', (string) $definition) === 1)->keys()->map(fn ($id) => Segment::ID_PREFIX.'_'.$id)->all();

        return Flow::withoutWorkspaceScope()->where('workspace_id', $workspace->id)->where('status', Flow::ACTIVE)->get(['id', 'trigger'])
            ->filter(fn (Flow $f) => match ($f->trigger['type'] ?? null) {
                'threshold' => in_array($f->trigger['metric'] ?? null, DateTriggersCommand::MONEY_METRICS, true),
                'segment' => in_array($f->trigger['segment_id'] ?? null, $segments, true),
                default => false,
            })->count();
    }
}
