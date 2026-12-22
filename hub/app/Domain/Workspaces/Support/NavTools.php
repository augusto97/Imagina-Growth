<?php

declare(strict_types=1);

namespace App\Domain\Workspaces\Support;

use App\Domain\Reviews\Support\ReviewSettings;
use App\Domain\Strategies\StrategyRegistry;
use App\Domain\Strategies\Support\StrategyDefinition;
use App\Domain\Workspaces\Models\Workspace;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Las herramientas de Estrategias y cuáles se usan (0.15.0 «Enfoque», docs/diseno/enfoque-v3.md §2.1 y §3). Una
 * herramienta es una entrada de la subnavegación de Estrategias (`NavItem` de la SPA: la misma lista en
 * `tests/fixtures/nav/tools.json`, que revisan las dos pruebas). Sale en el menú si cumple **una** de estas:
 *
 * 1. **Tiene algo:** una automatización, campaña, plantilla propia, popup, página de captura, QR, fuente de leads de
 *    anuncios o banner; el programa de puntos, de referidos o el cotizador activo o en pausa; las reseñas pidiéndose solas
 *    o con reseñas recibidas; los avisos de stock con alguien suscrito o guardados encendidos; las recomendaciones
 *    guardadas encendidas. Lo que viene prendido de fábrica (avisos y recomendaciones de una tienda) no cuenta hasta que
 *    alguien lo guarda o se usa: si no, toda tienda vería todo.
 * 2. **La usa una estrategia activa o en pausa** (`workspace_strategies`, por los bloques de su definición).
 * 3. **Alguien la fijó** con «Fijar en el menú» (por persona: `pins`, en la SPA).
 *
 * El calendario sigue a las campañas y las plantillas a las automatizaciones y campañas (sirven para ellas). «Crear con IA»
 * (`copiloto`) ya no es una herramienta del menú (0.34.0, revisión de módulos M13): se abre desde Plantillas y desde los
 * botones de cada pantalla.
 * Todo en lote para cualquier cantidad de espacios de trabajo: una consulta con UNION ALL y la de las estrategias.
 */
final class NavTools
{
    /** Las herramientas, en el orden de la subnavegación (los grupos de enfoque-v3.md §2.1). */
    public const KEYS = [
        'flows', 'campaigns', 'calendar', 'templates',
        'onsite', 'capturePages', 'whatsappLinks', 'leadAds', 'quotes',
        'recommendations', 'watches', 'banners',
        'loyalty', 'referrals', 'reviews',
    ];

    /** Tipo de bloque de una estrategia (`StrategyBlock::kind`) → herramientas que usa. Los demás viven en secciones que no se esconden. */
    public const BLOCK_TOOLS = [
        'flow' => ['flows'],
        'widget' => ['onsite'],
        'web_chat' => ['onsite'],
        'loyalty_program' => ['loyalty'],
        'referral_program' => ['referrals'],
        'review_request' => ['reviews'],
        'nps_survey' => ['reviews'],
        'google_reviews' => ['reviews'],
        'product_watches' => ['watches'],
        'quote_calculators' => ['quotes'],
    ];

    /** Herramientas que sirven a otras: salen si la otra se usa. */
    private const FOLLOWS = [
        'calendar' => ['campaigns'],
        'templates' => ['flows', 'campaigns'],
    ];

    /**
     * Las herramientas que usa una estrategia (para la pestaña «Herramientas» del catálogo).
     *
     * @return list<string>
     */
    public static function forStrategy(StrategyDefinition $definition): array
    {
        $out = [];
        foreach ($definition->blocks as $block) {
            foreach (self::BLOCK_TOOLS[$block->kind()] ?? [] as $tool) {
                $out[$tool] = true;
            }
        }

        return array_values(array_filter(self::KEYS, fn (string $k) => isset($out[$k])));
    }

    /**
     * Las herramientas en uso de cada espacio de trabajo, en el orden de `KEYS`.
     *
     * @param  Collection<int, Workspace>  $workspaces
     * @return array<string, list<string>> id del espacio de trabajo → claves
     */
    public static function inUse(Collection $workspaces): array
    {
        if ($workspaces->isEmpty()) {
            return [];
        }
        $ids = array_values($workspaces->map(fn (Workspace $w) => (string) $w->id)->all());
        $used = [];

        $parts = [
            self::part('flows', 'flows', $ids)->where('status', '!=', 'archived'),
            self::part('campaigns', 'campaigns', $ids),
            self::part('templates', 'templates', $ids)->whereNull('library_key')->where('status', '!=', 'archived'),
            self::part('onsite_widgets', 'onsite', $ids)->where('status', '!=', 'archived'),
            self::part('landing_pages', 'capturePages', $ids)->where('status', '!=', 'archived'),
            self::part('whatsapp_links', 'whatsappLinks', $ids)->where('status', 'active'),
            self::part('lead_ad_sources', 'leadAds', $ids)->where('status', '!=', 'disabled'),
            self::part('quote_calculators', 'quotes', $ids)->whereIn('status', ['active', 'paused']),
            self::part('onsite_banners', 'banners', $ids),
            self::part('loyalty_programs', 'loyalty', $ids)->whereIn('status', ['active', 'paused']),
            self::part('referral_programs', 'referrals', $ids)->whereIn('status', ['active', 'paused']),
            self::part('reviews', 'reviews', $ids),
            // La encuesta activa de un negocio de servicios vive en Reseñas aunque no tenga reseñas (0.78.0).
            self::part('survey_definitions', 'reviews', $ids)->whereIn('kind', ['nps', 'csat'])->where('status', 'active'),
            self::part('product_watches', 'watches', $ids)->whereIn('status', ['active', 'notified']),
            self::part('commerce_settings', 'watches', $ids)->whereRaw("JSON_VALUE(watches, '$.enabled') IN ('true', '1')"),
            self::part('commerce_settings', 'recommendations', $ids)->whereRaw("JSON_VALUE(recommendations, '$.enabled') IN ('true', '1')"),
        ];
        $query = array_shift($parts);
        foreach ($parts as $part) {
            $query->unionAll($part);
        }
        foreach ($query->get() as $row) {
            $used[(string) $row->workspace_id][(string) $row->tool] = true;
        }

        // Las estrategias activas o en pausa, por los bloques de su definición (en memoria: el registro es fijo).
        $byStrategy = [];
        foreach (StrategyRegistry::all() as $definition) {
            $byStrategy[$definition->key] = self::forStrategy($definition);
        }
        foreach (DB::table('workspace_strategies')->whereIn('workspace_id', $ids)->whereIn('status', ['active', 'paused'])
            ->select('workspace_id', 'strategy_key')->get() as $row) {
            foreach ($byStrategy[(string) $row->strategy_key] ?? [] as $tool) {
                $used[(string) $row->workspace_id][$tool] = true;
            }
        }

        $out = [];
        foreach ($workspaces as $ws) {
            $set = $used[$ws->id] ?? [];
            // Las reseñas que se piden solas viven en los ajustes del espacio de trabajo (ya cargados: sin consulta).
            if (ReviewSettings::for($ws)['request']['enabled']) {
                $set['reviews'] = true;
            }
            foreach (self::FOLLOWS as $tool => $parents) {
                foreach ($parents as $parent) {
                    if (isset($set[$parent])) {
                        $set[$tool] = true;
                    }
                }
            }
            $out[$ws->id] = array_values(array_filter(self::KEYS, fn (string $k) => isset($set[$k])));
        }

        return $out;
    }

    /**
     * Lo que fijó una persona en cada espacio de trabajo, en una consulta.
     *
     * @param  list<string>  $workspaceIds
     * @return array<string, list<string>>
     */
    public static function pins(string $userId, array $workspaceIds): array
    {
        if ($workspaceIds === []) {
            return [];
        }
        $out = [];
        foreach (DB::table('onboarding_user_states')->where('user_id', $userId)->whereIn('workspace_id', $workspaceIds)
            ->whereNotNull('nav_pins')->get(['workspace_id', 'nav_pins']) as $row) {
            $out[(string) $row->workspace_id] = self::clean((array) json_decode((string) $row->nav_pins, true));
        }

        return $out;
    }

    /**
     * Claves válidas, sin repetir y en el orden de `KEYS`.
     *
     * @param  array<mixed>  $keys
     * @return list<string>
     */
    public static function clean(array $keys): array
    {
        $set = array_flip(array_filter(array_map(fn ($k) => is_string($k) ? $k : '', $keys)));

        return array_values(array_filter(self::KEYS, fn (string $k) => isset($set[$k])));
    }

    /** @param list<string> $ids */
    private static function part(string $table, string $tool, array $ids): Builder
    {
        return DB::table($table)->whereIn('workspace_id', $ids)->selectRaw('DISTINCT workspace_id, ? AS tool', [$tool]);
    }
}
