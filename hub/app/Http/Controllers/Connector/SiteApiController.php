<?php

declare(strict_types=1);

namespace App\Http\Controllers\Connector;

use App\Domain\Commerce\Models\Product;
use App\Domain\Commerce\Models\ProductCategory;
use App\Domain\Commerce\Support\EarlyCapture;
use App\Domain\Consent\Actions\ConsentTexts;
use App\Domain\Consent\Support\ConsentMode;
use App\Domain\Loyalty\Models\LoyaltyProgram;
use App\Domain\Loyalty\Models\LoyaltyReward;
use App\Domain\Messaging\Push\ShopperPush;
use App\Domain\Recommendations\Models\CommerceSettings;
use App\Domain\Referrals\Support\UniqueCodes;
use App\Domain\Reviews\Support\ProductQa;
use App\Domain\Sites\Actions\UpdateBackfillState;
use App\Domain\Sites\Models\Site;
use App\Domain\Sites\Support\PluginRelease;
use App\Domain\Sites\Support\SiteSignatures;
use App\Domain\Workspaces\Models\Workspace;
use App\Ingest\Schema\SchemaRegistry;
use App\Support\Tenancy\CurrentWorkspace;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * Endpoints firmados del sitio (api-connector.md §5). VerifySiteSignature ya
 * autenticó la petición y activó el espacio de trabajo.
 */
final class SiteApiController
{
    public function __construct(private readonly CurrentWorkspace $current, private readonly ConsentTexts $consentTexts) {}

    /**
     * GET /v1/s/config[?plugin_version=X.Y.Z]. Desde la 0.1.4 el plugin informa aquí su versión (va firmada en la
     * consulta con la v2): el hub la guarda enseguida, sin esperar al latido, y desde ahí le firma los comandos en v2.
     */
    public function config(Request $request): JsonResponse
    {
        $site = $this->site($request);
        /** @var Workspace $ws */
        $ws = $this->current->get();
        $reported = $request->query('plugin_version');
        if (is_string($reported) && preg_match('/^\d{1,4}\.\d{1,4}\.\d{1,4}$/', $reported) === 1 && $reported !== $site->getAttribute('plugin_version')) {
            $site->forceFill(['plugin_version' => $reported])->save();
        }

        return response()->json([
            'site_id' => $site->publicId(),
            'workspace' => [
                'id' => $ws->publicId(),
                'name' => $ws->name,
                'country' => $ws->country,
                'timezone' => $ws->timezone,
                'currency' => $ws->currency,
                'locale' => $ws->locale,
            ],
            // La captura temprana la decide el espacio de trabajo (cumplimiento.md §3.2), no el valor por defecto del sitio.
            'settings' => array_replace($site->effectiveSettings(), ['early_capture' => EarlyCapture::enabled($ws)]),
            'consent' => [
                'mode' => ConsentMode::chosen($ws),
                'privacy_policy_url' => $ws->getAttribute('privacy_policy_url'),
                'texts' => $this->consentTexts->current($ws),
            ],
            'measurement' => $this->measurement(),
            'onsite' => $this->onsite($site),
            // Avisos del navegador (0.57.0): la llave pública VAPID del sitio y la versión del service worker, o null.
            'push' => ShopperPush::config($site, $ws),
            // La última versión del contrato de eventos que acepta este hub (0.75.0): el plugin no manda una más nueva.
            'events' => ['schema_version' => SchemaRegistry::VERSION],
            'min_plugin_version' => config('igr.min_plugin_version'),
            'plugin' => PluginRelease::forSite($site),
            // Versiones de la firma que acepta y usa el hub (api-connector.md §2.3).
            'signature' => SiteSignatures::advertised(),
        ]);
    }

    /**
     * Módulos de la Fase 3 que el plugin pinta solo si están activos en el hub
     * (api-connector.md §5.1, connector/CLAUDE.md §10): «Gana N puntos» y «Mis
     * recompensas» con el programa de fidelización activo, «Usar saldo» también
     * (el saldo es parte del programa), «avísame» si los avisos están encendidos y, desde la 0.34.0 (W8, plugin
     * 0.1.12), las recomendaciones solas en la ficha y en el carrito. Desde la 0.56.0 (plugin 0.1.19):
     * `points_checkout`, el canje de puntos en el checkout (programa activo con alguna recompensa activa que no sea de
     * saldo), y `affiliate_codes`, el código de un solo uso por clic (algún afiliado activo con códigos únicos). Un
     * plugin anterior ignora las claves nuevas.
     * `product_qa` (0.56.0, plugin 0.1.19): las preguntas de la ficha, con reseñas en el plan y la función encendida.
     * `push` (0.57.0, plugin 0.1.20): los avisos del navegador (`ShopperPush::enabledFor`: tienda, plan y encendido).
     *
     * @return array{loyalty: bool, wallet: bool, product_watch: bool, reco_product: bool, reco_cart: bool, points_checkout: bool, affiliate_codes: bool, product_qa: bool, push: bool}
     */
    private function onsite(Site $site): array
    {
        $program = LoyaltyProgram::query()->where('status', 'active')->first();
        $loyalty = $program !== null;
        $commerce = CommerceSettings::current();

        return [
            'loyalty' => $loyalty,
            'wallet' => $loyalty,
            'product_watch' => $commerce->watchSettings()['enabled'],
        ] + $commerce->autoRecommendations() + [
            'points_checkout' => $program !== null && LoyaltyReward::query()->where('program_id', $program->id)->where('status', 'active')->where('kind', '!=', 'wallet')->exists(),
            'affiliate_codes' => UniqueCodes::anyEnabled(),
            'product_qa' => ProductQa::enabledFor($this->current->get()),
            'push' => ShopperPush::enabledFor($site, $this->current->get()),
        ];
    }

    /**
     * Píxeles del modo «completo» (api-connector.md §5.1). El ID del píxel es
     * público; los tokens de las APIs nunca salen del hub.
     *
     * @return array{mode: string, pixels: array<string, string>}
     */
    private function measurement(): array
    {
        $rows = DB::table('ad_destinations')
            ->where('workspace_id', $this->current->id())
            ->where('status', 'active')
            ->where('mode', 'full')
            ->whereNotNull('pixel_id')
            ->get(['platform', 'pixel_id']);
        $pixels = [];
        foreach ($rows as $row) {
            $pixels[(string) $row->platform] = (string) $row->pixel_id;
        }

        return ['mode' => $pixels === [] ? 'server_only' : 'full', 'pixels' => $pixels];
    }

    /** GET /v1/s/catalog/hashes?type=product|category&cursor=&limit= */
    public function catalogHashes(Request $request): JsonResponse
    {
        $site = $this->site($request);
        $type = $request->query('type', 'product') === 'category' ? 'category' : 'product';
        $limit = min(5000, max(1, (int) $request->query('limit', 1000)));
        $cursor = (string) $request->query('cursor', '');

        $query = ($type === 'product' ? Product::query() : ProductCategory::query())
            ->where('site_id', $site->id)
            ->whereNull('deleted_at')
            ->when($cursor !== '', fn ($q) => $q->where('external_id', '>', $cursor))
            ->orderBy('external_id')
            ->limit($limit + 1);

        $rows = $query->get(['external_id', 'content_hash']);
        $next = null;
        if ($rows->count() > $limit) {
            $rows = $rows->take($limit);
            $next = (string) $rows->last()?->external_id;
        }

        return response()->json([
            'items' => $rows->map(fn ($r) => ['id' => (string) $r->external_id, 'hash' => (string) $r->content_hash])->values(),
            'next_cursor' => $next,
        ]);
    }

    /** PUT /v1/s/backfill */
    public function backfill(Request $request, UpdateBackfillState $update): JsonResponse
    {
        $data = $request->validate([
            'status' => ['required', 'in:queued,running,paused,completed,failed'],
            'from' => ['nullable', 'date_format:Y-m-d'],
            'started_at' => ['nullable', 'date'],
            'finished_at' => ['nullable', 'date'],
            'phase' => ['nullable', 'string', 'max:40'],
            'entities' => ['nullable', 'array', 'max:20'],
            'entities.*.total' => ['nullable', 'integer', 'min:0'],
            'entities.*.sent' => ['nullable', 'integer', 'min:0'],
            'reconciliation' => ['nullable', 'array'],
            'reconciliation.currency' => ['nullable', 'string', 'size:3'],
            'reconciliation.generated_at' => ['nullable', 'date'],
            'reconciliation.orders_by_status' => ['nullable', 'array', 'max:100'],
            'reconciliation.orders_by_status.*.count' => ['required_with:reconciliation.orders_by_status', 'integer', 'min:0'],
            'reconciliation.orders_by_status.*.total' => ['required_with:reconciliation.orders_by_status', 'regex:/^-?\d{1,16}(\.\d{1,6})?$/'],
            'reconciliation.refunds' => ['nullable', 'array'],
            'error' => ['nullable', 'string', 'max:1000'],
        ]);
        $update->handle($this->site($request), $data);

        return response()->json(['ok' => true]);
    }

    private function site(Request $request): Site
    {
        /** @var Site $site */
        $site = $request->attributes->get('igr_site');

        return $site;
    }
}
