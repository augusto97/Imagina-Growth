<?php

declare(strict_types=1);

namespace App\Domain\Intelligence\Insights\Support;

use App\Domain\Intelligence\Models\Insight;
use App\Domain\Sites\Models\Site;
use App\Domain\Sites\Support\SiteCapabilities;
use App\Domain\Strategies\Queries\StrategyCatalog;
use App\Domain\Strategies\StrategyRegistry;
use App\Domain\Strategies\Support\StrategyContext;
use App\Domain\Workspaces\Models\Workspace;

/**
 * Las acciones de una recomendación que resuelven algo (0.33.0, revisión de módulos R11): prender una estrategia, crear
 * el grupo de personas, bajar el límite de mensajes o abrir la pantalla exacta del sitio donde se arregla, en lugar de
 * «Revisa X en Analítica». `to` es siempre el enlace de respaldo; `also`, un enlace para ver el detalle.
 *
 * Tipos (`kind`):
 *   - `link` (por defecto) y `open_leads`: llevan a la pantalla;
 *   - `url`: abre el administrador del sitio o una herramienta externa en otra pestaña;
 *   - de un clic (ONE_CLICK): `activate_flow`, `create_campaign`, `calendar_campaign`, `activate_strategy`
 *     ({strategy_key}), `create_segment` ({name, definition}) y `limit_frequency` ({marketing_per_week}).
 */
final class InsightActions
{
    /** Las que hace el hub con un clic (RunInsightAction); la SPA repite la lista en `features/insights/components.tsx`. */
    public const ONE_CLICK = ['activate_flow', 'create_campaign', 'calendar_campaign', 'activate_strategy', 'create_segment', 'limit_frequency'];

    /** @var array<string, StrategyContext> */
    private array $contexts = [];

    public function __construct(private readonly StrategyCatalog $catalog) {}

    /**
     * Prender la estrategia, si existe, todavía no está prendida y el plan la incluye; si no, null (el detector usa
     * otra acción). Lo que le falte para prenderse (conectar WhatsApp, un sitio…) lo pide la estrategia al hacer clic.
     *
     * @param  array{label: string, to: string}|null  $also
     * @return array{label: string, to: string, kind: string, payload: array{strategy_key: string}, also?: array{label: string, to: string}}|null
     */
    public function strategy(Workspace $workspace, string $key, string $label, ?array $also = null): ?array
    {
        $definition = StrategyRegistry::find($key);
        if ($definition === null) {
            return null;
        }
        $status = $this->catalog->evaluate($definition, $this->context($workspace))['status'];
        if (in_array($status, [...StrategyCatalog::ON, 'coming_soon', 'not_in_plan'], true)) {
            return null;
        }

        return ['label' => $label, 'to' => 'estrategias/'.$key, 'kind' => 'activate_strategy', 'payload' => ['strategy_key' => $key]] + ($also !== null ? ['also' => $also] : []);
    }

    /**
     * Crear el grupo (dinámico) con esas condiciones y llevar a él, donde están «Enviar campaña», «Escribirles uno por
     * uno» y «Usar en anuncios».
     *
     * @param  array<string, mixed>  $definition  el AST de docs/modulos.md M04 (lo valida SaveSegment)
     * @param  array{label: string, to: string}|null  $also
     * @return array{label: string, to: string, kind: string, payload: array{name: string, definition: array<string, mixed>}, also?: array{label: string, to: string}}
     */
    public static function segment(string $label, string $name, array $definition, ?array $also = null): array
    {
        return ['label' => $label, 'to' => 'segmentos', 'kind' => 'create_segment', 'payload' => ['name' => mb_substr($name, 0, 120), 'definition' => $definition]]
            + ($also !== null ? ['also' => $also] : []);
    }

    /**
     * Abrir otra página (el administrador de WordPress, PageSpeed) en otra pestaña.
     *
     * @param  array{label: string, to: string}|null  $also
     * @return array{label: string, url: string, kind: string, also?: array{label: string, to: string}}
     */
    public static function external(string $label, string $url, ?array $also = null): array
    {
        return ['label' => $label, 'url' => $url, 'kind' => 'url'] + ($also !== null ? ['also' => $also] : []);
    }

    /** @return array{label: string, to: string} */
    public static function link(string $label, string $to): array
    {
        return ['label' => $label, 'to' => $to];
    }

    /**
     * La acción como botón fuera de la recomendación (el informe semanal, el análisis con IA; 0.84.0): `to`, la pantalla
     * del panel donde se hace, y `url`, si se hace en otra página (el administrador del sitio, PageSpeed). Lo que el hub
     * hace con un clic (y lo de afuera, para quien solo puede ir a una pantalla) lleva a la recomendación, que tiene
     * «Hacer ahora» con sus datos.
     *
     * @return array{label: string, to: string, url?: string}|null
     */
    public static function button(Insight $insight): ?array
    {
        $action = $insight->recommended_action;
        if (! is_array($action) || ! is_string($action['label'] ?? null) || $action['label'] === '') {
            return null;
        }
        $kind = (string) ($action['kind'] ?? 'link');
        $to = is_string($action['to'] ?? null) && $action['to'] !== '' && ! in_array($kind, self::ONE_CLICK, true) ? $action['to'] : 'hallazgos/'.$insight->publicId();
        $url = is_string($action['url'] ?? null) && preg_match('~^https?://~i', $action['url']) === 1 ? $action['url'] : null;

        return ['label' => $action['label'], 'to' => $to] + ($url !== null ? ['url' => $url] : []);
    }

    /** El sitio de WooCommerce conectado más antiguo (el de la tienda), o null. */
    public static function storeSite(Workspace $workspace): ?Site
    {
        return Site::query()->where('workspace_id', $workspace->id)->whereCan(SiteCapabilities::ORDERS)
            ->whereIn('status', [Site::STATUS_CONNECTED, Site::STATUS_DEGRADED])->orderBy('created_at')->first();
    }

    /**
     * Una pantalla del administrador de WordPress del sitio (solo https o http del sitio conectado).
     *
     * @param  array<string, string>  $query
     */
    public static function wpAdmin(Site $site, string $path, array $query = []): ?string
    {
        $base = rtrim((string) $site->url, '/');
        if (! preg_match('~^https?://~i', $base)) {
            return null;
        }

        return $base.'/wp-admin/'.ltrim($path, '/').($query !== [] ? '?'.http_build_query($query, '', '&', PHP_QUERY_RFC3986) : '');
    }

    private function context(Workspace $workspace): StrategyContext
    {
        return $this->contexts[$workspace->id] ??= StrategyContext::for($workspace);
    }
}
