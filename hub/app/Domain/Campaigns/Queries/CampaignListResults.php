<?php

declare(strict_types=1);

namespace App\Domain\Campaigns\Queries;

use App\Analytics\Semantic\HistoryStart;
use App\Analytics\Semantic\MetricQueryRunner;
use App\Domain\Agency\Queries\MoneyGenerated;
use App\Domain\Campaigns\Models\Campaign;
use App\Domain\Commerce\Support\CurrencyChange;
use App\Domain\Messaging\Queries\ReplySales;
use App\Domain\Workspaces\Models\Workspace;
use App\Support\Tenancy\RedisKey;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

/**
 * El dinero y las respuestas de cada campaña para la lista (0.28.0, revisión de módulos M6; modulos.md M10): lo que
 * vendió cada una en toda su vida con la regla de MoneyGenerated (`forSources`: la misma de Resultados, cada venta una
 * sola vez), cuántos respondieron y lo que se vendió después en el chat (ReplySales). Arriba, el total del mes: el
 * dinero del módulo de campañas de MoneyGenerated (el mismo número de Resultados para el mes) y las respuestas y ventas
 * en el chat de los mensajes que salieron en el mes. Pocas consultas en total, sin importar cuántas campañas haya.
 *
 * Desde la 0.84.0 solo se calculan las de la página, en lote, y lo pesado (a quién le llegó y quién respondió) se guarda
 * por campaña: una cerrada (terminó y ya pasó la ventana para responder y comprar) unas horas, porque casi no cambia; una
 * reciente, cinco minutos; la que se está enviando, nada. Las ventas por el enlace se leen siempre.
 *
 * @phpstan-type Heavy array{recipients: int|null, sent: int|null, delivery: array{sent: int, delivered: int, read: int, opened: int, clicked: int},
 *     replies: array{replied: int, chat_sales: array{revenue: string, orders: int}}}
 */
final class CampaignListResults
{
    private const RECENT_SECONDS = 300;

    private const CLOSED_SECONDS = 21_600;

    /** Se cuentan al momento: la persona está mirando cómo avanza. */
    private const LIVE = [Campaign::PREPARING, Campaign::SENDING];

    public function __construct(private readonly MoneyGenerated $money, private readonly ReplySales $replies, private readonly CampaignListDetails $details) {}

    /**
     * Las cifras de las campañas que ya empezaron.
     *
     * @param  iterable<Campaign>  $campaigns  las de la página
     * @return array<string, array{recipients: int|null, sent: int|null,
     *     money: array{revenue: string, orders: int, replied: int, chat_sales: array{revenue: string, orders: int}},
     *     delivery: array{sent: int, delivered: int, read: int, opened: int, clicked: int}}>
     */
    public function figures(Workspace $workspace, iterable $campaigns, ?CarbonImmutable $now = null): array
    {
        $now ??= CarbonImmutable::now();
        $days = MoneyGenerated::clickDays($workspace);
        $started = [];
        $keys = [];
        foreach ($campaigns as $campaign) {
            if ($campaign->started_at === null) {
                continue;
            }
            $started[(string) $campaign->id] = $campaign;
            if (config('igr.analytics.cache', true) && ! in_array($campaign->status, self::LIVE, true)) {
                $keys[(string) $campaign->id] = RedisKey::for((string) $workspace->id, 'campaigns:figures:'.$campaign->id.':'.$campaign->status
                    .':'.($campaign->updated_at?->getTimestamp() ?? 0).':'.$days.CurrencyChange::stamp($workspace));
            }
        }
        if ($started === []) {
            return [];
        }
        $heavy = $this->saved($keys);
        $missing = array_diff_key($started, $heavy);
        foreach ($missing === [] ? [] : $this->compute($workspace, $missing) as $id => $row) {
            $heavy[$id] = $row;
            if (isset($keys[$id])) {
                // Con un poco de azar para que no se venzan todas a la vez.
                Cache::put($keys[$id], $row, self::closed($missing[$id], $days, $now) ? self::CLOSED_SECONDS + random_int(0, 3_600) : self::RECENT_SECONDS);
            }
        }
        $sales = $this->money->forSources($workspace, 'campaigns', array_keys($started));
        $out = [];
        foreach (array_keys($started) as $id) {
            $row = $heavy[$id];
            $out[$id] = [
                'recipients' => $row['recipients'],
                'sent' => $row['sent'],
                'money' => ($sales[$id] ?? ['revenue' => '0.00', 'orders' => 0]) + $row['replies'],
                'delivery' => $row['delivery'],
            ];
        }

        return $out;
    }

    /**
     * El total del mes y el del mismo tramo del mes anterior (0.61.0): para comparar sin dar rojo a mitad de mes.
     *
     * @return array{month: array{from: string, to: string, revenue: string, orders: int, replied: int, chat_sales: array{revenue: string, orders: int}},
     *     window_days: int,
     *     previous: array{from: string, to: string, revenue: string, orders: int, replied: int, chat_sales: array{revenue: string, orders: int}}|null,
     *     sent: array{month: int, previous: int}}
     */
    public function month(Workspace $workspace, ?CarbonImmutable $now = null): array
    {
        [$from, $to] = MoneyGenerated::month($workspace, $now ?? CarbonImmutable::now());
        [$prevFrom, $prevTo] = MoneyGenerated::sameStretchLastMonth($workspace, $now);
        $zero = ['revenue' => '0.00', 'orders' => 0];
        /** @var array{revenue: string, orders: int} $module */
        $module = MetricQueryRunner::remember($workspace, 'campaigns:money:'.$from->toDateString(),
            fn () => $this->money->bySource($workspace, $from, $to)['modules']['campaigns'] ?? $zero);
        /** @var array{revenue: string, orders: int} $prevModule */
        $prevModule = MetricQueryRunner::rememberHourly($workspace, 'campaigns:money:'.MoneyGenerated::stretchKey($prevFrom, $prevTo),
            fn () => $this->money->bySource($workspace, $prevFrom, $prevTo)['modules']['campaigns'] ?? $zero);
        $sends = MetricQueryRunner::remember($workspace, 'campaigns:sends:'.$from->toDateString(), fn () => $this->sends($workspace, $from, $to));
        $prevSends = MetricQueryRunner::rememberHourly($workspace, 'campaigns:sends:'.MoneyGenerated::stretchKey($prevFrom, $prevTo),
            fn () => $this->sends($workspace, $prevFrom, $prevTo));

        return [
            'month' => ['from' => $from->toDateString(), 'to' => $to->subDay()->toDateString(), 'revenue' => $module['revenue'], 'orders' => $module['orders']] + $sends['replies'],
            'window_days' => MoneyGenerated::clickDays($workspace),
            // Null si el negocio casi no existía en ese tramo (0.84.0): un porcentaje contra eso no dice nada.
            'previous' => HistoryStart::covers(HistoryStart::of($workspace), $prevFrom, $prevTo)
                ? ['from' => $prevFrom->toDateString(), 'to' => $prevTo->toDateString(), 'revenue' => $prevModule['revenue'], 'orders' => $prevModule['orders']] + $prevSends['replies'] : null,
            'sent' => ['month' => $sends['sent'], 'previous' => $prevSends['sent']],
        ];
    }

    /** Terminó y ya pasó el tiempo para responder y, después, para comprar en el chat: sus cifras casi no cambian. */
    private static function closed(Campaign $campaign, int $days, CarbonImmutable $now): bool
    {
        $end = $campaign->finished_at ?? $campaign->started_at;

        return $end !== null && in_array($campaign->status, [Campaign::SENT, Campaign::CANCELLED], true)
            && CarbonImmutable::instance($end)->addDays(2 * $days + 1)->lessThan($now);
    }

    /**
     * Lo que ya está guardado de cada campaña.
     *
     * @param  array<string, string>  $keys
     * @return array<string, Heavy>
     */
    private function saved(array $keys): array
    {
        $saved = $keys === [] ? [] : Cache::many(array_values($keys));
        $out = [];
        foreach ($keys as $id => $key) {
            if (is_array($saved[$key] ?? null)) {
                /** @var Heavy $row */
                $row = $saved[$key];
                $out[$id] = $row;
            }
        }

        return $out;
    }

    /**
     * Lo pesado, en lote para las que no están guardadas.
     *
     * @param  non-empty-array<string, Campaign>  $campaigns
     * @return array<string, Heavy>
     */
    private function compute(Workspace $workspace, array $campaigns): array
    {
        $ids = array_map(strval(...), array_keys($campaigns));
        // Desde un día antes de la primera: nada de lo suyo es anterior.
        $since = CarbonImmutable::createFromTimestampUTC(min(array_map(fn (Campaign $c) => $c->started_at?->getTimestamp() ?? 0, $campaigns)))->subDay();
        // Destinatarios reales (sin el grupo de control) y enviados.
        $counts = DB::table('campaign_recipients')->where('workspace_id', $workspace->id)->whereIn('campaign_id', $ids)->groupBy('campaign_id')
            ->selectRaw("campaign_id, SUM(CASE WHEN is_holdout = 0 THEN 1 ELSE 0 END) AS recipients, SUM(CASE WHEN status = 'sent' THEN 1 ELSE 0 END) AS sent")
            ->get()->keyBy('campaign_id');
        $delivery = $this->details->delivery($workspace, $ids, $since);
        $replies = $this->replies->handle($workspace, 'campaign', $ids)['sources'];
        $out = [];
        foreach ($ids as $id) {
            $out[$id] = [
                'recipients' => isset($counts[$id]) ? (int) $counts[$id]->recipients : null,
                'sent' => isset($counts[$id]) ? (int) $counts[$id]->sent : null,
                'delivery' => $delivery[$id],
                'replies' => $replies[$id],
            ];
        }

        return $out;
    }

    /**
     * Lo que salió en el tramo, quiénes respondieron y lo que se vendió después en el chat: solo se miran las campañas que
     * estaban saliendo en él, no las de toda la historia.
     *
     * @return array{replies: array{replied: int, chat_sales: array{revenue: string, orders: int}}, sent: int}
     */
    private function sends(Workspace $workspace, CarbonImmutable $from, CarbonImmutable $to): array
    {
        $ids = array_values(array_map(strval(...), DB::table('campaigns')->where('workspace_id', $workspace->id)
            ->where('started_at', '<', $to->utc())
            ->where(fn ($q) => $q->whereNull('finished_at')->orWhere('finished_at', '>=', $from->utc()->subDay()))
            ->pluck('id')->all()));

        return [
            'replies' => $this->replies->handle($workspace, 'campaign', $ids, $from, $to)['total'],
            'sent' => $this->details->sentBetween($workspace, $ids, $from, $to),
        ];
    }
}
