<?php

declare(strict_types=1);

namespace App\Http\Controllers\Connector;

use App\Domain\Commerce\Models\Product;
use App\Domain\Commerce\Models\ProductCategory;
use App\Domain\Sites\Actions\UpdateBackfillState;
use App\Domain\Sites\Models\Site;
use App\Domain\Sites\Models\SiteAddress;
use App\Domain\Sites\Support\PluginRelease;
use App\Domain\Sites\Support\SiteConfig;
use App\Domain\Sites\Support\SiteSignatures;
use App\Domain\Workspaces\Models\Workspace;
use App\Ingest\Schema\SchemaRegistry;
use App\Support\Tenancy\CurrentWorkspace;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Endpoints firmados del sitio (api-connector.md §5). VerifySiteSignature ya
 * autenticó la petición y activó el espacio de trabajo.
 */
final class SiteApiController
{
    public function __construct(private readonly CurrentWorkspace $current, private readonly SiteConfig $config) {}

    /**
     * GET /v1/s/config[?plugin_version=X.Y.Z]. Desde la 0.1.4 el plugin informa aquí su versión (va firmada en la
     * consulta con la v2): el hub la guarda enseguida, sin esperar al latido, y desde ahí le firma los comandos en v2.
     *
     * Desde otra dirección de la tienda (0.84.0, §4.3) `address` dice cómo va la pregunta y no se anota nada de quien lee.
     */
    public function config(Request $request): JsonResponse
    {
        $site = $this->site($request);
        /** @var Workspace $ws */
        $ws = $this->current->get();
        $reported = $request->query('plugin_version');
        $address = $request->attributes->get('igr_address');
        $address = $address instanceof SiteAddress ? $address : null;
        if ($address === null && is_string($reported) && preg_match('/^\d{1,4}\.\d{1,4}\.\d{1,4}$/', $reported) === 1 && $reported !== $site->getAttribute('plugin_version')) {
            $site->forceFill(['plugin_version' => $reported])->save();
        }

        $config = $this->config->for($site, $ws);
        // Con esta huella el hub sabe si el plugin ya tiene los ajustes de hoy (`igr:sites:push-config`, 0.78.0).
        if ($address === null) {
            SiteConfig::remember($site, 'read', SiteConfig::hash($config));
        }

        return response()->json(['site_id' => $site->publicId()] + $config + [
            // La última versión del contrato de eventos que acepta este hub (0.75.0): el plugin no manda una más nueva.
            'events' => ['schema_version' => SchemaRegistry::VERSION],
            'min_plugin_version' => config('igr.min_plugin_version'),
            'plugin' => PluginRelease::forSite($site),
            // Versiones de la firma que acepta y usa el hub (api-connector.md §2.3).
            'signature' => SiteSignatures::advertised(),
            // ¿Esta es la tienda, una copia de prueba o falta que el dueño lo diga? (0.84.0, plugin 0.1.30)
            'address' => [
                'status' => $address === null ? 'ok' : ($address->isCopy() ? 'copy' : 'pending'),
                'url' => $site->url,
                'answer_url' => rtrim((string) config('app.url'), '/').'/w/'.$ws->publicId().'/sitios/'.$site->publicId(),
            ],
        ]);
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
            // Lo que sale del archivo de la tienda (0.95.0) no es del plugin, que lo daría por borrado. El código de esas categorías empieza por «c».
            ->when($type === 'product', fn ($q) => $q->whereNull('product_feed_id'), fn ($q) => $q->where('external_id', 'not like', 'c%'))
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
