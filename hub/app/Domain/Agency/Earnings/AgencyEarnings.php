<?php

declare(strict_types=1);

namespace App\Domain\Agency\Earnings;

use App\Domain\Agency\Models\AgencyClientPrice;
use App\Domain\Agency\Support\AgencyHome;
use App\Domain\Workspaces\Models\Account;
use App\Domain\Workspaces\Models\Workspace;
use App\Support\Money\Decimal;
use App\Support\Money\ExchangeRates;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;

/**
 * Cuánto gana una agencia con sus clientes (0.94.0, docs/diseno/para-la-agencia.md §5, inteligencia.md §1.9): lo que entra en el mes, lo que cuesta y
 * lo que queda, por moneda; lo mismo de cada cliente; y a quién le toca cobrarle. Solo para quien es dueño de la agencia: quien lo llame pregunta
 * antes en `EarningsDoor`.
 *
 * Nunca suma monedas distintas. Si hay más de una, `total` trae la cuenta pasada a la moneda de la agencia con su nota (`FxNote`); sin tasa
 * guardada, `total` es null y queda por moneda.
 *
 * Es una cuenta de la agencia para decidir: la app no le cobra a nadie por esto. Se calcula con siete u ocho consultas, tenga los clientes que tenga.
 */
final class AgencyEarnings
{
    public function __construct(private readonly AgencyPlanCost $costs, private readonly ExchangeRates $rates) {}

    /** @return array<string, mixed> */
    public function forAccount(Account $account): array
    {
        $own = AgencyHome::own($account->id);
        $zone = AgencyCalendar::timezone($account->id, $own);
        $today = CarbonImmutable::now($zone)->toDateString();
        $month = substr($today, 0, 7);
        $before = CarbonImmutable::parse($month.'-01', 'UTC')->subMonth()->format('Y-m');

        $businesses = Workspace::query()->where('account_id', $account->id)->orderBy('created_at')->orderBy('id')->get(['id', 'name', 'currency', 'closed_at', 'created_at']);
        $clients = $businesses->reject(fn (Workspace $w): bool => $w->id === $own?->id)->values();
        $open = $clients->whereNull('closed_at')->values();
        $cost = $this->costs->for($account->id, $businesses->whereNull('closed_at')->count(), array_values($open->map(fn (Workspace $w): string => $w->id)->all()), $month);
        $main = (string) ($own->currency ?? $cost['currency']);
        $charges = self::charges($account->id, $clients, $zone);

        $income = $last = $count = $gone = $due = [];
        foreach ($clients as $client) {
            $mine = $charges[$client->id];
            $price = $mine->inMonth($month);
            if ($price !== null && ! Decimal::equals($price->amount, '0')) {
                $income[$price->currency] = Decimal::add($income[$price->currency] ?? '0', $price->monthly());
                $count[$price->currency] = ($count[$price->currency] ?? 0) + 1;
                $gone[] = self::gone($client, $mine, $price, $month, $today, $zone);
            }
            $past = $mine->inMonth($before);
            if ($past !== null && ! Decimal::equals($past->amount, '0')) {
                $last[$past->currency] = Decimal::add($last[$past->currency] ?? '0', $past->monthly());
            }
            $pending = $mine->pending($today);
            if ($pending !== null) {
                $due[] = ['id' => $client->publicId(), 'name' => (string) $client->name, 'on' => $pending->on, 'amount' => $pending->price->amount, 'currency' => $pending->price->currency];
            }
        }
        $income = self::mainFirst($income, $main);
        $last = self::mainFirst($last, $main);
        $left = $income;
        if (! Decimal::equals($cost['total'], '0')) {
            $left[$cost['currency']] = Decimal::sub($left[$cost['currency']] ?? '0', $cost['total']);
        }
        $left = self::mainFirst($left, $main);
        $rows = array_values($open->map(fn (Workspace $w): array => $this->row($w, $charges[$w->id], $cost['clients'][$w->id], $cost['currency'], $month, $today, $zone))->all());

        return [
            'id' => $account->publicId(),
            'name' => (string) $account->name,
            'own' => $own?->publicId(),
            'today' => $today,
            'month' => $month,
            'currency' => $main,
            'income' => array_map(fn (string $c): array => ['currency' => $c, 'amount' => $income[$c], 'clients' => $count[$c]], array_keys($income)),
            'last_month' => self::byCurrency($last),
            'cost' => ['clients' => $open->count()] + $cost,
            'left' => self::byCurrency($left),
            'total' => $this->total($income, $cost, $main, $today),
            'rates' => $this->rates($cost['currency'], [$main, ...$clients->pluck('currency')->all(), ...array_keys($income), ...array_keys($last)], $today),
            'missing' => count(array_filter($rows, fn (array $r): bool => $r['state'] === 'none')),
            'gone' => array_values(array_filter($gone)),
            'due' => collect($due)->sortBy([['on', 'desc'], ['name', 'asc']])->values()->all(),
            'clients' => $rows,
        ];
    }

    /**
     * Los cobros de cada cliente (también de los que ya cerraron).
     *
     * @param  Collection<int, Workspace>  $clients
     * @return array<string, ClientCharges> por ID del negocio
     */
    public static function charges(string $accountId, Collection $clients, string $zone): array
    {
        $prices = AgencyClientPrice::query()->where('account_id', $accountId)->orderBy('starts_on')->get()->groupBy('client_id');
        $out = [];
        foreach ($clients as $client) {
            $out[$client->id] = new ClientCharges(array_values(($prices->get($client->id) ?? collect())->all()), self::leftOn($client, $zone));
        }

        return $out;
    }

    /** El día en que cerró su negocio, en el calendario de la agencia. */
    public static function leftOn(Workspace $client, string $zone): ?string
    {
        return $client->closed_at?->setTimezone($zone)->toDateString();
    }

    /**
     * @param  array{plan: string, ai: string, total: string}  $cost
     * @return array<string, mixed>
     */
    private function row(Workspace $client, ClientCharges $charges, array $cost, string $costCurrency, string $month, string $today, string $zone): array
    {
        $now = $charges->on($today);
        $price = $now ?? $charges->last();
        $counts = $charges->inMonth($month);
        $left = null;
        if ($now !== null) {
            $amount = $this->convert([$costCurrency => $cost['total']], $now->currency, $today);
            $left = $amount === null ? null : ['currency' => $now->currency, 'amount' => Decimal::sub($now->monthly(), $amount),
                'fx' => Decimal::equals($cost['total'], '0') ? null : $this->rates->conversionMeta([$costCurrency], $now->currency)];
        }

        return [
            'id' => $client->publicId(),
            'name' => (string) $client->name,
            'currency' => (string) $client->currency,
            'state' => $now !== null ? 'priced' : ($price !== null ? 'paused' : 'none'),
            'price' => $price === null ? null : [
                'amount' => $price->amount, 'currency' => $price->currency, 'every' => $price->every, 'day' => $price->day, 'month' => $price->month, 'monthly' => $price->monthly(),
                'from' => $price->starts_on->toDateString(), 'until' => $price->ends_on?->toDateString(), 'next_charge' => $charges->next($today)?->on,
                // Corregirlo el mismo día no es un cambio de precio: no hay que preguntar por el cobro que ya pasó.
                'saved_today' => $price->created_at?->setTimezone($zone)->toDateString() === $today,
            ],
            'counts' => $counts !== null,
            // Este mes cuenta con el precio de antes: su cobro ya había pasado cuando cambió.
            'counted' => $counts === null || $now === null || $counts->id === $now->id ? null : ['amount' => $counts->amount, 'currency' => $counts->currency, 'every' => $counts->every],
            'cost' => ['currency' => $costCurrency] + $cost,
            'left' => $left,
        ];
    }

    /**
     * Quien ya se fue o está en pausa y todavía cuenta este mes: su cobro fue antes.
     *
     * @return array<string, mixed>|null
     */
    private static function gone(Workspace $client, ClientCharges $charges, AgencyClientPrice $price, string $month, string $today, string $zone): ?array
    {
        if ($charges->on($today) !== null) {
            return null;
        }
        $left = self::leftOn($client, $zone);

        return ['name' => (string) $client->name, 'on' => $left ?? $charges->last()?->ends_on?->toDateString(), 'why' => $left !== null ? 'left' : 'paused',
            'amount' => $price->monthly(), 'currency' => $price->currency, 'charge_on' => $price->dayIn($month)];
    }

    /**
     * Todo pasado a la moneda de la agencia, si hay más de una y se sabe la tasa.
     *
     * @param  array<string, string>  $income
     * @param  array{currency: string, total: string, ...}  $cost
     * @return array<string, mixed>|null
     */
    private function total(array $income, array $cost, string $main, string $today): ?array
    {
        $spent = Decimal::equals($cost['total'], '0') ? [] : [$cost['currency'] => $cost['total']];
        $currencies = array_values(array_unique([...array_keys($income), ...array_keys($spent)]));
        if (count($currencies) < 2) {
            return null;
        }
        $in = $this->convert($income, $main, $today);
        $out = $this->convert($spent, $main, $today);

        return $in === null || $out === null ? null : ['currency' => $main, 'income' => $in, 'cost' => $out, 'left' => Decimal::sub($in, $out), 'fx' => $this->rates->conversionMeta($currencies, $main)];
    }

    /**
     * Cuánto vale uno de la moneda del plan en las que usa la agencia: para ver lo que queda mientras se escribe un precio. Lo guardado se calcula aquí.
     *
     * @param  array<mixed>  $currencies
     * @return array<string, float>
     */
    private function rates(string $from, array $currencies, string $date): array
    {
        $out = [$from => 1.0];
        foreach (array_unique(array_map(fn ($c): string => (string) $c, $currencies)) as $currency) {
            $rate = $this->rates->rate($from, $currency, $date);
            if ($rate !== null) {
                $out[$currency] = $rate;
            }
        }
        ksort($out);

        return $out;
    }

    /**
     * @param  array<string, string>  $amounts  moneda => valor
     */
    private function convert(array $amounts, string $to, string $date): ?string
    {
        $sum = '0.00';
        foreach ($amounts as $currency => $amount) {
            if (Decimal::equals($amount, '0')) {
                continue;
            }
            if ($currency !== $to) {
                $rate = $this->rates->rate($currency, $to, $date);
                if ($rate === null) {
                    return null;
                }
                $amount = Decimal::mul($amount, Decimal::of($rate, 12));
            }
            $sum = Decimal::add($sum, $amount);
        }

        return $sum;
    }

    /**
     * @param  array<string, string>  $amounts
     * @return array<string, string>
     */
    private static function mainFirst(array $amounts, string $main): array
    {
        return isset($amounts[$main]) ? [$main => $amounts[$main]] + $amounts : $amounts;
    }

    /**
     * @param  array<string, string>  $amounts
     * @return list<array{currency: string, amount: string}>
     */
    private static function byCurrency(array $amounts): array
    {
        return array_map(fn (string $c): array => ['currency' => $c, 'amount' => $amounts[$c]], array_keys($amounts));
    }
}
