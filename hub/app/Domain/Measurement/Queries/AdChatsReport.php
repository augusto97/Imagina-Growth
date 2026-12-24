<?php

declare(strict_types=1);

namespace App\Domain\Measurement\Queries;

use App\Analytics\Semantic\MetricQueryRunner;
use App\Domain\Agency\Queries\MoneyGenerated;
use App\Domain\Measurement\AdChats\AdChatOrigin;
use App\Domain\Measurement\Models\AdChatArrival;
use App\Domain\Measurement\Models\AdSpendDaily;
use App\Domain\Workspaces\Models\Workspace;
use App\Support\Money\Decimal;
use App\Support\Money\ExchangeRates;
use Carbon\CarbonImmutable;

/**
 * Del anuncio al chat y a la venta (0.29.0, revisión de módulos R4): por campaña y por anuncio de Meta, el gasto, los
 * chats que llegaron de él (`ad_chat_arrivals`), lo que vendieron esos chats y el retorno (ventas ÷ gasto).
 *
 * Una venta es **la** venta desde conversaciones de `MoneyGenerated::listSales` (`conversations`: la IA, el equipo y
 * los leads ganados que llegaron por un chat), del periodo; se cuenta en el anuncio del último chat que esa persona
 * abrió desde un anuncio antes de la venta y dentro de la ventana de atribución (`MoneyGenerated::clickDays`). Cada venta
 * cuenta una vez. El gasto se pasa a la moneda del espacio de trabajo con la tasa de su día, y el retorno sale solo si hay
 * gasto de todo el periodo (`AdSpendInCurrency`, la misma regla de Canales; 0.75.0). Todo en lote: una consulta de chats,
 * dos de gasto y la lectura de ventas (en caché con la versión de los datos).
 *
 * Un chat cuenta en cada anuncio que lo trajo, pero una sola vez en su campaña y en el total (0.84.0): sumar las filas
 * contaba dos veces a quien tocó dos anuncios.
 */
final class AdChatsReport
{
    /** Sin un nombre del anuncio ni de la campaña (los chats de WhatsApp de antes de la 0.29.0 no traían el anuncio). */
    public const UNKNOWN = '';

    /** Las campañas que se mandan, las que más venden primero; `campaigns_total` dice cuántas hay. */
    public const MAX_CAMPAIGNS = 200;

    public function __construct(private readonly MoneyGenerated $money, private readonly ExchangeRates $rates, private readonly AdSpendInCurrency $adSpend) {}

    /**
     * `fx` (revisión 2026-12): la tasa y la fuente que hay que citar cuando algún gasto venía en otra moneda (la de la
     * cuenta publicitaria), o null si no hubo que convertir. `spend` es null si falta la tasa de algún día y `notes` dice
     * desde cuándo hay gasto si no cubre el periodo.
     *
     * @return array{currency: string, from: string, to: string, window_days: int, has_spend: bool, missing_rate: bool,
     *     notes: list<array{platform: string, since: string|null, until: string|null, filling: bool}>,
     *     fx: array{currency: string, fx: array{rate: float|null, date: string|null, source: string|null, manual: bool, stale: bool}, attribution_url: string|null}|null,
     *     totals: array{spend: string|null, chats: int, sales: array{revenue: string, orders: int}, return: float|null},
     *     campaigns: list<array{id: string|null, name: string|null, spend: string|null, chats: int, sales: array{revenue: string, orders: int}, return: float|null,
     *         ads: list<array{id: string|null, name: string|null, spend: string|null, chats: int, sales: array{revenue: string, orders: int}, return: float|null}>}>,
     *     campaigns_total: int,
     *     unidentified: array{chats: int, sales: array{revenue: string, orders: int}}}
     */
    public function handle(Workspace $workspace, CarbonImmutable $from, CarbonImmutable $to): array
    {
        $currency = strtoupper((string) ($workspace->currency ?: 'COP'));
        $days = MoneyGenerated::clickDays($workspace);

        // Chats que llegaron de un anuncio: los del periodo cuentan como chats; los de la ventana anterior, solo para las ventas.
        // Sin armar un modelo por fila: un año de una cuenta grande son decenas de miles (0.94.0).
        $arrivals = AdChatArrival::query()->where('workspace_id', $workspace->id)
            ->where('arrived_at', '>=', $from->subDays($days)->utc())->where('arrived_at', '<', $to->utc())
            ->orderBy('arrived_at')->orderBy('id')->toBase()
            ->select(['contact_id', 'conversation_id', 'message_id', 'ad_id'])->selectRaw('UNIX_TIMESTAMP(arrived_at) AS at')->get();
        /** @var array<string, array<string, true>> $chats anuncio → chats (conversación o persona) */
        $chats = [];
        /** @var array<string, list<array{at: int, ad: string}>> $byContact */
        $byContact = [];
        /** @var array<string, string> $lastMessage anuncio → el último mensaje que lo trajo */
        $lastMessage = [];
        foreach ($arrivals as $a) {
            $ad = (string) ($a->ad_id ?? self::UNKNOWN);
            $lastMessage[$ad] = (string) $a->message_id;
            $at = (int) $a->at;
            $byContact[(string) $a->contact_id][] = ['at' => $at, 'ad' => $ad];
            if ($at >= $from->getTimestamp()) {
                $chats[$ad][(string) ($a->conversation_id ?? 'c:'.$a->contact_id)] = true;
            }
        }

        // Ventas desde conversaciones del periodo, en el anuncio del último chat de esa persona dentro de la ventana.
        /** @var array<string, array{revenue: string, orders: int}> $sales */
        $sales = [];
        if ($byContact !== []) {
            foreach ($this->conversationSales($workspace, $from, $to) as $sale) {
                $touches = $byContact[$sale['contact_id']] ?? null;
                if ($touches === null) {
                    continue;
                }
                $ad = null;
                foreach ($touches as $touch) {
                    if ($touch['at'] > $sale['at']) {
                        break;
                    }
                    if ($touch['at'] >= $sale['at'] - $days * 86400) {
                        $ad = $touch['ad'];
                    }
                }
                if ($ad !== null) {
                    $sales[$ad] = self::plus($sales[$ad] ?? null, $sale['amount']);
                }
            }
        }

        // Gasto de Meta del periodo por anuncio, en la moneda del espacio de trabajo con la tasa del día.
        [$spend, $missingRate, $names, $campaignOf, $spendCurrencies] = $this->spend($workspace, $from, $to);
        // Los anuncios con chats sin gasto en el periodo: su campaña y su nombre, de lo que ya se importó.
        $unknownAds = array_values(array_filter(array_keys($chats + $sales), fn (string $ad) => $ad !== self::UNKNOWN && ! isset($campaignOf[$ad])));
        if ($unknownAds !== []) {
            foreach (AdSpendDaily::query()->where('workspace_id', $workspace->id)->where('platform', 'meta')->whereIn('ad_id', $unknownAds)
                ->groupBy('ad_id')->selectRaw('ad_id, MAX(campaign_id) AS campaign_id, MAX(campaign_name) AS campaign_name, MAX(ad_name) AS ad_name')->get() as $r) {
                $campaignOf[(string) $r->ad_id] = (string) $r->getAttribute('campaign_id');
                $names['ad'][(string) $r->ad_id] ??= $r->getAttribute('ad_name') !== null ? (string) $r->getAttribute('ad_name') : null;
                $names['campaign'][(string) $r->getAttribute('campaign_id')] ??= $r->getAttribute('campaign_name') !== null ? (string) $r->getAttribute('campaign_name') : null;
            }
        }

        // Sin el nombre que da la cuenta publicitaria (no está conectada o aún no importa), el título que la persona vio (0.80.0).
        $unnamed = array_filter($lastMessage, fn (string $ad) => $ad !== self::UNKNOWN && ($names['ad'][$ad] ?? null) === null, ARRAY_FILTER_USE_KEY);
        foreach (AdChatOrigin::titles($workspace->id, $unnamed) as $ad => $title) {
            $names['ad'][$ad] = $title;
        }

        // Sin el gasto de todos los días el retorno saldría más alto: no se calcula (0.75.0).
        $coverage = array_intersect_key($this->adSpend->coverage($workspace, $from->toDateString(), $to->subSecond()->toDateString()), ['meta' => true]);
        $covered = $coverage['meta']['complete'] ?? false;

        $campaigns = [];
        /** @var array<string, array<string, true>> $chatsOf campaña → chats distintos */
        $chatsOf = [];
        $ads = array_unique(array_merge(array_keys($spend), array_keys($chats), array_keys($sales)));
        foreach ($ads as $ad) {
            $ad = (string) $ad;
            if ($ad === self::UNKNOWN) {
                continue;
            }
            $campaign = $campaignOf[$ad] ?? self::UNKNOWN;
            $row = self::row($ad, $names['ad'][$ad] ?? null, array_key_exists($ad, $spend) ? $spend[$ad] : '0.00', count($chats[$ad] ?? []), $sales[$ad] ?? null, $covered);
            $campaigns[$campaign] ??= ['id' => $campaign !== self::UNKNOWN ? $campaign : null, 'name' => $names['campaign'][$campaign] ?? null,
                'spend' => '0.00', 'chats' => 0, 'sales' => ['revenue' => '0.00', 'orders' => 0], 'return' => null, 'ads' => []];
            $c = &$campaigns[$campaign];
            $c['spend'] = self::sum($c['spend'], $row['spend']);
            $chatsOf[$campaign] = ($chatsOf[$campaign] ?? []) + ($chats[$ad] ?? []);
            $c['chats'] = count($chatsOf[$campaign]);
            $c['sales'] = ['revenue' => Decimal::add($c['sales']['revenue'], $row['sales']['revenue']), 'orders' => $c['sales']['orders'] + $row['sales']['orders']];
            $c['return'] = $covered ? self::ratio($c['sales']['revenue'], $c['spend']) : null;
            $c['ads'][] = $row;
            unset($c);
        }
        $order = fn (array $a, array $b) => [(float) $b['sales']['revenue'], $b['chats'], (float) $b['spend']] <=> [(float) $a['sales']['revenue'], $a['chats'], (float) $a['spend']];
        foreach ($campaigns as &$c) {
            usort($c['ads'], $order);
        }
        unset($c);
        $campaigns = array_values($campaigns);
        usort($campaigns, $order);
        $allChats = [];
        foreach ($chats as $set) {
            $allChats += $set;
        }

        $unidentified = ['chats' => count($chats[self::UNKNOWN] ?? []), 'sales' => $sales[self::UNKNOWN] ?? ['revenue' => '0.00', 'orders' => 0]];
        $totalSpend = array_reduce($spend, self::sum(...), '0.00');
        $totalSales = ['revenue' => Decimal::add('0.00', ...array_map(fn ($s) => $s['revenue'], array_values($sales))), 'orders' => array_sum(array_map(fn ($s) => $s['orders'], $sales))];

        return [
            'currency' => $currency,
            'from' => $from->toDateString(),
            'to' => $to->subSecond()->toDateString(),
            'window_days' => $days,
            'has_spend' => $spend !== [],
            'missing_rate' => $missingRate,
            'notes' => AdSpendInCurrency::notes($coverage),
            'fx' => $this->rates->conversionMeta($spendCurrencies, $currency),
            'totals' => ['spend' => $totalSpend, 'chats' => count($allChats), 'sales' => $totalSales, 'return' => $covered ? self::ratio($totalSales['revenue'], $totalSpend) : null],
            'campaigns' => array_slice($campaigns, 0, self::MAX_CAMPAIGNS),
            'campaigns_total' => count($campaigns),
            'unidentified' => $unidentified,
        ];
    }

    /**
     * El gasto de Meta del periodo por anuncio (`ad_spend_daily` va por día en la moneda de la cuenta publicitaria).
     *
     * @return array{0: array<string, string|null>, 1: bool, 2: array{ad: array<string, string|null>, campaign: array<string, string|null>}, 3: array<string, string>, 4: list<string>}
     */
    private function spend(Workspace $workspace, CarbonImmutable $from, CarbonImmutable $to): array
    {
        // Por día solo lo que hay que convertir: lo que ya está en la moneda del negocio se suma de una vez (0.94.0).
        $rows = AdSpendDaily::query()->where('workspace_id', $workspace->id)->where('platform', 'meta')
            ->whereBetween('date', [$from->toDateString(), $to->subSecond()->toDateString()])
            ->groupByRaw('campaign_id, ad_id, currency, IF(currency = ?, NULL, date)', [strtoupper((string) ($workspace->currency ?: 'COP'))])
            ->selectRaw('campaign_id, ad_id, currency, MAX(date) AS date, SUM(spend) AS spend, MAX(campaign_name) AS campaign_name, MAX(ad_name) AS ad_name')->get();
        $spend = [];
        $names = ['ad' => [], 'campaign' => []];
        $campaignOf = [];
        $missing = false;
        $currencies = [];
        foreach ($rows as $r) {
            $currencies[strtoupper((string) $r->currency)] = true;
            $ad = (string) $r->ad_id !== '' ? (string) $r->ad_id : 'campaign:'.$r->campaign_id;
            $date = CarbonImmutable::parse((string) $r->getRawOriginal('date'))->toDateString();
            $amount = $this->adSpend->convert($workspace, (float) $r->getAttribute('spend'), (string) $r->currency, $date);
            $missing = $missing || $amount === null;
            $spend[$ad] = self::sum(array_key_exists($ad, $spend) ? $spend[$ad] : '0.00', $amount === null ? null : Decimal::of($amount));
            $campaignOf[$ad] = (string) $r->campaign_id;
            $names['ad'][$ad] ??= $r->getAttribute('ad_name') !== null ? (string) $r->getAttribute('ad_name') : null;
            $names['campaign'][(string) $r->campaign_id] ??= $r->getAttribute('campaign_name') !== null ? (string) $r->getAttribute('campaign_name') : null;
        }

        return [$spend, $missing, $names, $campaignOf, array_map(fn ($c) => (string) $c, array_keys($currencies))];
    }

    /**
     * Las ventas desde conversaciones del periodo (la regla de `MoneyGenerated`), con la persona, la hora y el monto.
     *
     * @return list<array{contact_id: string, at: int, amount: string}>
     */
    private function conversationSales(Workspace $workspace, CarbonImmutable $from, CarbonImmutable $to): array
    {
        $key = 'adchats:sales:'.$from->utc()->format('YmdHis').':'.$to->utc()->format('YmdHis');

        return MetricQueryRunner::remember($workspace, $key, function () use ($workspace, $from, $to): array {
            $out = [];
            foreach ($this->money->listSales($workspace, $from, $to, 'conversations', PHP_INT_MAX)['rows'] as $sale) {
                if ($sale['contact_id'] !== null && $sale['at'] !== null) {
                    $out[] = ['contact_id' => $sale['contact_id'], 'at' => CarbonImmutable::parse($sale['at'])->getTimestamp(), 'amount' => $sale['amount']];
                }
            }

            return $out;
        });
    }

    /**
     * @param  array{revenue: string, orders: int}|null  $sales
     * @return array{id: string|null, name: string|null, spend: string|null, chats: int, sales: array{revenue: string, orders: int}, return: float|null}
     */
    private static function row(string $ad, ?string $name, ?string $spend, int $chats, ?array $sales, bool $covered): array
    {
        $sales ??= ['revenue' => '0.00', 'orders' => 0];

        return ['id' => str_starts_with($ad, 'campaign:') ? null : $ad, 'name' => $name, 'spend' => $spend, 'chats' => $chats, 'sales' => $sales,
            'return' => $covered ? self::ratio($sales['revenue'], $spend) : null];
    }

    /** Un gasto sin su tasa deja la suma sin cifra: un parcial se leería como el total. */
    private static function sum(?string $a, ?string $b): ?string
    {
        return $a === null || $b === null ? null : Decimal::add($a, $b);
    }

    /** Ventas ÷ gasto con dos decimales; null sin gasto. */
    private static function ratio(string $revenue, ?string $spend): ?float
    {
        return (float) $spend > 0 ? round((float) $revenue / (float) $spend, 2) : null;
    }

    /**
     * @param  array{revenue: string, orders: int}|null  $sum
     * @return array{revenue: string, orders: int}
     */
    private static function plus(?array $sum, string $amount): array
    {
        return $sum === null ? ['revenue' => Decimal::of($amount), 'orders' => 1] : ['revenue' => Decimal::add($sum['revenue'], $amount), 'orders' => $sum['orders'] + 1];
    }
}
