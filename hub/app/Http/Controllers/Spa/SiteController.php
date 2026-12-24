<?php

declare(strict_types=1);

namespace App\Http\Controllers\Spa;

use App\Analytics\Ch;
use App\Domain\Sites\Actions\CreateConnectCode;
use App\Domain\Sites\Actions\DisconnectSite;
use App\Domain\Sites\Actions\RemoveSite;
use App\Domain\Sites\Actions\RotateSiteSecret;
use App\Domain\Sites\Actions\SendSiteCommand;
use App\Domain\Sites\Addresses\DecideSiteAddress;
use App\Domain\Sites\Health\SiteHealth;
use App\Domain\Sites\Http\SitePresenter;
use App\Domain\Sites\Models\Site;
use App\Domain\Sites\Models\SiteAddress;
use App\Domain\Sites\Queries\ConnectOptions;
use App\Domain\Sites\Queries\ReconciliationQuery;
use App\Domain\Sites\Sales\SiteSales;
use App\Domain\Sites\Support\PluginRelease;
use App\Domain\Sites\Support\RotationInProgress;
use App\Domain\Sites\Support\SiteCapabilities;
use App\Domain\Workspaces\Actions\RecordAuditLog;
use App\Domain\Workspaces\Models\User;
use App\Http\Controllers\Spa\Concerns\Presenters;
use App\Support\Tenancy\CurrentWorkspace;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use RuntimeException;
use Throwable;

final class SiteController
{
    public function __construct(private readonly CurrentWorkspace $current, private readonly SitePresenter $presenter) {}

    /** GET /api/w/{workspace}/sites — con el semáforo de salud de cada sitio (U4). */
    public function index(SiteHealth $health): JsonResponse
    {
        Gate::authorize('ws.viewSites');
        $sites = Site::query()->listed()->orderBy('created_at')->get();
        $status = $health->forSites($this->current->get(), $sites);

        return response()->json(['sites' => $sites->map(fn (Site $s) => Presenters::site($s) + ['health_status' => $status[$s->id] ?? null])]);
    }

    /** GET /api/w/{workspace}/sites/removed — las tiendas que alguien quitó y si sus ventas siguen contando (0.84.0). */
    public function removed(SiteSales $sales): JsonResponse
    {
        Gate::authorize('ws.manageSites');
        $sites = Site::query()->whereNotNull('removed_at')->orderByDesc('removed_at')->limit(20)->get();

        return response()->json(['sites' => $sites->map(fn (Site $s) => Presenters::site($s) + ['removed_at' => $s->removed_at?->toIso8601String(), 'sales' => $sales->summary($s)])]);
    }

    /** GET /api/w/{workspace}/sites/{site}/sales — cuántos pedidos tiene y cuántos están repetidos en otra tienda (0.84.0). */
    public function sales(string $site, SiteSales $sales): JsonResponse
    {
        Gate::authorize('ws.manageSites');

        return response()->json(['sales' => $sales->summary($this->find($site, removed: true))]);
    }

    /** PUT /api/w/{workspace}/sites/{site}/sales {sales: keep|repeated|all} — qué cuenta de una tienda que quitaste (0.84.0). */
    public function saveSales(Request $request, string $site, SiteSales $sales): JsonResponse
    {
        Gate::authorize('ws.manageSites');
        $model = $this->find($site, removed: true);
        $data = $request->validate(['sales' => ['required', 'string', 'in:'.implode(',', SiteSales::CHOICES)]]);
        $sales->decide($model, (string) $data['sales']);

        return response()->json(['sales' => $sales->summary($model)]);
    }

    /** GET /api/w/{workspace}/sites/{site} */
    public function show(string $site, ReconciliationQuery $reconciliation): JsonResponse
    {
        Gate::authorize('ws.viewSites');
        $model = $this->find($site);
        // Con la línea de código no hay pedidos que cuadrar ni lotes que rechazar (0.95.0).
        if (! $model->can(SiteCapabilities::COMMANDS)) {
            return response()->json(['site' => $this->present($model), 'reconciliation' => null, 'rejections' => [], 'events_24h' => []]);
        }

        $rejections = DB::table('ingest_rejections')
            ->where('workspace_id', $model->workspace_id)->where('site_id', $model->id)
            ->where('created_at', '>=', now()->subDays(7))
            ->orderByDesc('id')->limit(20)
            ->get(['event_id', 'event', 'reason', 'detail', 'created_at']);

        $events24h = [];
        try {
            $events24h = Ch::forWorkspace($this->current->get())->select(
                // Solo lo que mandan su WordPress y sus visitas: lo que pasa en la plataforma no dice si el sitio envía datos (0.84.0).
                "SELECT event, count() AS c FROM events WHERE workspace_id = {workspace_id:UInt32} AND site_id = {site:UInt32} AND source_type IN ('server', 'browser')
                   AND received_at >= now() - INTERVAL 1 DAY GROUP BY event ORDER BY c DESC LIMIT 30",
                ['site' => $model->ch_id],
            );
        } catch (Throwable) {
            // ClickHouse caído: el panel sigue funcionando sin este bloque.
        }

        return response()->json([
            'site' => $this->present($model),
            'reconciliation' => $reconciliation->handle($model),
            'rejections' => $rejections,
            'events_24h' => $events24h,
        ]);
    }

    /** PUT /api/w/{workspace}/sites/{site}/addresses/{address} {answer: copy|moved|both} — qué es la otra dirección (0.84.0). */
    public function address(Request $request, string $site, string $address, DecideSiteAddress $decide): JsonResponse
    {
        Gate::authorize('ws.manageSites');
        $model = $this->find($site);
        $row = SiteAddress::findByPublicId($address);
        // Las de una web con la línea de código tienen las suyas (`WebSiteController`): aquí nada espera ni se guarda aparte.
        abort_if($row === null || $row->site_id !== $model->id || ! $model->can(SiteCapabilities::COMMANDS), 404);
        $data = $request->validate(['answer' => ['required', 'string', 'in:'.implode(',', DecideSiteAddress::ANSWERS)]]);
        /** @var User $user */
        $user = $request->user();

        return response()->json(['site' => $this->present($decide->handle($model, $row, (string) $data['answer'], $user->id))]);
    }

    /** GET /api/w/{workspace}/sites/connect-options?site_url= — ¿es una tienda que ya tenías en otra dirección? (0.84.0). */
    public function connectOptions(Request $request, ConnectOptions $options): JsonResponse
    {
        Gate::authorize('ws.manageSites');
        $data = $request->validate(['site_url' => ['nullable', 'url', 'max:2048']]);

        return response()->json($options->handle($data['site_url'] ?? null));
    }

    /** POST /api/w/{workspace}/sites/connect-codes */
    public function connectCode(Request $request, CreateConnectCode $create): JsonResponse
    {
        Gate::authorize('ws.manageSites');
        $data = $request->validate([
            'site_url' => ['nullable', 'url', 'max:2048', 'required_with:return_url,nonce'],
            'nonce' => ['nullable', 'string', 'regex:/^[A-Za-z0-9_-]{16,64}$/'],
            'return_url' => ['nullable', 'url', 'max:2048'],
            'platform' => ['nullable', 'in:woocommerce,wordpress'],
            'name' => ['nullable', 'string', 'max:255'],
            'same_as' => ['nullable', 'string', 'max:40'],
        ]);
        /** @var User $user */
        $user = $request->user();

        return response()->json($create->handle($this->current->get(), $user, $data), 201);
    }

    /** POST /api/w/{workspace}/sites/{site}/rotate-secret */
    public function rotate(string $site, RotateSiteSecret $rotate): JsonResponse
    {
        Gate::authorize('ws.manageSites');
        try {
            $rotate->handle($this->find($site));
        } catch (RotationInProgress $e) {
            return response()->json(['message' => $e->getMessage()], 409);
        } catch (RuntimeException $e) {
            return response()->json(['message' => $e->getMessage()], 502);
        }

        return response()->json(['ok' => true]);
    }

    /** POST /api/w/{workspace}/sites/{site}/disconnect */
    public function disconnect(string $site, DisconnectSite $disconnect): JsonResponse
    {
        Gate::authorize('ws.manageSites');
        $disconnect->handle($this->find($site));

        return response()->json(['ok' => true]);
    }

    /** DELETE /api/w/{workspace}/sites/{site} {sales?: keep|repeated|all} — lo quita de las listas; sus datos se conservan (0.79.0). */
    public function destroy(Request $request, string $site, RemoveSite $remove): JsonResponse
    {
        Gate::authorize('ws.manageSites');
        $data = $request->validate(['sales' => ['nullable', 'string', 'in:'.implode(',', SiteSales::CHOICES)]]);
        $remove->handle($this->find($site), (string) ($data['sales'] ?? SiteSales::KEEP));

        return response()->json(['ok' => true]);
    }

    /** POST /api/w/{workspace}/sites/{site}/commands/{command} — comandos permitidos desde el panel en la Fase 0. */
    public function command(Request $request, string $site, string $command, SendSiteCommand $send, RecordAuditLog $audit): JsonResponse
    {
        // 0.67.0 (auditoría D7): el diagnóstico trae versiones de WordPress, PHP y los errores recientes del plugin.
        $allowed = ['site.diagnostics' => 'ws.manageSites', 'catalog.resync' => 'ws.manageSites', 'backfill.start' => 'ws.manageSites', 'outbox.retry' => 'ws.manageSites'];
        if (! isset($allowed[$command])) {
            return response()->json(['message' => __('Comando no disponible.')], 404);
        }
        Gate::authorize($allowed[$command]);
        $model = $this->find($site);
        $args = $command === 'backfill.start' ? $request->validate([
            'from' => ['nullable', 'date_format:Y-m-d'],
            'restart' => ['nullable', 'boolean'],
        ]) : [];
        if ($command === 'outbox.retry' && PluginRelease::older($model->getAttribute('plugin_version'), PluginRelease::OUTBOX_RETRY)) {
            return response()->json(['message' => __('Tu sitio tiene un plugin anterior al :version. Actualízalo o, en tu WordPress, abre Imagina Growth y toca «Volver a intentar los que fallaron».', ['version' => PluginRelease::OUTBOX_RETRY])], 422);
        }
        try {
            $data = $send->handle($model, $command, $args);
        } catch (RuntimeException $e) {
            return response()->json(['message' => $e->getMessage()], 502);
        }
        if ($command === 'outbox.retry') {
            // El aviso baja ya; el siguiente reporte del plugin (cada hora) trae la cifra que quede.
            $model->forceFill(['health' => array_replace($model->health ?? [], ['outbox_dead' => max(0, (int) ($data['dead'] ?? 0))])])->save();
        }
        if ($command !== 'site.diagnostics') {
            $audit->handle('site.command', $model, ['command' => $command] + $args, $model->workspace_id);
        }

        return response()->json(['data' => $data]);
    }

    /** @return array<string, mixed> */
    private function present(Site $site): array
    {
        return $this->presenter->detail($this->current->get(), $site);
    }

    private function find(string $publicId, bool $removed = false): Site
    {
        $site = Site::findByPublicId($publicId);
        abort_if($site === null || (! $removed && $site->removed_at !== null), 404);

        return $site;
    }
}
