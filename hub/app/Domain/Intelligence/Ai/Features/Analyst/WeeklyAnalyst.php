<?php

declare(strict_types=1);

namespace App\Domain\Intelligence\Ai\Features\Analyst;

use App\Domain\Flows\Library\FlowLibrary;
use App\Domain\Intelligence\Ai\Data\AiRequest;
use App\Domain\Intelligence\Ai\Features\Models\AiReport;
use App\Domain\Intelligence\Ai\Support\NarrativeWriter;
use App\Domain\Intelligence\Insights\Money;
use App\Domain\Reports\WeeklyReport;
use App\Domain\Workspaces\Models\Workspace;
use App\Support\Money\NumberStyle;
use App\Support\Tenancy\CurrentWorkspace;
use Carbon\CarbonImmutable;

/**
 * Analista semanal con IA (inteligencia.md §6.2): con los KPI de la semana y los 5
 * hallazgos principales escribe, en español y en 250 palabras como máximo, qué pasó,
 * por qué (solo si los hechos lo respaldan) y 3 acciones con su botón. Toda cifra se
 * valida contra los hechos (`NarrativeWriter`); si no pasa, va la plantilla sin IA.
 * Queda en `ai_reports`, uno por semana.
 */
final class WeeklyAnalyst
{
    public const MAX_WORDS = 250;

    /** Rutas del panel a las que puede llevar una acción. */
    public const ROUTES = ['hallazgos', 'analitica', 'segmentos', 'flujos', 'campanas', 'contactos', 'en-el-sitio', 'fidelizacion', 'referidos', 'resenas', 'medicion', 'inteligencia', 'hoy', 'leads', 'resultados', 'estrategias', 'bandeja'];

    public function __construct(
        private readonly WeeklyFacts $facts,
        private readonly NarrativeWriter $writer,
        private readonly CurrentWorkspace $current,
    ) {}

    /**
     * @param  array<string, mixed>|null  $baseFacts  los hechos del resumen semanal, si ya se calcularon
     */
    public function handle(Workspace $workspace, CarbonImmutable $weekStart, bool $force = false, ?array $baseFacts = null): AiReport
    {
        return $this->current->run($workspace, function () use ($workspace, $weekStart, $force, $baseFacts): AiReport {
            $existing = AiReport::query()->where('kind', 'weekly')->whereDate('period_start', $weekStart->toDateString())->first();
            if ($existing !== null && ! $force) {
                return $existing;
            }
            $facts = $this->facts->build($workspace, $weekStart, $baseFacts);
            $request = new AiRequest($workspace->id, 'weekly_analyst', self::system($facts['automatizaciones_prendidas']), [[
                'role' => 'user',
                'content' => "Hechos de la semana (JSON):\n".json_encode($facts, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT),
            ]], self::schema());
            $result = $this->writer->write($request, $facts, fn () => self::template($facts));
            $usable = $result->fromAi() && $result->json !== null && trim((string) ($result->json['resumen'] ?? '')) !== '';
            [$body, $actions] = $usable ? $this->fromJson((array) $result->json, $facts) : [$result->fromAi() ? self::template($facts) : $result->text, self::fallbackActions($facts)];
            $source = $usable || ! $result->fromAi() ? $result->source : 'fallback';
            $validation = $result->validation + ($source !== $result->source ? ['fallback_reason' => 'invalid'] : []);

            $report = $existing ?? new AiReport(['workspace_id' => $workspace->id, 'kind' => 'weekly', 'period_start' => $weekStart->toDateString()]);
            $report->fill([
                'period_end' => $weekStart->addDays(6)->toDateString(),
                'facts' => $facts,
                'body_markdown' => $body,
                'actions' => $actions,
                'source' => $source,
                'model' => $result->model,
                'tokens_in' => $result->usage->inputTokens,
                'tokens_out' => $result->usage->outputTokens,
                'validation' => $validation + ['words' => self::words($body)],
            ])->save();

            return $report;
        });
    }

    /** @param list<string> $on las automatizaciones que ya están prendidas: no se ofrecen */
    public static function system(array $on = []): string
    {
        $routes = implode(', ', self::ROUTES);
        $flows = implode(', ', array_values(array_diff(self::libraryKeys(), $on)));
        $money = NumberStyle::reportRule();

        return <<<TXT
        Eres el analista de datos de un negocio de Latinoamérica: una tienda en línea, un negocio de servicios o los dos (lo dice «tipo_de_negocio» en los hechos: store, services o both). Escribes el resumen semanal para el dueño del negocio, en español neutro, claro y directo, de 250 palabras como máximo en total.

        Reglas:
        1. Usa solo cifras que estén en los hechos, tal como están o redondeadas. Los cambios ya vienen calculados, en porcentaje (cambio_vs_anterior_pct, cambio_vs_promedio_pct) o, si es una tasa como la conversión, en puntos (cambio_vs_anterior_puntos, cambio_vs_promedio_puntos): no calcules cifras nuevas ni inventes ninguna.
        2. «resumen»: qué pasó en la semana, con las 2 o 3 cifras más importantes.
        3. «por_que»: las causas solo si los hechos las respaldan (los hallazgos). Si no hay datos para saberlo, dilo sin especular.
        4. «acciones»: exactamente 3, concretas y ordenadas por impacto. Cada una con un botón: tipo «ruta» con una de estas rutas del panel ({$routes}), o tipo «flujo» con la clave de un flujo listo de la biblioteca ({$flows}). Nunca propongas prender algo que esté en «ya_prendido»; para prender algo nuevo, usa «sugerencias» (tipo «ruta», con su ruta).
        5. {$money} No incluyas datos personales.
        6. Un negocio de servicios no vende en línea: no hables de ventas en la tienda, pedidos ni carritos; sus cifras son personas nuevas, contactos, citas y ganados.
        7. Si los hechos traen «conversaciones», empieza el resumen por lo vendido por los chats (vendido, por la IA y por el equipo) y su cambio frente a la semana anterior; puedes citar los chats atendidos y resueltos por la IA y el tiempo ahorrado (minutos_ahorrados u horas_ahorradas). Sin «conversaciones», no hables de chats.
        TXT;
    }

    /** @return array<string, mixed> */
    public static function schema(): array
    {
        return [
            'type' => 'object',
            'properties' => [
                'resumen' => ['type' => 'string', 'description' => 'Qué pasó en la semana, 2 a 4 frases.'],
                'por_que' => ['type' => 'string', 'description' => 'Causas respaldadas por los hechos, o que no hay datos para saberlo.'],
                'acciones' => [
                    'type' => 'array',
                    'items' => [
                        'type' => 'object',
                        'properties' => [
                            'titulo' => ['type' => 'string'],
                            'detalle' => ['type' => 'string'],
                            'tipo' => ['type' => 'string', 'enum' => ['ruta', 'flujo']],
                            'destino' => ['type' => 'string', 'description' => 'La ruta del panel o la clave del flujo.'],
                        ],
                        'required' => ['titulo', 'detalle', 'tipo', 'destino'],
                        'additionalProperties' => false,
                    ],
                ],
            ],
            'required' => ['resumen', 'por_que', 'acciones'],
            'additionalProperties' => false,
        ];
    }

    /**
     * @param  array<string, mixed>  $json
     * @param  array<string, mixed>  $facts
     * @return array{0: string, 1: list<array<string, string>>}
     */
    private function fromJson(array $json, array $facts): array
    {
        $actions = [];
        foreach (array_slice((array) ($json['acciones'] ?? []), 0, 3) as $a) {
            if (! is_array($a)) {
                continue;
            }
            // Prender lo que ya está prendido no es una acción (0.84.0): se cambia por otra de las de siempre.
            if (($a['tipo'] ?? '') === 'flujo' && in_array($a['destino'] ?? '', (array) ($facts['automatizaciones_prendidas'] ?? []), true)) {
                continue;
            }
            $actions[] = self::action((string) ($a['titulo'] ?? ''), (string) ($a['detalle'] ?? ''), (string) ($a['tipo'] ?? ''), (string) ($a['destino'] ?? ''));
        }
        // Siempre 3 acciones: si faltan, se completan con las de los hallazgos.
        foreach (self::fallbackActions($facts) as $fallback) {
            if (count($actions) >= 3) {
                break;
            }
            if (! in_array($fallback['ruta'], array_column($actions, 'ruta'), true)) {
                $actions[] = $fallback;
            }
        }
        $body = trim((string) ($json['resumen'] ?? ''))."\n\n**".__('Por qué')."**\n\n".trim((string) ($json['por_que'] ?? ''));
        // Tope de 250 palabras: si se pasa, se recorta la explicación, nunca el resumen.
        if (self::words($body) + self::words(implode(' ', array_column($actions, 'detalle'))) > self::MAX_WORDS) {
            $words = preg_split('/\s+/u', trim((string) ($json['por_que'] ?? ''))) ?: [];
            $budget = max(20, self::MAX_WORDS - self::words((string) ($json['resumen'] ?? '')) - self::words(implode(' ', array_column($actions, 'detalle'))));
            $body = trim((string) ($json['resumen'] ?? ''))."\n\n**".__('Por qué')."**\n\n".implode(' ', array_slice($words, 0, $budget)).(count($words) > $budget ? '…' : '');
        }

        return [$body, $actions];
    }

    /** @return array<string, string> */
    private static function action(string $title, string $detail, string $type, string $target): array
    {
        $target = trim($target, " /\t\n");
        if ($type === 'flujo' && in_array($target, self::libraryKeys(), true)) {
            return ['titulo' => $title, 'detalle' => $detail, 'tipo' => 'flujo', 'destino' => $target, 'ruta' => 'flujos?biblioteca='.$target];
        }
        $root = explode('?', explode('/', $target)[0])[0];
        $route = in_array($root, self::ROUTES, true) && preg_match('#^[A-Za-z0-9\-/?=&_]+$#', $target) === 1 ? $target : 'hallazgos';

        return ['titulo' => $title, 'detalle' => $detail, 'tipo' => 'ruta', 'destino' => $route, 'ruta' => $route];
    }

    /**
     * Las acciones sin IA: las de los hallazgos principales, lo siguiente que conviene prender (`sugerencias`: nunca algo
     * que ya esté prendido, 0.84.0) y las de siempre.
     *
     * @param  array<string, mixed>  $facts
     * @return list<array<string, string>>
     */
    public static function fallbackActions(array $facts): array
    {
        $services = ($facts['tipo_de_negocio'] ?? 'store') === 'services';
        $candidates = [];
        foreach ((array) ($facts['hallazgos'] ?? []) as $i) {
            if (is_array($i) && is_array($i['action'] ?? null)) {
                $candidates[] = [(string) ($i['action']['label'] ?? ''), (string) ($i['title'] ?? ''), (string) ($i['action']['to'] ?? 'hallazgos')];
            }
        }
        $suggested = array_map(fn (array $s) => [(string) $s['titulo'], (string) $s['detalle'], (string) $s['ruta']], (array) ($facts['sugerencias'] ?? []));
        $candidates = [
            ...$candidates,
            $services
                ? [__('Escríbele hoy a quien espera'), __('Los contactos que esperan respuesta y a quién conviene escribirle hoy.'), 'hoy']
                : [__('Revisa tus clientes en riesgo'), __('Prepara una campaña de recuperación para quienes dejaron de comprar.'), 'analitica/clientes'],
            ...array_slice($suggested, 0, 1),
            ...($candidates !== [] ? [] : [[__('Mira tus recomendaciones'), __('Problemas y oportunidades de tu negocio, con lo que está en juego.'), 'hallazgos']]),
            ...array_slice($suggested, 1),
            $services
                ? [__('Revisa tus contactos abiertos'), __('Dónde se quedan los contactos que todavía no deciden.'), 'leads']
                : [__('Mira tus resultados'), __('Qué te trae ventas y cómo vas frente a la semana anterior.'), 'resultados'],
        ];

        $actions = [];
        foreach ($candidates as [$title, $detail, $route]) {
            if ($title !== '' && ! in_array($route, array_column($actions, 'destino'), true)) {
                $actions[] = self::action($title, $detail, 'ruta', $route);
            }
            if (count($actions) === 3) {
                break;
            }
        }

        return $actions;
    }

    /**
     * El texto sin IA, con los mismos hechos.
     *
     * @param  array<string, mixed>  $facts
     */
    public static function template(array $facts): string
    {
        $currency = (string) ($facts['moneda'] ?? 'COP');
        $versus = function (float|int|null $pct, float|int|null $points = null): string {
            $change = WeeklyReport::changeText($pct === null ? null : $pct / 100, $points === null ? null : (float) $points);

            return $change === null ? '' : ' ('.($change === __('igual') ? __('igual que la semana anterior') : $change.' '.__('frente a la semana anterior')).')';
        };
        $lines = [];
        foreach ((array) ($facts['indicadores'] ?? []) as $k) {
            $value = match ($k['unidad']) {
                'money' => Money::format($k['semana'], $currency),
                'percent' => Money::percent((float) $k['semana'], 2),
                default => Money::number((float) $k['semana']),
            };
            $lines[] = '- **'.$k['nombre'].'**: '.$value.$versus($k['cambio_vs_anterior_pct'] ?? null, $k['cambio_vs_anterior_puntos'] ?? null);
        }
        $chats = $facts['conversaciones']['semana'] ?? null;
        if (is_array($chats)) {
            // La métrica que guía primero (0.29.0, R3): lo vendido desde los chats.
            array_unshift($lines, '- **'.__('Vendido por tus chats').'**: '.Money::format((float) $chats['vendido'], $currency)
                .$versus($facts['conversaciones']['cambio_vendido_pct'] ?? null)
                .' · '.__(':n chats atendidos por la IA, :m resueltos sola', ['n' => Money::number((int) $chats['atendidos_por_la_ia']), 'm' => Money::number((int) $chats['resueltos_por_la_ia'])]));
        }
        $insights = array_values(array_filter(array_map(fn ($i) => is_array($i) ? ($i['title'] ?? null) : null, (array) ($facts['hallazgos'] ?? []))));

        return __('Así le fue a tu negocio esta semana:')."\n\n".implode("\n", $lines)
            .($insights !== [] ? "\n\n**".__('Lo que encontramos')."**\n\n- ".implode("\n- ", array_slice($insights, 0, 3)) : '');
    }

    public static function words(string $text): int
    {
        return count(preg_split('/\s+/u', trim(strip_tags($text)), -1, PREG_SPLIT_NO_EMPTY) ?: []);
    }

    /** @return list<string> */
    private static function libraryKeys(): array
    {
        return array_values(array_map(fn (array $f) => (string) $f['key'], array_filter(FlowLibrary::all(), fn (array $f) => ($f['graph'] ?? null) !== null)));
    }
}
