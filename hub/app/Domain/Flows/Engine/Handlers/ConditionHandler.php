<?php

declare(strict_types=1);

namespace App\Domain\Flows\Engine\Handlers;

use App\Domain\Flows\Engine\NodeHandler;
use App\Domain\Flows\Engine\Outcome;
use App\Domain\Flows\Engine\RunState;
use App\Domain\Flows\Graph\Durations;
use App\Domain\Flows\Graph\Filters;
use App\Domain\Flows\Says\FlowPhrases;
use App\Domain\Flows\Says\SaysCondition;
use App\Domain\Flows\Support\FlowDates;
use App\Domain\Flows\Support\TriggerQuote;
use App\Domain\Segments\Compiler\CompileContext;
use App\Domain\Segments\Compiler\SegmentCompiler;

/**
 * Condición por atributo, comportamiento o predicción (el mismo AST de los
 * segmentos, evaluado solo para el contacto), sobre los datos del disparador
 * (`mode: context`, p. ej. la respuesta por botón) o sobre cuánto falta para
 * una fecha (`mode: date`: «¿faltan más de 48 horas para la cita?», FlowDates;
 * sin fecha o con la cita inactiva, `no`). Sale por `yes` o `no`. Desde la 0.93.0,
 * también por lo que dijo la persona (`mode: says`, SaysCondition).
 */
final class ConditionHandler implements NodeHandler
{
    public function __construct(private readonly SegmentCompiler $compiler, private readonly SaysCondition $says) {}

    public function handle(RunState $state, array $node): Outcome
    {
        $config = $node['config'];
        if (($config['mode'] ?? 'segment') === FlowPhrases::TYPE) {
            $said = $this->says->ask($state, (string) ($config['phrase'] ?? ''));

            return $said instanceof Outcome ? $said : $this->outcome($said['ok'], $config, $said['details']);
        }
        if (($config['mode'] ?? 'segment') === 'context') {
            $data = (array) ($state->run->context ?? []);
            $ok = Filters::matches([['prop' => $config['path'] ?? '', 'operator' => $config['operator'] ?? 'eq', 'value' => $config['value'] ?? null]], $data);

            return $this->outcome($ok, $config);
        }
        if (($config['mode'] ?? 'segment') === 'date') {
            $anchor = FlowDates::anchor($state, $config);
            $ok = $anchor['state'] === 'ok' && $anchor['at'] !== null
                && $anchor['at']->getTimestamp() - $state->now->getTimestamp() > (Durations::seconds($config['offset'] ?? null) ?? 0);

            return $this->outcome($ok, $config);
        }
        // «Su lead sigue abierto», de «Cotización sin respuesta» (0.92.0): con una cotización del chat lo que cuenta es si sigue esperando
        // respuesta, porque puede no tener lead.
        $quote = self::asksOpenLead((array) ($config['definition'] ?? [])) ? TriggerQuote::open($state->run) : null;
        if ($quote !== null) {
            return $this->outcome($quote, $config);
        }
        $ctx = CompileContext::forContact($state->workspace, $state->run->contact_id);
        try {
            $ok = $this->compiler->query((array) ($config['definition'] ?? []), $ctx)->exists();
        } finally {
            $ctx->cleanup();
        }

        return $this->outcome($ok, $config);
    }

    /** @param  array<mixed>  $definition */
    private static function asksOpenLead(array $definition): bool
    {
        $all = array_values((array) ($definition['conditions'] ?? []));
        $only = (array) ($all[0] ?? []);

        return count($all) === 1 && [$only['type'] ?? null, $only['field'] ?? null, $only['operator'] ?? null] === ['lead', 'has_open_lead', 'is_true'];
    }

    /**
     * Con `exit_if_no` la condición es un filtro de entrada: si no se cumple el run
     * sale con motivo `filter`, que no cuenta para la reentrada.
     *
     * @param  array<string, mixed>  $config
     * @param  array<string, mixed>  $details
     */
    private function outcome(bool $ok, array $config, array $details = []): Outcome
    {
        if (! $ok && ! empty($config['exit_if_no'])) {
            return Outcome::exit('filter');
        }

        return Outcome::next($ok ? 'yes' : 'no', details: ['result' => $ok] + $details);
    }
}
