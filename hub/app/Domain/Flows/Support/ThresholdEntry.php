<?php

declare(strict_types=1);

namespace App\Domain\Flows\Support;

use App\Domain\Campaigns\Support\WaRateCard;
use App\Domain\Flows\Console\DateTriggersCommand;
use App\Domain\Flows\Graph\NodeTypes;
use App\Domain\Flows\Library\LibraryCatalog;
use App\Domain\Flows\Models\Flow;
use App\Domain\Workspaces\Models\Workspace;
use App\Support\Money\ExchangeRates;
use Carbon\CarbonImmutable;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

/**
 * A quién mete una automatización por umbral (modulos.md M09). Al activarla entraban de golpe todos los que ya lo cumplían
 * sin decir cuántos (0.78.0): `estimate` lo dice antes, con lo que costaría en WhatsApp, y «Solo quienes lo cumplan desde
 * ahora» (`skipCurrent`) deja a los de hoy en `flow_threshold_skips` hasta que dejen de cumplirlo (`release`).
 */
final class ThresholdEntry
{
    private const OPERATORS = ['gte' => '>=', 'gt' => '>', 'lte' => '<=', 'lt' => '<'];

    public function __construct(private readonly ExchangeRates $fx) {}

    /**
     * Quienes entrarían ahora: lo cumplen, no han entrado y no se dejaron por fuera. null si el disparador no es un umbral.
     *
     * @param  array<string, mixed>  $trigger
     */
    public static function candidates(Flow $flow, array $trigger): ?Builder
    {
        $metric = (string) ($trigger['metric'] ?? '');
        if (($trigger['type'] ?? null) !== 'threshold' || ! in_array($metric, DateTriggersCommand::METRICS, true) || ! is_numeric($trigger['value'] ?? null)) {
            return null;
        }

        return DB::table('contacts')->where('contacts.workspace_id', $flow->workspace_id)->whereNull('contacts.merged_into_id')
            ->where('contacts.'.$metric, self::OPERATORS[$trigger['operator'] ?? 'gte'] ?? '>=', (float) $trigger['value'])
            // Usa el índice único (flow_id, trigger_key).
            ->whereNotExists(fn (Builder $q) => $q->selectRaw('1')->from('flow_runs as fr')->where('fr.workspace_id', $flow->workspace_id)->where('fr.flow_id', $flow->id)
                ->whereRaw("fr.trigger_key = CONCAT('threshold:', contacts.id)"))
            ->whereNotExists(fn (Builder $q) => $q->selectRaw('1')->from('flow_threshold_skips as sk')->where('sk.flow_id', $flow->id)->whereColumn('sk.contact_id', 'contacts.id'));
    }

    /**
     * Cuántas personas entrarían hoy y, si la automatización escribe por WhatsApp, lo que cobraría Meta por un mensaje a cada
     * una que lo aceptó. null si no es por umbral o si hoy no entra nadie.
     *
     * @param  array<string, mixed>  $trigger
     * @param  array<string, mixed>  $graph
     * @return array{people: int, whatsapp: int, whatsapp_cost: array{usd: float, local: float|null, currency: string, fx: array<string, mixed>|null}|null}|null
     */
    public function estimate(Workspace $workspace, Flow $flow, array $trigger, array $graph): ?array
    {
        $people = self::candidates($flow, $trigger)?->count() ?? 0;
        if ($people === 0) {
            return null;
        }
        $out = ['people' => $people, 'whatsapp' => 0, 'whatsapp_cost' => null];
        if (! in_array('whatsapp', LibraryCatalog::channels($graph), true)) {
            return $out;
        }
        $utility = collect((array) ($graph['nodes'] ?? []))->where('type', NodeTypes::SEND_WHATSAPP)->every(fn ($n) => ($n['config']['kind'] ?? 'marketing') !== 'marketing');
        $now = CarbonImmutable::now();
        $usd = 0.0;
        $rows = self::candidates($flow, $trigger)?->when(! $utility, fn (Builder $q) => $q->whereExists(fn (Builder $c) => $c->selectRaw('1')->from('contact_consents as cr')
            ->whereColumn('cr.contact_id', 'contacts.id')->where('cr.workspace_id', $workspace->id)->where('cr.channel', 'whatsapp')->where('cr.purpose', 'marketing')->where('cr.status', 'granted')))
            ->selectRaw("UPPER(COALESCE(NULLIF(contacts.country, ''), ?)) AS to_country, COUNT(*) AS n", [$workspace->country ?: 'CO'])->groupBy('to_country')->get() ?? [];
        foreach ($rows as $row) {
            $out['whatsapp'] += (int) $row->n;
            $usd += (int) $row->n * (WaRateCard::rate((string) $row->to_country, $utility ? 'utility' : 'marketing', $now) ?? 0.0);
        }
        $currency = (string) ($workspace->currency ?: 'USD');
        $rate = $this->fx->perUsd($currency, $now);

        return ['whatsapp_cost' => ['usd' => round($usd, 4), 'local' => $rate !== null ? round($usd * $rate, 2) : null, 'currency' => $currency,
            'fx' => $rate !== null ? $this->fx->conversionMeta(['USD'], $currency) : null]] + $out;
    }

    /** «Solo quienes lo cumplan desde ahora»: deja por fuera a quienes ya lo cumplen. Devuelve cuántos. */
    public static function skipCurrent(Flow $flow): int
    {
        $candidates = self::candidates($flow, (array) $flow->trigger);

        return $candidates === null ? 0 : DB::table('flow_threshold_skips')->insertOrIgnoreUsing(['workspace_id', 'flow_id', 'contact_id'],
            $candidates->selectRaw('contacts.workspace_id, ?, contacts.id', [$flow->id]));
    }

    /** Quien dejó de cumplirlo vuelve a contar: si lo cumple otra vez, entra. Sin umbral, no queda nadie por fuera. */
    public static function release(Flow $flow): void
    {
        $skips = DB::table('flow_threshold_skips')->where('flow_threshold_skips.flow_id', $flow->id);
        $trigger = (array) $flow->trigger;
        $metric = (string) ($trigger['metric'] ?? '');
        if (($trigger['type'] ?? null) === 'threshold' && in_array($metric, DateTriggersCommand::METRICS, true) && is_numeric($trigger['value'] ?? null)) {
            $skips->whereNotExists(fn (Builder $q) => $q->selectRaw('1')->from('contacts')->whereColumn('contacts.id', 'flow_threshold_skips.contact_id')
                ->where('contacts.'.$metric, self::OPERATORS[$trigger['operator'] ?? 'gte'] ?? '>=', (float) $trigger['value']));
        }
        $skips->delete();
    }

    /** Que entren todos: se olvida a quienes se habían dejado por fuera. */
    public static function clear(Flow $flow): void
    {
        DB::table('flow_threshold_skips')->where('flow_id', $flow->id)->delete();
    }
}
