<?php

declare(strict_types=1);

namespace App\Domain\Measurement\Queries;

use App\Analytics\Semantic\MetricQueryRunner;
use App\Domain\Agency\Queries\MoneyGenerated;
use App\Domain\Bookings\Models\Appointment;
use App\Domain\Bookings\Models\BookingService;
use App\Domain\Measurement\AdVisits\AdNames;
use App\Domain\Measurement\AdVisits\AdTouch;
use App\Domain\Measurement\AdVisits\AdVisitsConclusion;
use App\Domain\Measurement\AdVisits\AppointmentOrigin;
use App\Domain\Measurement\AdVisits\BookedVisit;
use App\Domain\Measurement\AdVisits\BookedVisits;
use App\Domain\Measurement\AdVisits\VisitCounts;
use App\Domain\Measurement\Attribution\TouchQuery;
use App\Domain\Measurement\Models\AdSpendDaily;
use App\Domain\Sites\Models\Site;
use App\Domain\Workspaces\Models\Workspace;
use App\Support\Money\Decimal;
use App\Support\Money\ExchangeRates;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

/**
 * Del anuncio a la persona que llegó (0.94.0, docs/inteligencia.md §1.9): por campaña y por anuncio de Meta, Google, TikTok y LinkedIn, el
 * gasto, las citas que se agendaron con ese gasto, cuántas personas llegaron y cuánto costó cada una. Para un negocio con agenda; a la tabla
 * de Meta le suma los chats y las ventas de `AdChatsReport`, que no cambian.
 *
 * - El periodo es el de la fecha en que se **agendó**: es lo que compró el gasto de esos días. Las que faltan por llegar a su hora salen «por
 *   venir», no como personas que faltaron.
 * - Cada cita está en un solo anuncio (`AppointmentOrigin`) o en `unidentified`: la suma de las filas es el total. Quien canceló no cuenta.
 * - Cuánto costó cada una solo sale con `MIN` o más y con el gasto de todo el periodo (`AdSpendInCurrency`); si no, `why` dice qué falta.
 * - No guarda nada por cita: se calcula con lo que ya hay y queda en la caché de los tableros, con la última cita que cambió en la versión.
 *
 * @phpstan-import-type Counts from VisitCounts
 * @phpstan-import-type Conclusion from AdVisitsConclusion
 *
 * @phpstan-type Sales array{revenue: string, orders: int}
 * @phpstan-type Ad array{platform: string, id: string|null, name: string|null, spend: string|null, chats: int|null, sales: Sales|null, return: float|null, visits: int, arrived: int, missed: int, upcoming: int, unmarked: int, unmarked_old: int, cancelled: int, people: int, cost_per_visit: string|null, cost_per_arrival: string|null, why: string|null}
 * @phpstan-type Campaign array{platform: string, id: string|null, name: string|null, spend: string|null, chats: int|null, sales: Sales|null, return: float|null, visits: int, arrived: int, missed: int, upcoming: int, unmarked: int, unmarked_old: int, cancelled: int, people: int, cost_per_visit: string|null, cost_per_arrival: string|null, why: string|null, ads: list<Ad>}
 * @phpstan-type Totals array{spend: string|null, chats: int, sales: Sales, return: float|null, visits: int, arrived: int, missed: int, upcoming: int, unmarked: int, unmarked_old: int, cancelled: int, people: int, cost_per_visit: string|null, cost_per_arrival: string|null, why: string|null, left_out: list<string>}
 * @phpstan-type Report array{currency: string, from: string, to: string, window_days: int, min: int, platforms: list<string>, missing_rate: bool, notes: list<array{platform: string, since: string|null, until: string|null, filling: bool}>, fx: array<string, mixed>|null, all: Counts, totals: Totals, campaigns: list<Campaign>, campaigns_total: int, rest: array<string, mixed>|null, unidentified: list<array<string, mixed>>, fixes: list<array{key: string, platform: string|null}>, conclusion: Conclusion|null}
 */
final class AdVisitsReport
{
    /** Con menos citas (o personas que llegaron) se dice cuántas y no cuánto costó cada una. */
    public const MIN = 3;

    /** Las campañas que se mandan, las que más citas traen primero; las demás van sumadas en `rest`. */
    public const MAX_CAMPAIGNS = 200;

    public const PLATFORMS = ['meta', 'google', 'tiktok', 'linkedin'];

    /** Campañas y anuncios sin identificador (los chats de un anuncio que Meta no dice de qué campaña es). */
    private const NONE = '';

    public function __construct(private readonly AdChatsReport $chats, private readonly BookedVisits $booked, private readonly AppointmentOrigin $origin,
        private readonly AdSpendInCurrency $adSpend, private readonly ExchangeRates $rates) {}

    /** ¿Este negocio tiene agenda? Ofrece un servicio para agendar o tuvo citas en el último año. */
    public static function applies(Workspace $workspace): bool
    {
        return BookingService::query()->where('workspace_id', $workspace->id)->where('active', true)->exists()
            || Appointment::query()->where('workspace_id', $workspace->id)->where('created_at', '>=', now()->subYear())->exists();
    }

    /**
     * Los días de una pregunta, en la zona del negocio (sin fechas, los últimos 30). El segundo ya es el día siguiente al último pedido.
     *
     * @return array{0: CarbonImmutable, 1: CarbonImmutable}
     *
     * @throws InvalidArgumentException no son fechas, van al revés o pasan de un año
     */
    public static function days(Workspace $workspace, ?string $from, ?string $to): array
    {
        $tz = (string) ($workspace->timezone ?: 'America/Bogota');
        foreach ([$from, $to] as $day) {
            if ($day !== null && (preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', $day, $m) !== 1 || ! checkdate((int) $m[2], (int) $m[3], (int) $m[1]))) {
                throw new InvalidArgumentException(__('Escribe las fechas como AAAA-MM-DD.'));
            }
        }
        $last = $to !== null ? CarbonImmutable::parse($to, $tz)->startOfDay() : CarbonImmutable::now($tz)->startOfDay();
        $first = $from !== null ? CarbonImmutable::parse($from, $tz)->startOfDay() : $last->subDays(29);
        if ($first->greaterThan($last) || $first->diffInDays($last) > 366) {
            throw new InvalidArgumentException(__('Elige un periodo de un año o menos, del primer día al último.'));
        }

        return [$first, $last->addDay()];
    }

    /** @return Report */
    public function handle(Workspace $workspace, CarbonImmutable $from, CarbonImmutable $to): array
    {
        // Marcar una cita cambia su `updated_at`, y con él la versión: el informe la cuenta enseguida (igual que conectar una cuenta o traer más
        // gasto). En el segundo en que algo cambió no se guarda, porque otra cita pudo cambiar en ese mismo segundo.
        $stamps = [(string) DB::table('appointments')->where('workspace_id', $workspace->id)->max('updated_at'),
            (string) DB::table('ad_destinations')->where('workspace_id', $workspace->id)->max('updated_at')];
        if (max($stamps) !== '' && CarbonImmutable::parse(max($stamps), 'UTC')->greaterThan(now()->subSeconds(2))) {
            return $this->build($workspace, $from, $to);
        }
        $key = 'advisits:'.implode(':', [$from->utc()->format('YmdHis'), $to->utc()->format('YmdHis'), MoneyGenerated::clickDays($workspace), ...preg_replace('/\D/', '', $stamps)]);

        return MetricQueryRunner::remember($workspace, $key, fn (): array => $this->build($workspace, $from, $to));
    }

    /** @return Report */
    private function build(Workspace $workspace, CarbonImmutable $from, CarbonImmutable $to): array
    {
        $currency = strtoupper((string) ($workspace->currency ?: 'COP'));
        [$start, $end] = [$from->toDateString(), $to->subSecond()->toDateString()];
        $chats = $this->chats->handle($workspace, $from, $to);
        $visits = $this->booked->between($workspace, $from, $to);
        $names = AdNames::of($workspace, $to);
        $coverage = array_intersect_key($this->adSpend->coverage($workspace, $start, $end), array_flip(self::PLATFORMS));

        [$all, $ads, $none, $network, $loose, $byCampaign, $byAd, $untagged] = $this->sort($visits, $this->origin->handle($workspace, $visits), $names);
        [$rows, $missingRate, $currencies] = $this->money($workspace, $chats, $names, $start, $end);

        // Las filas: lo que se gastó, más las campañas y los anuncios que trajeron citas sin gasto en estas fechas.
        foreach ($byAd as $platform => $campaigns) {
            foreach ($campaigns as $campaign => $some) {
                foreach (array_keys($some) as $ad) {
                    $rows[$platform][$campaign][$ad] ??= ['spend' => '0.00', 'chats' => $platform === 'meta' ? 0 : null, 'sales' => $platform === 'meta' ? ['revenue' => '0.00', 'orders' => 0] : null, 'return' => null];
                }
            }
        }
        [$adIds, $campaignIds] = [[], []];
        foreach ($rows as $platform => $campaigns) {
            foreach ($campaigns as $campaign => $some) {
                $campaignIds[] = [$platform, (string) $campaign];
                $adIds = [...$adIds, ...($platform === 'meta' ? array_map('strval', array_keys($some)) : [])];
            }
        }
        $names->fill($workspace, array_values(array_diff($adIds, [self::NONE])), array_values(array_filter($campaignIds, fn (array $c): bool => $c[1] !== self::NONE)));

        $why = [];
        foreach (self::PLATFORMS as $platform) {
            $why[$platform] = self::missing($platform, $coverage[$platform] ?? null);
        }
        $chatsOf = array_column(array_map(fn (array $c): array => ['id' => (string) ($c['id'] ?? self::NONE), 'row' => $c], $chats['campaigns']), 'row', 'id');
        $list = [];
        foreach ($rows as $platform => $campaigns) {
            foreach ($campaigns as $campaign => $some) {
                $campaign = (string) $campaign;
                $list[] = $this->campaign($platform, $campaign, $some, $byCampaign[$platform][$campaign] ?? new VisitCounts, $byAd[$platform][$campaign] ?? [], $names, $why[$platform], $chatsOf[$campaign] ?? null);
            }
        }
        // Primero las que más personas trajeron. Entre dos iguales, la que costó menos; entre dos que no trajeron a nadie, la que más gastó.
        $rank = fn (array $r): array => [$r['arrived'], $r['visits'], (float) ($r['sales']['revenue'] ?? 0), $r['chats'] ?? 0, $r['visits'] > 0 ? -(float) $r['spend'] : (float) $r['spend']];
        $order = fn (array $a, array $b): int => $rank($b) <=> $rank($a) ?: strcmp((string) $a['name'], (string) $b['name']);
        foreach ($list as &$row) {
            usort($row['ads'], $order);
        }
        unset($row);
        usort($list, $order);

        // Una red con el gasto completo cuenta para el total; las que no, se dicen (`left_out`).
        $covered = array_values(array_filter(array_keys($network), fn (string $p): bool => $why[$p] === null));
        $spendOf = fn (?array $only): ?string => array_reduce(array_filter($list, fn (array $r): bool => $only === null || in_array($r['platform'], $only, true)), fn (?string $sum, array $r): ?string => self::sum($sum, $r['spend']), '0.00');
        $paid = array_values(array_filter(self::PLATFORMS, fn (string $p): bool => $why[$p] === null && ($rows[$p] ?? []) !== []));
        $counted = ['visits' => 0, 'arrived' => 0];
        foreach ($covered as $platform) {
            foreach (array_keys($counted) as $k) {
                $counted[$k] += $network[$platform]->all()[$k];
            }
        }
        $paidSpend = $spendOf($paid);
        $reason = $paid === [] ? self::mostly($network, $why) : self::rowReason($paidSpend, null);

        $looseCounts = array_map(fn (VisitCounts $c): array => $c->all(), $loose);
        $unidentified = [];
        foreach (self::PLATFORMS as $platform) {
            $lost = $platform === 'meta' ? $chats['unidentified'] : ['chats' => null, 'sales' => null];
            if (isset($looseCounts[$platform]) || ($lost['chats'] ?? 0) > 0 || ($lost['sales']['orders'] ?? 0) > 0) {
                $unidentified[] = ['reason' => 'campaign', 'platform' => $platform] + $lost + ($looseCounts[$platform] ?? (new VisitCounts)->all());
            }
        }
        if ($none->all()['visits'] > 0) {
            $unidentified[] = ['reason' => 'none', 'platform' => null, 'chats' => null, 'sales' => null] + $none->all();
        }

        return [
            'currency' => $currency, 'from' => $start, 'to' => $end, 'window_days' => $chats['window_days'], 'min' => self::MIN,
            'platforms' => array_values(array_filter(self::PLATFORMS, fn (string $p): bool => isset($rows[$p]) || isset($network[$p]))),
            'missing_rate' => $missingRate, 'notes' => AdSpendInCurrency::notes($coverage), 'fx' => $this->rates->conversionMeta($currencies, $currency),
            'all' => $all->all(),
            'totals' => $ads->all() + ['spend' => $spendOf(null), 'chats' => $chats['totals']['chats'], 'sales' => $chats['totals']['sales'], 'return' => $chats['totals']['return'],
                'cost_per_visit' => self::cost($paidSpend, $counted['visits'], $reason), 'cost_per_arrival' => self::cost($paidSpend, $counted['arrived'], $reason), 'why' => $reason,
                'left_out' => $paid === [] ? [] : array_values(array_filter(array_keys($network), fn (string $p): bool => ! in_array($p, $covered, true)))],
            'campaigns' => array_slice($list, 0, self::MAX_CAMPAIGNS), 'campaigns_total' => count($list), 'rest' => self::rest(array_slice($list, self::MAX_CAMPAIGNS)),
            'unidentified' => $unidentified,
            'fixes' => $this->fixes($workspace, $network, $why, $untagged, $coverage),
            'conclusion' => AdVisitsConclusion::from($list, array_map(fn (array $c): int => $c['arrived'] + $c['upcoming'] + $c['unmarked'], $looseCounts), $currency),
        ];
    }

    /**
     * Cada cita en su fila.
     *
     * @param  list<BookedVisit>  $visits
     * @param  array<string, AdTouch|null>  $origins
     * @return array{0: VisitCounts, 1: VisitCounts, 2: VisitCounts, 3: array<string, VisitCounts>, 4: array<string, VisitCounts>, 5: array<string, array<string, VisitCounts>>, 6: array<string, array<string, array<string, VisitCounts>>>, 7: list<string>}
     */
    private function sort(array $visits, array $origins, AdNames $names): array
    {
        [$all, $ads, $none] = [new VisitCounts, new VisitCounts, new VisitCounts];
        [$network, $loose, $byCampaign, $byAd, $untagged] = [[], [], [], [], []];
        foreach ($visits as $v) {
            $all->add($v);
            $touch = $origins[$v->id] ?? null;
            if ($touch === null) {
                $none->add($v);

                continue;
            }
            $ads->add($v);
            $platform = $touch->platform;
            ($network[$platform] ??= new VisitCounts)->add($v);
            ['campaign' => $campaign, 'ad' => $ad] = $names->locate($touch);
            if ($campaign === null && $ad === null) {
                ($loose[$platform] ??= new VisitCounts)->add($v);
                $untagged += $touch->via === AdTouch::WEB ? [$platform => true] : [];

                continue;
            }
            ($byCampaign[$platform][$campaign ?? self::NONE] ??= new VisitCounts)->add($v);
            ($byAd[$platform][$campaign ?? self::NONE][$ad ?? self::NONE] ??= new VisitCounts)->add($v);
        }

        return [$all, $ads, $none, $network, $loose, $byCampaign, $byAd, array_keys($untagged)];
    }

    /**
     * El gasto de cada anuncio en la moneda del negocio. El de Meta, con sus chats y sus ventas, viene de `AdChatsReport`.
     *
     * @param  array<string, mixed>  $chats
     * @return array{0: array<string, array<string, array<string, array{spend: string|null, chats: int|null, sales: Sales|null, return: float|null}>>>, 1: bool, 2: list<string>}
     */
    private function money(Workspace $workspace, array $chats, AdNames $names, string $start, string $end): array
    {
        $rows = [];
        foreach ($chats['campaigns'] as $c) {
            foreach ($c['ads'] as $ad) {
                $rows['meta'][(string) ($c['id'] ?? self::NONE)][(string) ($ad['id'] ?? self::NONE)] = ['spend' => $ad['spend'], 'chats' => $ad['chats'], 'sales' => $ad['sales'], 'return' => $ad['return']];
            }
        }
        $currency = strtoupper((string) ($workspace->currency ?: 'COP'));
        $missing = (bool) $chats['missing_rate'];
        $currencies = array_fill_keys(DB::table('ad_spend_daily')->where('workspace_id', $workspace->id)->where('platform', 'meta')->whereBetween('date', [$start, $end])->distinct()->pluck('currency')->all(), true);
        // Por día solo lo que hay que convertir: lo que ya está en la moneda del negocio se suma de una vez.
        foreach (AdSpendDaily::query()->where('workspace_id', $workspace->id)->where('platform', '<>', 'meta')->whereBetween('date', [$start, $end])
            ->groupByRaw('platform, campaign_id, ad_id, currency, IF(currency = ?, NULL, date)', [$currency])
            ->selectRaw('platform, campaign_id, ad_id, currency, MAX(date) AS day, SUM(spend) AS spend')->get() as $r) {
            [$platform, $campaign, $ad] = [(string) $r->platform, (string) $r->campaign_id, (string) $r->ad_id];
            $currencies[strtoupper((string) $r->currency)] = true;
            $spend = strtoupper((string) $r->currency) === $currency ? Decimal::of((string) $r->getAttribute('spend')) : null;
            if ($spend === null) {
                $amount = $this->adSpend->convert($workspace, (float) $r->getAttribute('spend'), (string) $r->currency, (string) $r->getAttribute('day'));
                $spend = $amount === null ? null : Decimal::of($amount);
            }
            $missing = $missing || $spend === null;
            $before = $rows[$platform][$campaign][$ad] ?? null;
            $rows[$platform][$campaign][$ad] = ['spend' => self::sum($before === null ? '0.00' : $before['spend'], $spend), 'chats' => null, 'sales' => null, 'return' => null];
        }

        return [$rows, $missing, array_map('strval', array_keys($currencies))];
    }

    /**
     * @param  array<string, array{spend: string|null, chats: int|null, sales: Sales|null, return: float|null}>  $some  sus anuncios
     * @param  array<string, VisitCounts>  $visits  por anuncio
     * @param  array<string, mixed>|null  $chats  la campaña en `AdChatsReport`: un chat de dos anuncios suyos cuenta una vez
     * @return Campaign
     */
    private function campaign(string $platform, string $id, array $some, VisitCounts $counts, array $visits, AdNames $names, ?string $why, ?array $chats): array
    {
        $ads = [];
        $spend = '0.00';
        foreach ($some as $ad => $money) {
            $ad = (string) $ad;
            $spend = self::sum($spend, $money['spend']);
            $ads[] = self::row(['platform' => $platform, 'id' => $ad !== self::NONE ? $ad : null, 'name' => $ad !== self::NONE ? $names->ad($platform, $ad) : null] + $money, ($visits[$ad] ?? new VisitCounts)->all(), $why);
        }
        // Si de esta campaña hay citas sin saber de cuál anuncio, lo que costó cada una de un anuncio saldría más alto de lo que fue.
        $unknown = count($ads) > 1 && isset($visits[self::NONE]) && $visits[self::NONE]->all()['visits'] > 0;
        foreach ($unknown ? array_keys($ads) : [] as $i) {
            $ads[$i] = ['cost_per_visit' => null, 'cost_per_arrival' => null, 'why' => $ads[$i]['why'] ?? 'ad'] + $ads[$i];
        }
        $money = ['spend' => $spend, 'chats' => $platform === 'meta' ? (int) ($chats['chats'] ?? 0) : null,
            'sales' => $platform === 'meta' ? ($chats['sales'] ?? ['revenue' => '0.00', 'orders' => 0]) : null, 'return' => $chats['return'] ?? null];

        return self::row(['platform' => $platform, 'id' => $id !== self::NONE && ! str_starts_with($id, 'tag:') ? $id : null, 'name' => $id !== self::NONE ? $names->campaign($platform, $id) : null] + $money, $counts->all(), $why)
            + ['ads' => $ads];
    }

    /**
     * @param  array{platform: string, id: string|null, name: string|null, spend: string|null, chats: int|null, sales: Sales|null, return: float|null}  $row
     * @param  Counts  $counts
     * @return Ad
     */
    private static function row(array $row, array $counts, ?string $why): array
    {
        $why = self::rowReason($row['spend'], $why);

        return $row + $counts + ['cost_per_visit' => self::cost($row['spend'], $counts['visits'], $why), 'cost_per_arrival' => self::cost($row['spend'], $counts['arrived'], $why), 'why' => $why];
    }

    /** Lo que costó cada una; null con menos de `MIN` o si no se puede saber. */
    private static function cost(?string $spend, int $of, ?string $why): ?string
    {
        return $why === null && $spend !== null && $of >= self::MIN ? Decimal::div($spend, $of) : null;
    }

    /** Por qué una fila no dice cuánto costó: `rate` (falta la tasa de un día), `spend` (no gastó en estas fechas) o lo que falte de su red. */
    private static function rowReason(?string $spend, ?string $why): ?string
    {
        return $why ?? ($spend === null ? 'rate' : ((float) $spend > 0 ? null : 'spend'));
    }

    /**
     * Qué falta para saber el gasto de una red en todo el periodo: `linkedin` (todavía no se trae), `account` (no está conectada), `filling`
     * (se está trayendo) o `partial` (hay días sin gasto conocido).
     *
     * @param  array{filling: bool, complete: bool}|null  $coverage
     */
    private static function missing(string $platform, ?array $coverage): ?string
    {
        return match (true) {
            $coverage === null => $platform === 'linkedin' ? 'linkedin' : 'account',
            $coverage['complete'] => null,
            default => $coverage['filling'] ? 'filling' : 'partial',
        };
    }

    /**
     * Sin ninguna red con el gasto completo, lo que le falta a la que más citas trae.
     *
     * @param  array<string, VisitCounts>  $network
     * @param  array<string, string|null>  $why
     */
    private static function mostly(array $network, array $why): string
    {
        uasort($network, fn (VisitCounts $a, VisitCounts $b): int => $b->all()['visits'] <=> $a->all()['visits']);

        return array_values(array_filter([...array_map(fn (string $p): ?string => $why[$p], array_keys($network)), $why['meta']]))[0] ?? 'spend';
    }

    /**
     * Qué conectar para saber de dónde vinieron más citas y cuánto costaron: la cuenta de una red que ya trae citas (o alguna, si no hay
     * ninguna), la medición en la web y la etiqueta de los enlaces.
     *
     * @param  array<string, VisitCounts>  $network
     * @param  array<string, string|null>  $why
     * @param  list<string>  $untagged  redes con visitas que no dicen de qué campaña vinieron
     * @param  array<string, mixed>  $coverage
     * @return list<array{key: string, platform: string|null}> `account` | `web` | `tags`
     */
    private function fixes(Workspace $workspace, array $network, array $why, array $untagged, array $coverage): array
    {
        $fixes = array_map(fn (string $p): array => ['key' => 'account', 'platform' => $p], array_values(array_filter(array_keys($network), fn (string $p): bool => $why[$p] === 'account')));
        if ($fixes === [] && $coverage === []) {
            $fixes[] = ['key' => 'account', 'platform' => 'meta'];
        }
        $site = Site::query()->where('workspace_id', $workspace->id)->whereIn('status', [Site::STATUS_CONNECTED, Site::STATUS_DEGRADED])->exists();
        if (! $site || ! rescue(fn (): bool => app(TouchQuery::class)->hasBrowserData($workspace), true)) {
            $fixes[] = ['key' => 'web', 'platform' => null];
        }

        return [...$fixes, ...array_map(fn (string $p): array => ['key' => 'tags', 'platform' => $p], $untagged)];
    }

    /**
     * Las campañas que no caben en la lista, sumadas.
     *
     * @param  list<Campaign>  $rows
     * @return array<string, mixed>|null
     */
    private static function rest(array $rows): ?array
    {
        if ($rows === []) {
            return null;
        }
        $sum = ['campaigns' => count($rows), 'spend' => array_reduce($rows, fn (?string $s, array $r): ?string => self::sum($s, $r['spend']), '0.00')];
        foreach (['visits', 'arrived', 'missed', 'upcoming', 'unmarked', 'cancelled'] as $k) {
            $sum[$k] = array_sum(array_column($rows, $k));
        }

        return $sum;
    }

    /** Un gasto sin su tasa deja la suma sin cifra: un parcial se leería como el total. */
    private static function sum(?string $a, ?string $b): ?string
    {
        return $a === null || $b === null ? null : Decimal::add($a, $b);
    }
}
