<?php

declare(strict_types=1);

namespace App\Domain\Intelligence\Ai\Features\AskData;

use App\Analytics\Semantic\Catalog;
use App\Analytics\Semantic\Filters;
use App\Analytics\Semantic\HistoryStart;
use App\Analytics\Semantic\MetricQuery;
use App\Analytics\Semantic\MetricQueryRunner;
use App\Analytics\Semantic\Period;
use App\Domain\Intelligence\Ai\Data\AiTool;
use App\Domain\Workspaces\Models\Workspace;
use InvalidArgumentException;
use Throwable;

/**
 * La única herramienta de «Pregúntale a tus datos» (inteligencia.md §6.3,
 * hub/CLAUDE.md §12): `run_metric_query`. El modelo arma una consulta estructurada
 * sobre la capa semántica (métricas y dimensiones del catálogo, rango, comparación,
 * granularidad y filtros); el hub la valida y la corre con `MetricQueryRunner`
 * en el espacio de trabajo activo. El modelo nunca escribe SQL.
 */
final class MetricQueryTool
{
    public const NAME = 'run_metric_query';

    public const MAX_ROWS_FOR_MODEL = 40;

    /** Con qué se puede comparar (`Period::make`). */
    public const COMPARE = ['month', 'previous', 'year', 'none'];

    /** @var array<string, mixed>|null la última consulta válida (normalizada) */
    public ?array $lastQuery = null;

    /** @var array{rows: list<array<string, mixed>>, totals: array<string, float|int>, compare_totals: array<string, float|int>|null}|null */
    public ?array $lastResult = null;

    /** Alguna consulta no se pudo correr porque la base no respondió (`DataUnavailable`). */
    public bool $down = false;

    public function __construct(private readonly Workspace $workspace, private readonly MetricQueryRunner $runner) {}

    public function tool(): AiTool
    {
        return new AiTool(self::NAME, 'Consulta las métricas del negocio (pedidos, ventas, tráfico, chats y lo vendido desde ellos, leads y citas) por rango de fechas, con dimensiones y filtros opcionales. Las de chats, leads y citas solo se parten por fecha y sin filtros. Devuelve los totales, la comparación y las filas por dimensión.', self::schema(), fn (array $input): array => $this->run($input));
    }

    /** @return array<string, mixed> */
    public static function schema(): array
    {
        $nullable = fn (array $s) => ['anyOf' => [$s, ['type' => 'null']]];

        return [
            'type' => 'object',
            'properties' => [
                'metrics' => ['type' => 'array', 'items' => ['type' => 'string', 'enum' => array_keys(Catalog::METRICS)], 'description' => 'De 1 a 4 métricas del catálogo.'],
                'dimensions' => ['type' => 'array', 'items' => ['type' => 'string', 'enum' => array_keys(Catalog::DIMENSIONS)], 'description' => 'Hasta 2 dimensiones; vacío para solo totales.'],
                'from' => ['type' => 'string', 'description' => 'Primer día, AAAA-MM-DD (en la zona del negocio).'],
                'to' => ['type' => 'string', 'description' => 'Último día incluido, AAAA-MM-DD.'],
                'compare' => ['type' => 'string', 'enum' => self::COMPARE, 'description' => 'Con qué comparar: month (los mismos días del mes pasado; úsalo cuando el periodo es este mes o un mes completo), previous (el periodo anterior, de la misma duración), year (el mismo del año pasado) o none (nada).'],
                'granularity' => ['type' => 'string', 'enum' => ['day', 'week', 'month', 'auto'], 'description' => 'Agrupación de la dimensión fecha.'],
                'channel' => $nullable(['type' => 'string', 'description' => 'Filtrar por canal (p. ej. paid_social, organic_search, email, whatsapp).']),
                'device' => $nullable(['type' => 'string', 'enum' => ['mobile', 'tablet', 'desktop']]),
                'city' => $nullable(['type' => 'string', 'description' => 'Filtrar por ciudad.']),
                'limit' => ['type' => 'integer', 'description' => 'Máximo de filas (1 a 100).'],
            ],
            'required' => ['metrics', 'dimensions', 'from', 'to', 'compare', 'granularity', 'channel', 'device', 'city', 'limit'],
            'additionalProperties' => false,
        ];
    }

    /**
     * @param  array<string, mixed>  $input
     * @return array<string, mixed> los hechos que ve el modelo
     *
     * @throws InvalidArgumentException la consulta está mal armada (el modelo la corrige)
     * @throws DataUnavailable la base no respondió
     */
    public function run(array $input): array
    {
        $query = self::normalize($input);
        try {
            $metricQuery = self::toMetricQuery($this->workspace, $query);
            $query['compare'] = $metricQuery->period->compareMode;
            $result = $this->runner->run($this->workspace, $metricQuery);
        } catch (InvalidArgumentException $e) {
            throw $e;
        } catch (Throwable $e) {
            report($e);
            $this->down = true;
            throw new DataUnavailable($e);
        }
        $compare = $metricQuery->period->toArray()['compare'];
        $this->lastQuery = $query;
        $this->lastResult = $result;

        return [
            'periodo' => ['desde' => $query['from'], 'hasta' => $query['to'], 'comparacion' => $query['compare']]
                + ($compare === null ? [] : ['comparacion_desde' => $compare['from'], 'comparacion_hasta' => $compare['to']]),
            'moneda' => (string) $this->workspace->currency,
            'unidades' => array_map(fn (string $m) => Catalog::METRICS[$m]['unit'], array_combine($query['metrics'], $query['metrics'])),
            'totales' => $result['totals'],
            'totales_comparacion' => $result['compare_totals'],
            'filas' => array_slice($result['rows'], 0, self::MAX_ROWS_FOR_MODEL),
            'filas_totales' => count($result['rows']),
        ];
    }

    /**
     * Valida la entrada del modelo y la deja lista para guardar y repetir.
     *
     * @param  array<string, mixed>  $input
     * @return array{metrics: list<string>, dimensions: list<string>, from: string, to: string, compare: string|null, granularity: string, channel: string|null, device: string|null, city: string|null, limit: int}
     */
    public static function normalize(array $input): array
    {
        $metrics = array_values(array_unique(array_map('strval', (array) ($input['metrics'] ?? []))));
        $dimensions = array_values(array_unique(array_map('strval', (array) ($input['dimensions'] ?? []))));
        if ($metrics === [] || count($metrics) > 4) {
            throw new InvalidArgumentException('Pide entre 1 y 4 métricas del catálogo.');
        }
        foreach ($metrics as $m) {
            if (! Catalog::has($m)) {
                throw new InvalidArgumentException("Métrica desconocida: {$m}. Usa solo las del catálogo.");
            }
        }
        foreach ($dimensions as $d) {
            if (! isset(Catalog::DIMENSIONS[$d])) {
                throw new InvalidArgumentException("Dimensión desconocida: {$d}.");
            }
        }
        if (count($dimensions) > 2) {
            throw new InvalidArgumentException('Máximo dos dimensiones.');
        }
        $byDateOnly = array_values(array_filter($metrics, fn (string $m) => Catalog::byDateOnly($m)));
        if ($byDateOnly !== [] && array_diff($dimensions, ['date']) !== []) {
            throw new InvalidArgumentException('Las métricas de chats, leads y citas ('.implode(', ', $byDateOnly).') solo se parten por fecha: pide la dimensión date o ninguna.');
        }
        $date = fn (mixed $v): string => is_string($v) && preg_match('/^\d{4}-\d{2}-\d{2}$/', $v) === 1 ? $v
            : throw new InvalidArgumentException('Las fechas van en formato AAAA-MM-DD.');
        $str = fn (mixed $v): ?string => is_string($v) && trim($v) !== '' ? mb_substr(trim($v), 0, 120) : null;
        $device = $str($input['device'] ?? null);

        return [
            'metrics' => $metrics,
            'dimensions' => $dimensions,
            'from' => $date($input['from'] ?? null),
            'to' => $date($input['to'] ?? null),
            // Sin decirlo decide `Period::make`: «este mes» contra los mismos días del mes pasado (0.76.0).
            'compare' => in_array($input['compare'] ?? null, self::COMPARE, true) ? (string) $input['compare'] : null,
            'granularity' => in_array($input['granularity'] ?? null, ['day', 'week', 'month'], true) ? (string) $input['granularity'] : 'auto',
            // Los filtros de los tableros no aplican a chats, leads y citas: se ignoran en lugar de fallar.
            'channel' => $byDateOnly === [] ? $str($input['channel'] ?? null) : null,
            'device' => $byDateOnly === [] && in_array($device, ['mobile', 'tablet', 'desktop'], true) ? $device : null,
            'city' => $byDateOnly === [] ? $str($input['city'] ?? null) : null,
            'limit' => max(1, min(100, (int) ($input['limit'] ?? 50))),
        ];
    }

    /**
     * @param  array{metrics: list<string>, dimensions: list<string>, from: string, to: string, compare: string|null, granularity: string, channel: string|null, device: string|null, city: string|null, limit: int}  $query
     */
    public static function toMetricQuery(Workspace $workspace, array $query): MetricQuery
    {
        $period = Period::make((string) $workspace->timezone, $query['from'], $query['to'], $query['compare'], $query['granularity'] === 'auto' ? null : $query['granularity'])
            ->since(HistoryStart::of($workspace));

        return new MetricQuery($query['metrics'], $query['dimensions'], $period,
            new Filters(channel: $query['channel'], device: $query['device'], city: $query['city']), $query['limit']);
    }
}
