<?php

declare(strict_types=1);

namespace App\Domain\Billing\Consumption;

use App\Domain\Campaigns\Support\WaRateCard;
use App\Domain\Intelligence\Ai\Contracts\AiGateway;
use App\Domain\Intelligence\Ai\Keys\Support\AiPrices;
use App\Domain\Intelligence\Ai\Keys\Support\AiProviders;
use App\Domain\Intelligence\Ai\Support\AiAccess;
use App\Domain\Intelligence\Ai\Support\AiAvailability;
use App\Domain\Intelligence\Ai\Support\AiMeter;
use App\Domain\Messaging\Calls\Queries\CallStats;
use App\Domain\Messaging\Calls\Support\CallingAccount;
use App\Domain\Messaging\Http\Api\ChannelAccountPresenter;
use App\Domain\Messaging\Models\ChannelAccount;
use App\Domain\Messaging\Models\WaMetaCost;
use App\Domain\Messaging\OtherAssistant\OtherAssistant;
use App\Domain\Messaging\Queries\MessageCosts;
use App\Domain\Workspaces\Models\User;
use App\Domain\Workspaces\Models\Workspace;
use App\Support\Ids\PrefixedId;
use App\Support\Money\ExchangeRates;
use Carbon\CarbonImmutable;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

/**
 * **El** consumo del mes (0.40.0, «Consumo», modulos.md M21): lo que gastó la IA (tokens y costo por función, modelo,
 * día y persona, frente al tope del plan) y lo que cobran los proveedores de los mensajes (WhatsApp por tipo y por
 * número, lo que Meta cobra de las llamadas, SMS y correo), con la proyección al cierre del mes al ritmo que va.
 *
 * - **IA:** `ai_usage` (USD, por día UTC, la misma regla de `AiMeter::spentThisMonth`) y `ai_usage_users` (lo que pidió
 *   cada persona con la sesión abierta; lo automático es el total menos las personas). En la moneda del negocio con la
 *   tasa de cada día (`ExchangeRates`).
 * - **Mensajes:** `MessageCosts` (lo que cobra el proveedor: en WhatsApp los entregados; en los demás, los enviados) del
 *   mes en la zona del negocio, con lo archivado (`message_archive_daily`). Sin los ecos ni el historial de la app de
 *   WhatsApp Business, que Meta no cobra, ni lo que mandó otro asistente (`OtherAssistant::ELSEWHERE`). Todo es estimado.
 * - **Según Meta (0.80.0):** `wa_meta_costs`, lo que Meta dice que cobra por los mensajes, que `igr:whatsapp:costs` trae cada
 *   noche. Va junto al estimado y no lo reemplaza: el de hoy solo lo tiene el estimado.
 * - **Proyección:** solo en el mes en curso y desde el día `PROJECT_FROM_DAY`: lo gastado ÷ días que van × días del mes.
 *   De hoy cuenta solo la parte que ya pasó (`ran`, 0.84.0): el día 3 a las 8:00 van 2 días y un tercio, no 3.
 *
 * Lo de cada persona solo lo ve quien puede administrar el equipo (`$everyone`); los demás ven lo suyo, lo de los demás
 * junto y lo automático.
 */
final class ConsumptionReport
{
    /** Meses hacia atrás que se pueden elegir (el actual incluido). */
    public const MONTHS_BACK = 12;

    /** Meses en la historia. */
    public const HISTORY_MONTHS = 6;

    /** Desde qué día del mes se proyecta (antes, el ritmo engaña). */
    public const PROJECT_FROM_DAY = 3;

    public const MAX_PEOPLE = 50;

    /** Caché de un mes que ya cerró y del mes en curso (segundos). */
    private const CLOSED_TTL = 21600;

    private const OPEN_TTL = 300;

    public function __construct(private readonly AiMeter $meter, private readonly MessageCosts $costs, private readonly ExchangeRates $fx) {}

    /** El mes pedido (`Y-m`) si está entre los que se pueden elegir; si no, el actual. */
    public static function month(Workspace $workspace, ?string $month): string
    {
        $months = self::months($workspace);

        return $month !== null && in_array($month, $months, true) ? $month : $months[0];
    }

    /** @return list<string> del más reciente al más viejo */
    public static function months(Workspace $workspace): array
    {
        $now = CarbonImmutable::now(self::tz($workspace))->startOfMonth();
        $out = [];
        for ($i = 0; $i < self::MONTHS_BACK; $i++) {
            $out[] = $now->subMonthsNoOverflow($i)->format('Y-m');
        }

        return $out;
    }

    /**
     * @return array<string, mixed>
     */
    public function handle(Workspace $workspace, string $month, ?string $viewerId, bool $everyone): array
    {
        $tz = self::tz($workspace);
        $currency = strtoupper((string) ($workspace->currency ?: 'USD'));
        $start = CarbonImmutable::createFromFormat('!Y-m', $month, $tz) ?: CarbonImmutable::now($tz)->startOfMonth();
        $end = $start->addMonthNoOverflow();
        $now = CarbonImmutable::now($tz);
        $current = $now->format('Y-m') === $month;
        $days = $start->daysInMonth;
        $elapsed = $current ? $now->day : $days;
        $ran = $current ? self::ran($now) : (float) $days;
        $projects = $current && $elapsed >= self::PROJECT_FROM_DAY && $elapsed < $days;

        $ai = $this->ai($workspace, $start, $end, $currency, $viewerId, $everyone);
        $budget = $this->meter->budget($workspace->id);
        $ai['budget_usd'] = round($budget, 2);
        // 0.70.0: lo de la clave del negocio no cuenta para el tope del plan (lo paga el negocio en su proveedor).
        $platformSpent = max(0.0, $ai['spent_usd'] - $ai['own_usd']);
        $ai['pct'] = $budget > 0 ? (int) floor($platformSpent * 100 / $budget) : null;
        $ai['configured'] = AiAccess::platformPays();
        $ai['available'] = app(AiGateway::class)->available($workspace->id);
        $ai['reason'] = app(AiAvailability::class)->reason($workspace->id);
        $ai['projected_usd'] = $projects ? round($ai['spent_usd'] / $ran * $days, 2) : null;
        $ai['projected_local'] = $projects && $ai['spent_local'] !== null ? round($ai['spent_local'] / $ran * $days, 2) : null;
        $ai['budget_day'] = $projects ? self::budgetDay($platformSpent, $budget, $ran, $days) : null;
        $ai['platform_usd'] = round($platformSpent, 4);
        $ai['own']['projected_usd'] = $projects ? round($ai['own_usd'] / $ran * $days, 2) : null;

        $messaging = $this->messaging($workspace, $start, $end, $currency, ! $current);
        foreach ($messaging['channels'] as &$channel) {
            $channel['projected'] = $projects && $channel['cost'] !== null ? round($channel['cost'] / $ran * $days, 2) : null;
        }
        unset($channel);

        $calls = null;
        if (CallingAccount::platformOn()) {
            $calls = CallStats::outbound($workspace, $start->utc(), $end->utc());
            if ($calls['made'] === 0 && ! CallingAccount::anyEnabled($workspace->id)) {
                $calls = null;
            }
        }

        return [
            'month' => $month,
            'months' => self::months($workspace),
            'current' => $current,
            'days' => ['elapsed' => $elapsed, 'ran' => round($ran, 4), 'total' => $days],
            'currency' => $currency,
            'ai' => $ai,
            'whatsapp' => $this->withMeta($messaging['whatsapp'], $workspace, $month, $currency),
            'channels' => array_values($messaging['channels']),
            'calls' => $calls,
            'history' => $this->history($workspace, $start, $currency),
            'meta' => $this->costs->meta($currency),
        ];
    }

    /**
     * @return array{spent_usd: float, own_usd: float, own: array<string, mixed>, spent_local: float|null, requests: int, tokens_in: int, tokens_out: int, cache_read: int, cache_write: int, features: list<array<string, mixed>>, models: list<array<string, mixed>>, by_day: list<array{date: string, cost_usd: float}>, you: array<string, mixed>|null, others: array<string, mixed>|null, automatic: array<string, mixed>, people: list<array<string, mixed>>|null}
     */
    private function ai(Workspace $workspace, CarbonImmutable $start, CarbonImmutable $end, string $currency, ?string $viewerId, bool $everyone): array
    {
        $rows = DB::table('ai_usage')->where('workspace_id', $workspace->id)
            ->where('date', '>=', $start->toDateString())->where('date', '<', $end->toDateString())
            ->get(['date', 'feature', 'model', 'source', 'provider', 'requests', 'tokens_in', 'tokens_out', 'cache_read', 'cache_write', 'cost_usd']);
        $total = self::zero();
        $features = $models = $byDay = [];
        $local = 0.0;
        $own = 0.0;
        /** @var array<string, array{part: array{requests: int, tokens_in: int, tokens_out: int, cache_read: int, cache_write: int, cost_usd: float}, models: array<string, array{requests: int, tokens_in: int, tokens_out: int, cache_read: int, cache_write: int, cost_usd: float}>}> $ownBy */
        $ownBy = [];
        foreach ($rows as $r) {
            $part = self::part($r);
            $total = self::add($total, $part);
            if (($r->source ?? 'platform') === 'own') {
                $own += $part['cost_usd'];
                $provider = (string) ($r->provider ?? AiProviders::ANTHROPIC);
                $ownBy[$provider]['part'] = self::add($ownBy[$provider]['part'] ?? self::zero(), $part);
                $ownBy[$provider]['models'][(string) $r->model] = self::add($ownBy[$provider]['models'][(string) $r->model] ?? self::zero(), $part);
            }
            $features[(string) $r->feature] = self::add($features[(string) $r->feature] ?? self::zero(), $part);
            $models[(string) $r->model] = self::add($models[(string) $r->model] ?? self::zero(), $part);
            $day = substr((string) $r->date, 0, 10);
            $byDay[$day] = ($byDay[$day] ?? 0.0) + $part['cost_usd'];
        }
        foreach ($byDay as $day => $usd) {
            if ($local === null || $usd <= 0.0) {
                continue;
            }
            $converted = $this->fx->convert($usd, 'USD', $currency, $day);
            $local = $converted === null ? null : $local + $converted;
        }
        ksort($byDay);

        $people = DB::table('ai_usage_users')->where('workspace_id', $workspace->id)
            ->where('date', '>=', $start->toDateString())->where('date', '<', $end->toDateString())
            ->groupBy('user_id')
            ->selectRaw('user_id, SUM(requests) AS requests, SUM(tokens_in) AS tokens_in, SUM(tokens_out) AS tokens_out, SUM(cache_read) AS cache_read, SUM(cache_write) AS cache_write, SUM(cost_usd) AS cost_usd')
            ->orderByDesc('cost_usd')->get();
        $byPerson = [];
        $peopleTotal = self::zero();
        foreach ($people as $p) {
            $part = self::part($p);
            $byPerson[(string) $p->user_id] = $part;
            $peopleTotal = self::add($peopleTotal, $part);
        }
        $youPart = $viewerId !== null ? ($byPerson[$viewerId] ?? self::zero()) : null;
        $others = $youPart !== null ? self::minus($peopleTotal, $youPart) : $peopleTotal;
        $you = null;
        if ($youPart !== null && $viewerId !== null) {
            $mine = DB::table('ai_usage_users')->where('workspace_id', $workspace->id)->where('user_id', $viewerId)
                ->where('date', '>=', $start->toDateString())->where('date', '<', $end->toDateString())
                ->groupBy('feature')
                ->selectRaw('feature, SUM(requests) AS requests, SUM(tokens_in) AS tokens_in, SUM(tokens_out) AS tokens_out, SUM(cache_read) AS cache_read, SUM(cache_write) AS cache_write, SUM(cost_usd) AS cost_usd')
                ->orderByDesc('cost_usd')->get();
            $you = [...self::round($youPart), 'features' => $mine->map(fn (\stdClass $r) => ['feature' => (string) $r->feature, ...self::round(self::part($r))])->values()->all()];
        }

        $list = null;
        if ($everyone) {
            $names = User::query()->whereIn('id', array_keys($byPerson))->pluck('name', 'id')->all();
            $list = [];
            foreach (array_slice($byPerson, 0, self::MAX_PEOPLE, true) as $id => $part) {
                $list[] = [
                    'id' => PrefixedId::encode(User::ID_PREFIX, (string) $id),
                    'name' => isset($names[$id]) ? (string) $names[$id] : null,
                    'you' => $id === $viewerId,
                    ...self::round($part),
                ];
            }
        }

        return [
            'spent_usd' => round($total['cost_usd'], 4),
            // 0.70.0: la parte con la clave del negocio (la paga en su proveedor; no cuenta para el tope del plan).
            'own_usd' => round($own, 4),
            'spent_local' => $local === null ? null : round($local, 2),
            'requests' => $total['requests'],
            'tokens_in' => $total['tokens_in'],
            'tokens_out' => $total['tokens_out'],
            'cache_read' => $total['cache_read'],
            'cache_write' => $total['cache_write'],
            'features' => self::ranked($features, 'feature'),
            'models' => self::ranked($models, 'model'),
            'by_day' => array_map(fn (string $d, float $usd) => ['date' => $d, 'cost_usd' => round($usd, 4)], array_keys($byDay), array_values($byDay)),
            // 0.71.0: lo de la clave del negocio por proveedor y modelo, con el precio con que se calcula.
            'own' => self::own($ownBy, $workspace->settings),
            'you' => $you,
            'others' => $everyone ? null : self::round($others),
            'automatic' => self::round(self::minus($total, $peopleTotal)),
            'people' => $list,
        ];
    }

    /**
     * Lo que cobran los proveedores de los mensajes del mes, por canal y, en WhatsApp, por tipo y por número.
     *
     * @return array{channels: array<string, array<string, mixed>>, whatsapp: array<string, mixed>}
     */
    private function messaging(Workspace $workspace, CarbonImmutable $start, CarbonImmutable $end, string $currency, bool $closed): array
    {
        $key = "ws:{$workspace->id}:consumption:msg:{$start->format('Y-m')}:{$currency}";

        /** @var array{channels: array<string, array<string, mixed>>, whatsapp: array<string, mixed>} */
        return Cache::remember($key, $closed ? self::CLOSED_TTL : self::OPEN_TTL, function () use ($workspace, $start, $end, $currency): array {
            $live = $this->live($workspace, $start, $end);
            $archived = $this->archived($workspace, $start, $end);
            $costs = MessageCosts::merge(
                $this->costs->sum($live, $currency, "CONCAT(m.channel, '|', CASE WHEN m.as_chat = 1 THEN 'service' ELSE m.kind END, '|', COALESCE(m.channel_account_id, ''))"),
                $this->costs->sum($archived, $currency, "CONCAT(m.channel, '|', m.kind, '|')", archived: true),
            );
            $counts = [];
            // Lo que con el chat abierto salió como mensaje del chat (0.94.0) cuesta y se cuenta como uno.
            foreach ((clone $live)->selectRaw("m.channel, CASE WHEN m.as_chat = 1 THEN 'service' ELSE m.kind END AS billed, COALESCE(m.channel_account_id, '') AS account,
                    SUM(CASE WHEN m.channel = 'whatsapp' THEN (m.delivered_at IS NOT NULL OR m.status IN ('delivered', 'read'))
                    ELSE (m.sent_at IS NOT NULL OR m.status IN ('sent', 'delivered', 'read')) END) AS n")
                ->groupBy('m.channel', 'billed', 'account')->get() as $r) {
                $counts["{$r->channel}|{$r->billed}|{$r->account}"] = (int) $r->n;
            }
            foreach ((clone $archived)->selectRaw("m.channel, m.kind, SUM(CASE WHEN m.channel = 'whatsapp' THEN m.delivered ELSE m.sent END) AS n")
                ->groupBy('m.channel', 'm.kind')->get() as $r) {
                $k = "{$r->channel}|{$r->kind}|";
                $counts[$k] = ($counts[$k] ?? 0) + (int) $r->n;
            }

            $channels = $kinds = $accounts = [];
            foreach (array_unique([...array_keys($counts), ...array_keys($costs)]) as $k) {
                $k = (string) $k;
                if ($k === '') {
                    continue;
                }
                [$channel, $kind, $account] = array_pad(explode('|', $k, 3), 3, '');
                $n = $counts[$k] ?? 0;
                $cost = $costs[$k] ?? ['usd' => 0.0, 'local' => 0.0];
                $channels[$channel] = self::addCost($channels[$channel] ?? ['channel' => $channel], $n, $cost);
                if ($channel === 'whatsapp') {
                    $kinds[$kind] = self::addCost($kinds[$kind] ?? ['kind' => $kind], $n, $cost);
                    if ($account !== '') {
                        $accounts[$account] = self::addCost($accounts[$account] ?? ['account' => $account], $n, $cost);
                    }
                }
            }

            $wa = ChannelAccount::query()->withoutGlobalScopes()->where('workspace_id', $workspace->id)->where('channel', 'whatsapp')
                ->orderBy('created_at')->get();
            $numbers = [];
            foreach ($wa as $account) {
                $row = $accounts[$account->id] ?? ['messages' => 0, 'cost' => 0.0, 'cost_usd' => 0.0];
                $numbers[] = [
                    'id' => $account->publicId(),
                    'name' => (string) $account->display_name,
                    'identity' => ChannelAccountPresenter::displayIdentity($account->identity),
                    'provider' => (string) $account->provider,
                    'official' => $account->provider === 'meta_cloud',
                    'status' => (string) $account->status,
                    'messages' => $row['messages'],
                    'cost' => $row['cost'],
                    'cost_usd' => $row['cost_usd'],
                ];
            }
            usort($numbers, fn (array $a, array $b) => [$b['cost_usd'], $b['messages']] <=> [$a['cost_usd'], $a['messages']]);
            $order = ['marketing' => 0, 'utility' => 1, 'authentication' => 2, 'service' => 3, 'transactional' => 4];
            uksort($kinds, fn (string $a, string $b) => ($order[$a] ?? 9) <=> ($order[$b] ?? 9));

            return [
                'channels' => $channels,
                'whatsapp' => [
                    'connected' => $wa->isNotEmpty(),
                    'official' => $wa->contains(fn (ChannelAccount $a) => $a->provider === 'meta_cloud'),
                    'unofficial' => $wa->contains(fn (ChannelAccount $a) => $a->provider !== 'meta_cloud'),
                    'free_service' => WaRateCard::FREE_SERVICE_PER_NUMBER,
                    'by_kind' => array_values($kinds),
                    'numbers' => $numbers,
                ],
            ];
        });
    }

    /**
     * Lo que Meta dice que cobra por los mensajes del mes, junto (`by_meta`) y en cada número (`meta`), en la moneda del
     * negocio. `missing`: `cost` si Meta no muestra el costo y `rate` si falta la tasa de cambio. null si no se ha traído.
     *
     * @param  array<string, mixed>  $whatsapp
     * @return array<string, mixed>
     */
    private function withMeta(array $whatsapp, Workspace $workspace, string $month, string $currency): array
    {
        $rate = min($month.'-28', CarbonImmutable::now()->toDateString()); // la tasa del cierre del mes, o la de hoy
        $rows = [];
        $total = null;
        foreach (WaMetaCost::query()->withoutGlobalScopes()->where('workspace_id', $workspace->id)->where('month', $month)->get() as $row) {
            $cost = $row->cost === null || $row->currency === null ? null : $this->fx->convert($row->cost, $row->currency, $currency, $rate);
            $missing = $cost !== null ? null : ($row->cost === null || $row->currency === null ? 'cost' : 'rate');
            $rows[$row->phone] = ['cost' => $cost === null ? null : round($cost, 2), 'messages' => $row->messages];
            $total = [
                'cost' => $cost === null || ($total !== null && $total['cost'] === null) ? null : round(($total['cost'] ?? 0.0) + $cost, 2),
                'messages' => ($total['messages'] ?? 0) + $row->messages,
                'missing' => $total['missing'] ?? $missing,
                'synced_at' => max($total['synced_at'] ?? '', $row->synced_at->toIso8601String()),
            ];
        }
        $whatsapp['by_meta'] = $total;
        $whatsapp['numbers'] = array_map(fn (array $n): array => $n + ['meta' => $n['official'] ? ($rows[ChannelAccount::digits($n['identity']) ?? ''] ?? null) : null], $whatsapp['numbers']);

        return $whatsapp;
    }

    /**
     * El total de los últimos meses (el elegido y los anteriores): IA en USD y lo que cobran los mensajes.
     *
     * @return list<array{month: string, ai_usd: float, ai_own_usd: float, messages: float|null, messages_usd: float}>
     */
    private function history(Workspace $workspace, CarbonImmutable $start, string $currency): array
    {
        $first = $start->subMonthsNoOverflow(self::HISTORY_MONTHS - 1);
        $ai = DB::table('ai_usage')->where('workspace_id', $workspace->id)
            ->where('date', '>=', $first->toDateString())->where('date', '<', $start->addMonthNoOverflow()->toDateString())
            ->selectRaw("DATE_FORMAT(date, '%Y-%m') AS ym, SUM(cost_usd) AS cost, SUM(CASE WHEN source = 'own' THEN cost_usd ELSE 0 END) AS own")
            ->groupBy('ym')->get()->keyBy('ym');
        $current = CarbonImmutable::now(self::tz($workspace))->format('Y-m');
        $out = [];
        for ($i = 0; $i < self::HISTORY_MONTHS; $i++) {
            $month = $first->addMonthsNoOverflow($i);
            $ym = $month->format('Y-m');
            $msg = $this->messaging($workspace, $month, $month->addMonthNoOverflow(), $currency, $ym !== $current);
            $local = 0.0;
            $usd = 0.0;
            foreach ($msg['channels'] as $c) {
                $usd += (float) $c['cost_usd'];
                $local = $local === null || $c['cost'] === null ? null : $local + (float) $c['cost'];
            }
            $row = $ai->get($ym);
            $out[] = ['month' => $ym, 'ai_usd' => round((float) ($row->cost ?? 0), 4), 'ai_own_usd' => round((float) ($row->own ?? 0), 4),
                'messages' => $local === null ? null : round($local, 2), 'messages_usd' => round($usd, 4)];
        }

        return $out;
    }

    private function live(Workspace $workspace, CarbonImmutable $start, CarbonImmutable $end): Builder
    {
        return DB::table('messages as m')->where('m.workspace_id', $workspace->id)->where('m.direction', 'out')
            ->where('m.created_at', '>=', $start->utc())->where('m.created_at', '<', $end->utc())
            ->whereNotIn('m.source_type', OtherAssistant::ELSEWHERE);
    }

    private function archived(Workspace $workspace, CarbonImmutable $start, CarbonImmutable $end): Builder
    {
        return DB::table('message_archive_daily as m')->where('m.workspace_id', $workspace->id)->where('m.direction', 'out')
            ->where('m.date', '>=', $start->utc()->toDateString())->where('m.date', '<', $end->utc()->toDateString())
            ->whereNotIn('m.source_type', OtherAssistant::ELSEWHERE);
    }

    /**
     * Lo de la clave del negocio (0.71.0): por proveedor y modelo, si el costo es estimado (OpenAI y Gemini: su API no
     * lo dice) y con qué precio, y los modelos que se usaron sin precio conocido (su costo quedó en 0).
     *
     * @param  array<string, array{part: array{requests: int, tokens_in: int, tokens_out: int, cache_read: int, cache_write: int, cost_usd: float}, models: array<string, array{requests: int, tokens_in: int, tokens_out: int, cache_read: int, cache_write: int, cost_usd: float}>}>  $by
     * @param  array<string, mixed>|null  $settings
     * @return array{usd: float, estimated: bool, unpriced: list<array{provider: string, model: string}>, providers: list<array<string, mixed>>}
     */
    private static function own(array $by, ?array $settings): array
    {
        $providers = [];
        $unpriced = [];
        $usd = 0.0;
        $estimated = false;
        uasort($by, fn (array $a, array $b) => $b['part']['cost_usd'] <=> $a['part']['cost_usd']);
        foreach ($by as $provider => $row) {
            $provider = (string) $provider;
            $isEstimated = AiPrices::estimated($provider);
            $estimated = $estimated || $isEstimated;
            $usd += $row['part']['cost_usd'];
            $models = $row['models'];
            uasort($models, fn (array $a, array $b) => [$b['cost_usd'], $b['requests']] <=> [$a['cost_usd'], $a['requests']]);
            $list = [];
            foreach ($models as $model => $part) {
                $model = (string) $model;
                $price = $provider === AiProviders::OPENROUTER ? null : AiPrices::for($provider, $model, $settings);
                if ($isEstimated && $price === null && self::tokens($part) > 0) {
                    $unpriced[] = ['provider' => $provider, 'model' => $model];
                }
                $list[] = ['model' => $model, ...self::round($part), 'price' => $price];
            }
            $providers[] = ['provider' => $provider, 'label' => AiProviders::label($provider), 'estimated' => $isEstimated, ...self::round($row['part']), 'models' => $list];
        }

        return ['usd' => round($usd, 4), 'estimated' => $estimated, 'unpriced' => $unpriced, 'providers' => $providers];
    }

    /** @param array{requests: int, tokens_in: int, tokens_out: int, cache_read: int, cache_write: int, cost_usd: float} $part */
    private static function tokens(array $part): int
    {
        return $part['tokens_in'] + $part['tokens_out'] + $part['cache_read'] + $part['cache_write'];
    }

    /** Los días del mes que ya pasaron, con la parte de hoy que va (nunca cero). */
    public static function ran(CarbonImmutable $now): float
    {
        return max(1 / 24, $now->day - 1 + $now->secondsSinceMidnight() / 86400);
    }

    /**
     * El día del mes en que se llegaría al tope al ritmo que va, si es después de hoy y antes de que cierre.
     *
     * @param  float  $ran  los días que van, con la parte de hoy (`ran`)
     */
    public static function budgetDay(float $spent, float $budget, float $ran, int $days): ?int
    {
        if ($budget <= 0.0 || $spent <= 0.0 || $ran <= 0.0 || $spent >= $budget) {
            return null;
        }
        $day = (int) ceil($budget / ($spent / $ran));

        return $day > (int) ceil($ran) && $day <= $days ? $day : null;
    }

    private static function tz(Workspace $workspace): string
    {
        return $workspace->timezone ?: 'America/Bogota';
    }

    /**
     * @param  array<string, mixed>  $row
     * @param  array{usd: float, local: float|null}  $cost
     * @return array<string, mixed>
     */
    private static function addCost(array $row, int $messages, array $cost): array
    {
        $row['messages'] = ($row['messages'] ?? 0) + $messages;
        $row['cost_usd'] = round(($row['cost_usd'] ?? 0.0) + $cost['usd'], 4);
        $prev = array_key_exists('cost', $row) ? $row['cost'] : 0.0;
        $row['cost'] = $prev === null || $cost['local'] === null ? null : round((float) $prev + $cost['local'], 2);

        return $row;
    }

    /** @return array{requests: int, tokens_in: int, tokens_out: int, cache_read: int, cache_write: int, cost_usd: float} */
    private static function zero(): array
    {
        return ['requests' => 0, 'tokens_in' => 0, 'tokens_out' => 0, 'cache_read' => 0, 'cache_write' => 0, 'cost_usd' => 0.0];
    }

    /** @return array{requests: int, tokens_in: int, tokens_out: int, cache_read: int, cache_write: int, cost_usd: float} */
    private static function part(\stdClass $r): array
    {
        return [
            'requests' => (int) $r->requests, 'tokens_in' => (int) $r->tokens_in, 'tokens_out' => (int) $r->tokens_out,
            'cache_read' => (int) $r->cache_read, 'cache_write' => (int) $r->cache_write, 'cost_usd' => (float) $r->cost_usd,
        ];
    }

    /**
     * @param  array{requests: int, tokens_in: int, tokens_out: int, cache_read: int, cache_write: int, cost_usd: float}  $a
     * @param  array{requests: int, tokens_in: int, tokens_out: int, cache_read: int, cache_write: int, cost_usd: float}  $b
     * @return array{requests: int, tokens_in: int, tokens_out: int, cache_read: int, cache_write: int, cost_usd: float}
     */
    private static function add(array $a, array $b): array
    {
        foreach ($b as $k => $v) {
            $a[$k] += $v;
        }

        return $a;
    }

    /**
     * Lo de `$a` menos lo de `$b`, nunca bajo cero (el redondeo de cada fila puede dejar un residuo).
     *
     * @param  array{requests: int, tokens_in: int, tokens_out: int, cache_read: int, cache_write: int, cost_usd: float}  $a
     * @param  array{requests: int, tokens_in: int, tokens_out: int, cache_read: int, cache_write: int, cost_usd: float}  $b
     * @return array{requests: int, tokens_in: int, tokens_out: int, cache_read: int, cache_write: int, cost_usd: float}
     */
    private static function minus(array $a, array $b): array
    {
        foreach ($b as $k => $v) {
            $a[$k] = max(0, $a[$k] - $v);
        }
        $a['cost_usd'] = (float) $a['cost_usd'];

        return $a;
    }

    /**
     * @param  array{requests: int, tokens_in: int, tokens_out: int, cache_read: int, cache_write: int, cost_usd: float}  $a
     * @return array{requests: int, tokens_in: int, tokens_out: int, cache_read: int, cache_write: int, cost_usd: float}
     */
    private static function round(array $a): array
    {
        $a['cost_usd'] = round($a['cost_usd'], 4);

        return $a;
    }

    /**
     * @param  array<string, array{requests: int, tokens_in: int, tokens_out: int, cache_read: int, cache_write: int, cost_usd: float}>  $map
     * @return list<array<string, mixed>>
     */
    private static function ranked(array $map, string $label): array
    {
        uasort($map, fn (array $a, array $b) => $b['cost_usd'] <=> $a['cost_usd']);
        $out = [];
        foreach ($map as $key => $part) {
            $out[] = [$label => (string) $key, ...self::round($part)];
        }

        return $out;
    }
}
