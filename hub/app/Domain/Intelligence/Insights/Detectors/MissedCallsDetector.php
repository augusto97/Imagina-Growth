<?php

declare(strict_types=1);

namespace App\Domain\Intelligence\Insights\Detectors;

use App\Domain\Agency\Queries\MoneyGenerated;
use App\Domain\Contacts\Support\ContactRelationship;
use App\Domain\Intelligence\Insights\Detector;
use App\Domain\Intelligence\Insights\InsightCandidate;
use App\Domain\Intelligence\Insights\Money;
use App\Domain\Intelligence\Insights\Support\Impact;
use App\Domain\Intelligence\Insights\Support\InsightActions;
use App\Domain\Intelligence\Insights\Support\Term;
use App\Domain\Messaging\Calls\Models\Call;
use App\Domain\Messaging\Calls\Support\CallingAccount;
use App\Domain\Workspaces\Models\Workspace;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * #29 Sube el porcentaje de llamadas perdidas (0.35.0, docs/diseno/llamadas-whatsapp.md §6): de las llamadas de
 * WhatsApp que entraron en los últimos 7 días, cuántas nadie contestó (nadie disponible, fuera de horario, se acabó el
 * tiempo, la rechazaron o el cliente colgó antes), frente a las 4 semanas anteriores. Sin base suficiente, solo cuando
 * se pierde la mitad o más. Dinero en juego = llamadas perdidas × cuántos de los que hablaron con el equipo compraron
 * en 90 días × la venta promedio de esos (redonda; las ventas `conversations` de `MoneyGenerated`); sin esa base, solo
 * el conteo.
 */
final class MissedCallsDetector implements Detector
{
    private const MIN_CALLS = 5;

    private const MIN_MISSED = 3;

    /** Llamadas de las 4 semanas anteriores que hacen falta para comparar. */
    private const MIN_BASE = 10;

    /** Puntos que tiene que subir el porcentaje frente a la base. */
    private const MIN_RISE = 0.15;

    /** Sin base: el porcentaje que ya es un problema por sí solo. */
    private const HIGH_RATE = 0.5;

    /** Llamadas contestadas que hacen falta para estimar cuántos compran. */
    private const MIN_ANSWERED = 10;

    public function __construct(private readonly ChatSignals $chats) {}

    public function key(): string
    {
        return 'calls_missed';
    }

    public function detect(Workspace $workspace, CarbonImmutable $now): array
    {
        if (! CallingAccount::platformOn()) {
            return [];
        }
        $recent = $this->calls($workspace, $now->subDays(7), $now);
        $missed = array_values(array_filter($recent, fn (array $c) => $c['answered_at'] === null));
        if (count($recent) < self::MIN_CALLS || count($missed) < self::MIN_MISSED) {
            return [];
        }
        $rate = count($missed) / count($recent);
        $base = $this->calls($workspace, $now->subDays(35), $now->subDays(7));
        $baseMissed = count(array_filter($base, fn (array $c) => $c['answered_at'] === null));
        $baseRate = count($base) >= self::MIN_BASE ? $baseMissed / count($base) : null;
        if ($baseRate !== null ? $rate - $baseRate < self::MIN_RISE : $rate < self::HIGH_RATE) {
            return [];
        }

        // Por qué se perdieron (en palabras en la SPA): nadie disponible, fuera de horario, tiempo, rechazo o el cliente colgó.
        $reasons = [];
        foreach ($missed as $call) {
            $reason = $call['end_reason'] ?? 'unknown';
            $reasons[$reason] = ($reasons[$reason] ?? 0) + 1;
        }
        arsort($reasons);

        // La base del dinero: de las llamadas contestadas de 90 días, cuántas personas compraron después.
        $days = MoneyGenerated::clickDays($workspace);
        $from = $now->subDays(97);
        $sales = $this->chats->salesByContact($workspace, $from, $now);
        $answered = ['calls' => 0, 'buyers' => 0, 'amount' => 0.0];
        foreach ($this->calls($workspace, $from, $now->subDays(7)) as $call) {
            if ($call['answered_at'] === null || $call['contact_id'] === null) {
                continue;
            }
            $answered['calls']++;
            $bought = ChatSignals::boughtAfter($sales, $call['contact_id'], $call['started_at'], $days);
            if ($bought !== null) {
                $answered['buyers']++;
                $answered['amount'] += $bought;
            }
        }
        $formula = null;
        if ($answered['calls'] >= self::MIN_ANSWERED && $answered['buyers'] > 0) {
            $formula = Impact::of(
                new Term(__('llamadas perdidas'), count($missed), 'count'),
                new Term(__('de compra de quienes hablaron con tu equipo'), round($answered['buyers'] / $answered['calls'], 4), 'rate'),
                new Term(__('de venta promedio de esas personas (redondo)'), ChatSignals::round($answered['amount'] / $answered['buyers']), 'money'),
            );
        }
        $top = (string) array_key_first($reasons);

        return [new InsightCandidate(
            fingerprint: 'week',
            severity: $rate >= self::HIGH_RATE ? 'warning' : 'opportunity',
            title: $baseRate !== null
                ? __('Esta semana se perdieron :rate de las llamadas de WhatsApp; antes, :before', ['rate' => Money::percent($rate, 0), 'before' => Money::percent($baseRate, 0)])
                : __('Esta semana se perdieron :n de :total llamadas de WhatsApp', ['n' => Money::number(count($missed)), 'total' => Money::number(count($recent))]),
            facts: ['calls' => count($recent), 'missed' => count($missed), 'missed_rate' => round($rate, 4),
                'base_calls' => count($base), 'base_missed' => $baseMissed, 'base_rate' => $baseRate !== null ? round($baseRate, 4) : null,
                'reasons' => $reasons, 'answered_calls' => $answered['calls'], 'answered_buyers' => $answered['buyers'], 'window_days' => 7],
            assumptions: [$formula !== null
                ? __('Estimación: :formula. Usa cuántos de los que hablaron con tu equipo compraron; no es una promesa.', ['formula' => $formula->text($workspace->currency)])
                : __('Cada llamada perdida queda en su chat esperando respuesta: devolverle el mensaje pronto ayuda a no perder la venta.')],
            action: $this->action($top),
            periodStart: $now->subDays(7)->toDateString(),
            periodEnd: $now->toDateString(),
            formula: $formula,
            magnitude: (float) count($missed),
        )];
    }

    /**
     * Fuera de horario: revisar el horario (es el de Tu negocio); nadie disponible o se acabó el tiempo: quién contesta.
     *
     * @return array{label: string, to: string, also: array{label: string, to: string}}
     */
    private function action(string $reason): array
    {
        $also = InsightActions::link(__('Ver las cifras de llamadas'), 'bandeja?tab=metricas');

        return match ($reason) {
            'out_of_hours' => ['label' => __('Revisa tu horario de atención'), 'to' => 'ajustes', 'also' => $also],
            'no_one_available', 'timeout' => ['label' => __('Revisa quién contesta llamadas'), 'to' => 'equipo', 'also' => $also],
            default => ['label' => __('Ver los chats que esperan'), 'to' => 'bandeja', 'also' => $also],
        };
    }

    /**
     * Las llamadas entrantes ya terminadas del periodo (solo de clientes o posibles clientes).
     *
     * @return list<array{contact_id: string|null, started_at: CarbonImmutable, answered_at: string|null, end_reason: string|null}>
     */
    private function calls(Workspace $workspace, CarbonImmutable $from, CarbonImmutable $to): array
    {
        $query = DB::table('calls')->where('workspace_id', $workspace->id)->where('direction', 'in')
            ->where('status', '!=', Call::RINGING)->where('started_at', '>=', $from->utc())->where('started_at', '<', $to->utc());
        ContactRelationship::onlyBusiness($query);

        return array_values(array_map(fn ($r) => [
            'contact_id' => $r->contact_id !== null ? (string) $r->contact_id : null,
            'started_at' => CarbonImmutable::parse((string) $r->started_at, 'UTC'),
            'answered_at' => $r->answered_at !== null ? (string) $r->answered_at : null,
            'end_reason' => $r->end_reason !== null ? (string) $r->end_reason : null,
        ], $query->limit(5000)->get(['contact_id', 'started_at', 'answered_at', 'end_reason'])->all()));
    }
}
