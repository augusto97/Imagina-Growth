<?php

declare(strict_types=1);

namespace App\Domain\Intelligence\Ai\Features\AskData;

use App\Analytics\Semantic\Catalog;
use App\Analytics\Semantic\MetricQueryRunner;
use App\Domain\Intelligence\Ai\Contracts\AiGateway;
use App\Domain\Intelligence\Ai\Data\AiRequest;
use App\Domain\Intelligence\Ai\Data\AiResult;
use App\Domain\Intelligence\Ai\Exceptions\AiUnavailable;
use App\Domain\Intelligence\Ai\Features\Models\AskDataQuery;
use App\Domain\Intelligence\Ai\Support\AiAvailability;
use App\Domain\Intelligence\Ai\Support\AiFailureMessage;
use App\Domain\Intelligence\Ai\Support\NumberValidator;
use App\Domain\Intelligence\Insights\Money;
use App\Domain\Workspaces\Models\User;
use App\Domain\Workspaces\Models\Workspace;
use App\Support\Money\NumberStyle;
use App\Support\Tenancy\CurrentWorkspace;
use Carbon\CarbonImmutable;
use InvalidArgumentException;
use Throwable;

/**
 * «Pregúntale a tus datos» (inteligencia.md §6.3): pregunta en lenguaje natural →
 * el modelo arma una consulta con `run_metric_query` → el hub la corre → el modelo
 * responde en 2 o 3 líneas. Las cifras de la respuesta se validan contra lo que
 * devolvió la consulta (y la pregunta): si inventa una, se le corrige una vez y,
 * si insiste, se responde con la plantilla sin IA. La tabla y el gráfico salen de
 * los datos, no del modelo.
 */
final class AskYourData
{
    public function __construct(
        private readonly AiGateway $ai,
        private readonly MetricQueryRunner $runner,
        private readonly NumberValidator $validator,
        private readonly SegmentFromQuery $segments,
        private readonly CurrentWorkspace $current,
        private readonly AiAvailability $availability,
    ) {}

    public function handle(Workspace $workspace, ?User $user, string $question): AskDataQuery
    {
        return $this->current->run($workspace, function () use ($workspace, $user, $question): AskDataQuery {
            $question = mb_substr(trim($question), 0, 500);
            $tool = new MetricQueryTool($workspace, $this->runner);
            $record = new AskDataQuery(['workspace_id' => $workspace->id, 'user_id' => $user?->id, 'question' => $question]);
            if (! $this->ai->available($workspace->id)) {
                // Por qué, en palabras (0.59.0): la IA apagada, fuera del plan o sin cupo; las cifras siguen en Tableros.
                $reason = $this->availability->reason($workspace->id) ?? 'disabled';

                return $this->save($record, 'failed', match ($reason) {
                    'plan' => __('Tu plan no incluye la IA, así que esta pregunta no se respondió. Tus cifras están en Resultados → Tableros.'),
                    'own_budget' => __('Se llegó al tope de este mes de tu clave de IA, así que esta pregunta no se respondió. Súbelo en Ajustes → IA. Tus cifras están en Resultados → Tableros.'),
                    'budget' => __('Este mes ya se usó todo el cupo de IA de tu plan, así que esta pregunta no se respondió. Tus cifras están en Resultados → Tableros.'),
                    'own_key', 'own_models' => __('Falta conectar tu clave de IA en Ajustes → IA, así que esta pregunta no se respondió. Tus cifras están en Resultados → Tableros.'),
                    default => __('La IA está apagada, así que esta pregunta no se respondió. Tus cifras están en Resultados → Tableros.'),
                }, $tool, null, ['fallback_reason' => in_array($reason, ['plan', 'budget', 'own_budget'], true) ? 'budget' : 'disabled']);
            }

            $request = new AiRequest($workspace->id, 'ask_data', self::system(), [[
                'role' => 'user',
                'content' => self::context($workspace)."\n\nPregunta: ".$question,
            ]]);
            $facts = [self::numbersOf($question)];
            $attempts = [];
            $result = null;
            $failed = null;
            try {
                for ($try = 1; $try <= 2; $try++) {
                    $result = $this->ai->withTools($request, [$tool->tool()], 4);
                    if ($result->refused()) {
                        throw new AiUnavailable('refusal');
                    }
                    $facts = array_merge($facts, $result->toolFacts());
                    $check = $this->validator->validate($result->text, $facts);
                    $attempts[] = $check->toArray();
                    if ($check->ok()) {
                        $status = $tool->lastResult === null ? 'unsupported' : 'answered';

                        return $this->save($record, $status, trim($result->text), $tool, $result, ['attempts' => $attempts, 'ok' => true]);
                    }
                    $request = $request->followUp($result->text, 'Estas cifras no están en los resultados de la consulta: '.implode(', ', $check->unknown)
                        .'. Responde de nuevo usando solo cifras de los resultados; si no tienes la cifra, dilo sin número.');
                }
                $reason = 'numbers';
            } catch (AiUnavailable $e) {
                $reason = $e->reason;
                if (in_array($reason, ['provider', 'invalid'], true)) {
                    // La IA no respondió (0.78.0): que nadie cambie su pregunta sin necesidad; la pantalla ofrece reintentar.
                    $failed = __('Tu pregunta está bien. :why', ['why' => AiFailureMessage::for($reason, $e->errorCode, $e->detail, 'ask_data', (bool) ($user?->getAttributes()['is_platform_admin'] ?? false), $workspace->id)['message']]);
                }
            }

            $answer = $tool->lastResult !== null ? $this->template($workspace, $tool)
                : ($failed ?? __('No pude responder eso con tus datos. Prueba con una pregunta sobre ventas, pedidos, clientes o tráfico en un rango de fechas.'));

            return $this->save($record, $tool->lastResult !== null ? 'answered' : 'failed', $answer, $tool, $result, ['attempts' => $attempts, 'ok' => true, 'fallback_reason' => $reason]);
        });
    }

    /**
     * Una pregunta rápida (0.61.0, `QuickQuestions`): la consulta ya armada corre sin IA y la respuesta es la plantilla
     * con los totales; queda en el historial como cualquier pregunta (se puede fijar o guardar como grupo). Null si la
     * clave no es de este negocio.
     */
    public function quick(Workspace $workspace, ?User $user, string $key): ?AskDataQuery
    {
        $input = QuickQuestions::input($workspace, $key);
        if ($input === null) {
            return null;
        }

        return $this->current->run($workspace, function () use ($workspace, $user, $key, $input): AskDataQuery {
            $tool = new MetricQueryTool($workspace, $this->runner);
            $tool->run($input);
            $record = new AskDataQuery(['workspace_id' => $workspace->id, 'user_id' => $user?->id, 'question' => QuickQuestions::question($key)]);

            return $this->save($record, 'answered', self::templateFor($workspace, $tool), $tool, null, ['quick' => $key, 'fallback_reason' => 'quick']);
        });
    }

    /**
     * Vuelve a correr una consulta guardada, sin IA (cifras al día, con las fechas de hoy: `SavedPeriod`).
     *
     * @return array<string, mixed>
     */
    public function rerun(Workspace $workspace, AskDataQuery $record): array
    {
        $query = MetricQueryTool::normalize((array) $record->query);
        $zone = (string) ($workspace->timezone ?: 'UTC');
        [$query['from'], $query['to']] = SavedPeriod::dates($query['from'], $query['to'], $record->question,
            CarbonImmutable::parse($record->created_at ?? now())->setTimezone($zone), CarbonImmutable::now($zone));
        $result = $this->runner->run($workspace, MetricQueryTool::toMetricQuery($workspace, $query));

        return self::meta($query, $result, null) + ['period' => ['from' => $query['from'], 'to' => $query['to'], 'label' => ucfirst(self::span($query['from'], $query['to']))]];
    }

    public static function system(): string
    {
        $metrics = [];
        foreach (Catalog::METRICS as $key => $m) {
            $metrics[] = "- {$key} ({$m['label']}, {$m['unit']}): {$m['definition']}";
        }
        $dims = [];
        foreach (Catalog::DIMENSIONS as $key => $d) {
            $dims[] = "- {$key}: {$d['label']}";
        }

        return "Eres el analista de datos de un negocio de Latinoamérica (una tienda en línea o un negocio de servicios que vende por WhatsApp) y respondes preguntas del dueño sobre su negocio, en español neutro.\n\n"
            ."Para responder usa la herramienta run_metric_query: arma la consulta con las métricas y dimensiones del catálogo, el rango de fechas (en la zona del negocio) y, si sirve, la comparación y filtros. Si la pregunta no se puede responder con estas métricas, dilo y sugiere una pregunta que sí; no inventes.\n\n"
            ."«Este mes» va del día 1 a hoy y se compara con los mismos días del mes pasado (compare month), igual que en el Inicio y en Resultados. «Ventas» (revenue) ya suma los pedidos, los cobros por enlace y los clientes ganados sin pedido: si preguntan de dónde salió, pide orders_revenue, links_revenue y won_revenue; no le sumes chat_sales ni leads_won_value, que son otra forma de partir lo mismo.\n\n"
            ."Para los chats y lo que se vendió desde ellos, los leads y las citas usa sus métricas (chats, chat_sales, ai_chat_sales, team_chat_sales, chat_orders, leads_new, leads_won, leads_won_value, appointments_*): solo se parten por fecha (dimensión date o ninguna) y no llevan filtros de canal, dispositivo ni ciudad. Puedes pedirlas junto con las de ventas en la misma consulta.\n\n"
            ."Métricas:\n".implode("\n", $metrics)."\n\nDimensiones (máximo 2):\n".implode("\n", $dims)."\n\n"
            .'Responde en 2 o 3 líneas, sin tablas (el panel muestra la tabla y el gráfico). Usa solo cifras que vengan en los resultados, tal como están o redondeadas. '
            .NumberStyle::reportRule().' La conversión viene como proporción (0.0183 = '.NumberStyle::format(1.83, 2).' %).';
    }

    private static function context(Workspace $workspace): string
    {
        $now = CarbonImmutable::now($workspace->timezone ?: 'UTC');

        $day = ['domingo', 'lunes', 'martes', 'miércoles', 'jueves', 'viernes', 'sábado'][$now->dayOfWeek];

        return sprintf('Hoy es %s (%s), zona horaria %s. Moneda: %s. Semana de lunes a domingo.', $now->toDateString(), $day, $workspace->timezone, $workspace->currency);
    }

    /** @return list<float> las cifras que trae la pregunta («top 5», «últimos 30 días») */
    private static function numbersOf(string $text): array
    {
        preg_match_all('/\d+(?:[.,]\d+)?/', $text, $m);

        return array_map(fn (string $n) => NumberValidator::parse($n)[0], $m[0]);
    }

    /**
     * @param  array<string, mixed>  $validation
     */
    private function save(AskDataQuery $record, string $status, string $answer, MetricQueryTool $tool, ?AiResult $result, array $validation): AskDataQuery
    {
        $meta = $tool->lastResult !== null && $tool->lastQuery !== null ? self::meta($tool->lastQuery, $tool->lastResult, null) : null;
        if ($meta !== null) {
            $meta['segment_available'] = $this->segments->definition($tool->lastQuery) !== null;
            $meta['source'] = isset($validation['fallback_reason']) ? 'fallback' : 'ai';
        }
        $record->fill([
            'query' => $tool->lastQuery,
            'answer' => $answer,
            'result_meta' => $meta,
            'status' => $status,
            'model' => $result?->model,
            'validation' => $validation,
        ])->save();

        return $record;
    }

    /**
     * La tabla y el gráfico que muestra el panel.
     *
     * @param  array<string, mixed>  $query
     * @param  array{rows: list<array<string, mixed>>, totals: array<string, float|int>, compare_totals: array<string, float|int>|null}  $result
     * @return array<string, mixed>
     */
    private static function meta(array $query, array $result, ?string $source): array
    {
        $dims = (array) $query['dimensions'];
        $visual = match (true) {
            $dims === [] => 'kpi',
            count($dims) === 1 && $dims[0] === 'date' => 'line',
            count($dims) === 1 => 'bar',
            default => 'table',
        };
        $columns = [];
        foreach ($dims as $d) {
            $columns[] = ['key' => $d, 'label' => Catalog::DIMENSIONS[$d]['label'], 'kind' => 'dimension'];
        }
        foreach ((array) $query['metrics'] as $m) {
            $columns[] = ['key' => $m, 'label' => Catalog::METRICS[$m]['label'], 'kind' => 'metric', 'unit' => Catalog::METRICS[$m]['unit']];
        }

        return array_filter([
            'visual' => $visual,
            'columns' => $columns,
            'rows' => array_slice($result['rows'], 0, 100),
            'totals' => $result['totals'],
            'compare_totals' => $result['compare_totals'],
            'source' => $source,
        ], fn ($v) => $v !== null);
    }

    /** La respuesta sin IA: los totales de la consulta, en una línea. */
    private function template(Workspace $workspace, MetricQueryTool $tool): string
    {
        return self::templateFor($workspace, $tool);
    }

    /**
     * La tabla y el gráfico de una consulta (también para el asistente «Pregúntale a la IA»).
     *
     * @param  array<string, mixed>  $query
     * @param  array{rows: list<array<string, mixed>>, totals: array<string, float|int>, compare_totals: array<string, float|int>|null}  $result
     * @return array<string, mixed>
     */
    public static function metaFor(array $query, array $result): array
    {
        return self::meta($query, $result, null);
    }

    /** La respuesta sin IA con los totales de la última consulta de la herramienta (también para el asistente). */
    public static function templateFor(Workspace $workspace, MetricQueryTool $tool): string
    {
        $parts = [];
        foreach ((array) ($tool->lastResult['totals'] ?? []) as $metric => $value) {
            $unit = Catalog::METRICS[$metric]['unit'] ?? 'count';
            $parts[] = (Catalog::METRICS[$metric]['label'] ?? $metric).': '.match ($unit) {
                'money' => Money::format($value, (string) $workspace->currency),
                'percent' => Money::percent((float) $value, 2),
                default => Money::number($value),
            };
        }

        return __('Esto es lo que encontré :span: :parts.', ['span' => self::span((string) ($tool->lastQuery['from'] ?? ''), (string) ($tool->lastQuery['to'] ?? '')), 'parts' => implode('; ', $parts)]);
    }

    /**
     * El periodo en palabras (0.61.0): «del 1 al 15 de diciembre de 2026», «del 16 de noviembre al 15 de diciembre de
     * 2026». Con fechas que no se entienden, tal cual llegaron.
     */
    public static function span(string $from, string $to): string
    {
        $day = '/^\d{4}-\d{2}-\d{2}/';
        try {
            if (preg_match($day, $from) !== 1 || preg_match($day, $to) !== 1) {
                throw new InvalidArgumentException('fecha');
            }
            $a = CarbonImmutable::parse(substr($from, 0, 10));
            $b = CarbonImmutable::parse(substr($to, 0, 10));
        } catch (Throwable) {
            return __('del :from al :to', ['from' => $from, 'to' => $to]);
        }
        if ($a->isSameDay($b)) {
            return __('del :date', ['date' => $a->isoFormat('D [de] MMMM [de] YYYY')]);
        }
        $start = match (true) {
            $a->isSameMonth($b) => $a->isoFormat('D'),
            $a->isSameYear($b) => $a->isoFormat('D [de] MMMM'),
            default => $a->isoFormat('D [de] MMMM [de] YYYY'),
        };

        return __('del :from al :to', ['from' => $start, 'to' => $b->isoFormat('D [de] MMMM [de] YYYY')]);
    }
}
