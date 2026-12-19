<?php

declare(strict_types=1);

namespace App\Domain\Messaging\Calls\Queries;

use App\Domain\Messaging\Calls\Models\Call;
use App\Domain\Messaging\Calls\Support\CallCost;
use App\Domain\Messaging\Calls\Support\CallingAccount;
use App\Domain\Workspaces\Models\User;
use App\Domain\Workspaces\Models\Workspace;
use App\Domain\Workspaces\Support\BusinessHours;
use App\Support\Ids\PrefixedId;
use App\Support\Money\ExchangeRates;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Support\Facades\DB;

/**
 * **Las** cifras de las llamadas de WhatsApp de un periodo (0.35.0, docs/diseno/llamadas-whatsapp.md §5), para la
 * bandeja (Métricas), Resultados y la recomendación de llamadas perdidas:
 *
 * - `received`: las que entraron y ya terminaron o se contestaron (las que todavía suenan no cuentan).
 * - `answered`: las que contestó una persona (`answered_at`); `missed`: las que terminaron sin que nadie contestara
 *   (`missed`, `rejected` y `failed` sin contestar); `missed_rate` = perdidas ÷ (contestadas + perdidas).
 * - `answer_seconds`: lo que tardaron en contestar en promedio; `duration_seconds`: lo que duraron las contestadas que
 *   terminaron; `talk_seconds`: el total hablado.
 * - `by_person` (quién contestó y quién rechazó) y `by_day` (el día en la zona del negocio).
 * - `outbound` (0.36.0, las que hizo el negocio): `made`, `answered`, `talk_seconds` y `cost` en la moneda del espacio
 *   de trabajo: el real de Meta (`cost_minor` y `currency`) o, si no llegó, el estimado de `CallCost` con la duración y
 *   el país (`estimated` = true si alguna no tenía el real). Las que entran son gratis y no suman costo.
 *
 * Solo cifras, nunca el teléfono ni el nombre del cliente. Siempre filtrado por `workspace_id`.
 */
final class CallStats
{
    /** Tope de filas que se leen de un periodo (una bandeja muy grande no tumba la consulta). */
    public const MAX_ROWS = 20000;

    /**
     * Las cifras, o null si las llamadas no se ofrecen en ese espacio de trabajo (interruptor apagado o sin un número
     * con llamadas y sin llamadas en el periodo): así las pantallas no muestran una tarjeta de ceros.
     *
     * @return array<string, mixed>|null
     */
    public static function offered(Workspace $workspace, CarbonInterface $from, CarbonInterface $to): ?array
    {
        if (! CallingAccount::platformOn()) {
            return null;
        }
        $stats = self::handle($workspace, $from, $to);
        if ($stats['received'] === 0 && $stats['outbound']['made'] === 0 && ! CallingAccount::anyEnabled($workspace->id)) {
            return null;
        }

        return $stats;
    }

    /**
     * @return array{received: int, answered: int, missed: int, missed_rate: float|null, answer_seconds: int|null, duration_seconds: int|null, talk_seconds: int, by_person: list<array{id: string, name: string, answered: int, rejected: int, answer_seconds: int|null, duration_seconds: int|null, talk_seconds: int}>, by_day: list<array{date: string, received: int, answered: int, missed: int}>, outbound: array{made: int, answered: int, talk_seconds: int, cost: float|null, currency: string, estimated: bool, fx: array{currency: string, fx: array{rate: float|null, date: string|null, source: string|null, manual: bool, stale: bool}, attribution_url: string|null}|null}}
     */
    public static function handle(Workspace $workspace, CarbonInterface $from, CarbonInterface $to): array
    {
        $tz = BusinessHours::timezone($workspace);
        $rows = DB::table('calls')->where('workspace_id', $workspace->id)->where('direction', 'in')
            ->where('started_at', '>=', $from)->where('started_at', '<', $to)->where('status', '!=', Call::RINGING)
            ->orderBy('started_at')->limit(self::MAX_ROWS)
            ->get(['status', 'started_at', 'answered_at', 'duration_seconds', 'answered_by', 'rejected_by']);

        $answered = $missed = $talk = 0;
        $waits = $durations = [];
        $people = [];
        $days = [];
        foreach ($rows as $row) {
            $start = CarbonImmutable::parse((string) $row->started_at, 'UTC');
            $day = $start->setTimezone($tz)->toDateString();
            $days[$day] ??= ['date' => $day, 'received' => 0, 'answered' => 0, 'missed' => 0];
            $days[$day]['received']++;
            if ($row->answered_at !== null) {
                $answered++;
                $days[$day]['answered']++;
                $wait = max(0, (int) $start->diffInSeconds(CarbonImmutable::parse((string) $row->answered_at, 'UTC'), true));
                $waits[] = $wait;
                $user = (string) $row->answered_by;
                $people[$user] ??= self::person();
                $people[$user]['answered']++;
                $people[$user]['waits'][] = $wait;
                if ($row->duration_seconds !== null && $row->status !== Call::ANSWERED) {
                    $seconds = (int) $row->duration_seconds;
                    $durations[] = $seconds;
                    $talk += $seconds;
                    $people[$user]['durations'][] = $seconds;
                }

                continue;
            }
            $missed++;
            $days[$day]['missed']++;
            if ($row->rejected_by !== null) {
                $user = (string) $row->rejected_by;
                $people[$user] ??= self::person();
                $people[$user]['rejected']++;
            }
        }

        $names = $people === [] ? [] : User::query()->whereIn('id', array_keys($people))->pluck('name', 'id')->all();
        $byPerson = [];
        foreach ($people as $user => $p) {
            $byPerson[] = [
                'id' => PrefixedId::encode(User::ID_PREFIX, (string) $user),
                'name' => (string) ($names[$user] ?? ''),
                'answered' => $p['answered'],
                'rejected' => $p['rejected'],
                'answer_seconds' => self::avg($p['waits']),
                'duration_seconds' => self::avg($p['durations']),
                'talk_seconds' => array_sum($p['durations']),
            ];
        }
        usort($byPerson, fn (array $a, array $b) => [$b['answered'], $b['talk_seconds']] <=> [$a['answered'], $a['talk_seconds']]);
        ksort($days);

        return [
            'received' => $answered + $missed,
            'answered' => $answered,
            'missed' => $missed,
            'missed_rate' => $answered + $missed > 0 ? round($missed / ($answered + $missed), 4) : null,
            'answer_seconds' => self::avg($waits),
            'duration_seconds' => self::avg($durations),
            'talk_seconds' => $talk,
            'by_person' => $byPerson,
            'by_day' => array_values($days),
            'outbound' => self::outbound($workspace, $from, $to),
        ];
    }

    /**
     * Las llamadas que hizo el negocio (0.36.0). Las que todavía suenan no cuentan. `fx` (revisión 2026-12): la tasa y la
     * fuente que hay que citar si algún costo se pasó de otra moneda (el estimado va en dólares), o null.
     *
     * @return array{made: int, answered: int, talk_seconds: int, cost: float|null, currency: string, estimated: bool, fx: array{currency: string, fx: array{rate: float|null, date: string|null, source: string|null, manual: bool, stale: bool}, attribution_url: string|null}|null}
     */
    public static function outbound(Workspace $workspace, CarbonInterface $from, CarbonInterface $to): array
    {
        $currency = strtoupper((string) ($workspace->currency ?: 'USD'));
        $rows = DB::table('calls')->where('workspace_id', $workspace->id)->where('direction', 'out')
            ->where('started_at', '>=', $from)->where('started_at', '<', $to)->where('status', '!=', Call::RINGING)
            ->orderBy('started_at')->limit(self::MAX_ROWS)
            ->get(['status', 'started_at', 'answered_at', 'duration_seconds', 'country', 'cost_minor', 'currency']);
        $rates = app(ExchangeRates::class);
        $made = $answered = $talk = 0;
        $cost = 0.0;
        $estimated = $unknown = false;
        /** @var array<string, true> $converted monedas de origen que se pasaron a la del negocio */
        $converted = [];
        foreach ($rows as $row) {
            $made++;
            if ($row->answered_at === null) {
                continue;
            }
            $answered++;
            $seconds = $row->status === Call::ANSWERED ? 0 : (int) ($row->duration_seconds ?? 0);
            $talk += $seconds;
            $day = CarbonImmutable::parse((string) $row->started_at, 'UTC')->toDateString();
            if ($row->cost_minor !== null && is_string($row->currency) && $row->currency !== '') {
                $amount = $rates->convert(CallCost::major((int) $row->cost_minor, $row->currency), $row->currency, $currency, $day);
                $source = strtoupper($row->currency);
            } else {
                $usd = CallCost::estimateUsd($row->country !== null ? (string) $row->country : null, $seconds);
                $amount = $usd === null ? null : $rates->convert($usd, 'USD', $currency, $day);
                $source = 'USD';
                $estimated = true;
            }
            if ($amount === null) {
                $unknown = true;

                continue;
            }
            $converted[$source] = true;
            $cost += $amount;
        }

        return [
            'made' => $made,
            'answered' => $answered,
            'talk_seconds' => $talk,
            'cost' => $answered === 0 ? 0.0 : ($unknown && $cost === 0.0 ? null : round($cost, CallCost::decimals($currency))),
            'currency' => $currency,
            'estimated' => $estimated || $unknown,
            'fx' => $rates->conversionMeta(array_map(fn ($c) => (string) $c, array_keys($converted)), $currency),
        ];
    }

    /** @return array{answered: int, rejected: int, waits: list<int>, durations: list<int>} */
    private static function person(): array
    {
        return ['answered' => 0, 'rejected' => 0, 'waits' => [], 'durations' => []];
    }

    /** @param  list<int>  $values */
    private static function avg(array $values): ?int
    {
        return $values === [] ? null : (int) round(array_sum($values) / count($values));
    }
}
