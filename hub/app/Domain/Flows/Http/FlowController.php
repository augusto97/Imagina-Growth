<?php

declare(strict_types=1);

namespace App\Domain\Flows\Http;

use App\Domain\Campaigns\Support\CampaignCoupon;
use App\Domain\Commerce\Coupons\NeedRule;
use App\Domain\Consent\Policy\ChatGuard;
use App\Domain\Contacts\Http\ContactAccess;
use App\Domain\Contacts\Models\Contact;
use App\Domain\Flows\Actions\ChangeFlowStatus;
use App\Domain\Flows\Actions\CreateFlowFromLibrary;
use App\Domain\Flows\Actions\DuplicateFlow;
use App\Domain\Flows\Actions\EnrollContacts;
use App\Domain\Flows\Actions\RotateFlowWebhookToken;
use App\Domain\Flows\Actions\SaveFlow;
use App\Domain\Flows\Actions\StartTestRun;
use App\Domain\Flows\Console\DateTriggersCommand;
use App\Domain\Flows\Engine\Handlers\SendPushHandler;
use App\Domain\Flows\Graph\NodeTypes;
use App\Domain\Flows\Health\FlowHealth;
use App\Domain\Flows\Library\FlowLibrary;
use App\Domain\Flows\Library\LibraryAdapter;
use App\Domain\Flows\Library\LibraryCatalog;
use App\Domain\Flows\Library\LibraryDiscount;
use App\Domain\Flows\Library\LibraryNeeds;
use App\Domain\Flows\Library\LibraryPreview;
use App\Domain\Flows\Models\Flow;
use App\Domain\Flows\Models\FlowRun;
use App\Domain\Flows\Models\FlowVersion;
use App\Domain\Flows\Queries\FlowAnalytics;
use App\Domain\Flows\Queries\FlowListResults;
use App\Domain\Flows\Queries\UndoneSteps;
use App\Domain\Flows\Says\SaidQuotes;
use App\Domain\Flows\Support\FlowChannels;
use App\Domain\Flows\Support\FlowRules;
use App\Domain\Flows\Support\InvalidFlow;
use App\Domain\Flows\Support\LibraryCopies;
use App\Domain\Flows\Support\OrderFilterOptions;
use App\Domain\Flows\Support\SecondPurchaseDays;
use App\Domain\Flows\Support\TemplatePreview;
use App\Domain\Flows\Support\TemplateRef;
use App\Domain\Flows\Support\TriggerData;
use App\Domain\Flows\Watches\WatchedMoments;
use App\Domain\Flows\Watches\WatchedRun;
use App\Domain\Flows\Watches\WatchRule;
use App\Domain\Flows\Watches\WatchWords;
use App\Domain\Inbox\Models\InboxTeam;
use App\Domain\Inbox\Outcomes\CloseOutcomes;
use App\Domain\Intelligence\Ai\Agent\Models\AgentSettings;
use App\Domain\Messaging\Channels\DriverRegistry;
use App\Domain\Messaging\Enums\Channel;
use App\Domain\Messaging\Models\ChannelAccount;
use App\Domain\Messaging\Push\PushPayload;
use App\Domain\Messaging\Support\WhatsAppSender;
use App\Domain\Segments\Library\SegmentLibrary;
use App\Domain\Segments\Models\Segment;
use App\Domain\Services\Leads\Close\LostReasons;
use App\Domain\Services\Leads\Models\LeadPipeline;
use App\Domain\Services\Leads\Support\LeadDefaults;
use App\Domain\Services\Verticals\VerticalCatalog;
use App\Domain\Strategies\Support\StrategyContext;
use App\Domain\Workspaces\Actions\RecordAuditLog;
use App\Domain\Workspaces\Models\User;
use App\Ingest\Schema\SchemaRegistry;
use App\Support\EditRevision;
use App\Support\Ids\PrefixedId;
use App\Support\Phone\Phone;
use App\Support\Tenancy\CurrentWorkspace;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;

/** API de flujos de la SPA (modulos.md M09). Dentro de /api/w/{workspace}. */
final class FlowController
{
    use FindsFlow;

    public function __construct(private readonly CurrentWorkspace $current) {}

    /**
     * GET flows: la lista con lo que hizo cada uno (los últimos 30 días: entraron, en curso, lograron la meta) y su
     * resultado del mes (dinero generado, metas, mensajes, el grupo de control y la minigráfica: FlowListResults), más la
     * estrategia que lo usa si viene de la biblioteca y, desde la 0.61.0, sus canales y cuántos pasos tiene. Las activas llevan su
     * estado en palabras (0.89.0, FlowHealth); si la última revisión tiene más de diez minutos, se pide otra en la cola.
     */
    public function index(FlowListResults $results): JsonResponse
    {
        Gate::authorize('ws.viewDashboards');
        $flows = Flow::query()->where('status', '!=', Flow::ARCHIVED)->orderByRaw("FIELD(status, 'active', 'paused', 'draft')")->orderBy('name')->get();
        $stats = DB::table('flow_runs')->where('workspace_id', $this->current->id())->whereIn('flow_id', $flows->pluck('id'))
            ->where(fn ($q) => $q->whereNull('trigger_key')->orWhere('trigger_key', 'not like', 'test:%'))
            ->where('started_at', '>=', now()->subDays(30))
            ->selectRaw("flow_id, COUNT(*) AS entered, SUM(status IN ('active', 'waiting')) AS live, SUM(exit_reason = 'goal_reached' AND is_holdout = 0) AS converted, SUM(exit_reason = ?) AS not_needed, ".FlowHealth::PEOPLE,
                [WatchedRun::REASON, now()->subDays(7)])
            ->groupBy('flow_id')->get()->keyBy('flow_id');
        $archived = Flow::query()->where('status', Flow::ARCHIVED)->count();
        $ws = $this->current->get();
        $month = $results->handle($ws, array_values(array_map(strval(...), $flows->pluck('id')->all())));
        // Los canales y los pasos de cada una (0.61.0): los de su última versión, la que se edita o la publicada, en una consulta.
        $graphs = FlowVersion::query()->whereIn('flow_id', $flows->pluck('id'))
            ->whereRaw('version = (SELECT MAX(v2.version) FROM flow_versions v2 WHERE v2.flow_id = flow_versions.flow_id)')
            ->get(['flow_id', 'graph'])->keyBy('flow_id');
        // Las activas que se quedaron sin un canal (0.78.0): lo que está enviando es la versión publicada, no el borrador.
        $active = $flows->where('status', Flow::ACTIVE)->whereNotNull('current_version_id')->values();
        $published = FlowHealth::versions($active);
        $connected = FlowChannels::connected();
        $health = FlowHealth::of($ws, $active, $published, $connected, $stats->map(fn ($s): array => ['week' => (int) $s->week, 'month' => (int) $s->month])->all());
        FlowHealth::refresh($ws);

        return response()->json([
            'data' => $flows->map(fn (Flow $f) => FlowPresenter::summary($f, [
                'entered' => (int) ($stats->get($f->id)->entered ?? 0),
                'live' => (int) ($stats->get($f->id)->live ?? 0),
                'converted' => (int) ($stats->get($f->id)->converted ?? 0),
                // Las que terminaron porque ya no hacía falta (0.93.0): le contestaron, pagó, confirmó.
                'not_needed' => (int) ($stats->get($f->id)->not_needed ?? 0),
            ]) + [
                'month' => $month['flows'][(string) $f->id] ?? null,
                'strategy' => $f->template_key !== null ? LibraryCatalog::strategy((string) $f->template_key) : null,
                'channels' => LibraryCatalog::channels(self::graphOf($graphs->get($f->id))),
                'missing_channels' => $connected->missing(self::graphOf($published->get($f->id))),
                'health' => $health[(string) $f->id] ?? null,
                'steps' => max(0, count((array) (self::graphOf($graphs->get($f->id))['nodes'] ?? [])) - 1),
            ])->values(),
            'archived_count' => $archived,
            'meta' => ['month' => $month['month'], 'currency' => (string) ($ws->currency ?: 'COP'), 'control_days' => FlowListResults::CONTROL_DAYS, 'min_group' => FlowListResults::MIN_GROUP,
                'totals' => $month['totals'], 'window_days' => $month['window_days']],
        ]);
    }

    /**
     * El grafo de una versión (o null).
     *
     * @return array<string, mixed>|null
     */
    private static function graphOf(?FlowVersion $version): ?array
    {
        return $version !== null && is_array($version->graph) ? $version->graph : null;
    }

    /** GET flows/archived (0.81.0): las archivadas, la última primero, para recuperarlas o duplicarlas. */
    public function archived(): JsonResponse
    {
        Gate::authorize('ws.viewDashboards');
        $flows = Flow::query()->where('status', Flow::ARCHIVED)->orderByDesc('updated_at')->orderByDesc('id')->limit(200)->get();

        return response()->json(['data' => $flows->map(fn (Flow $f) => FlowPresenter::summary($f))->values()]);
    }

    /** POST flows/{flow}/duplicate (0.81.0): una copia en borrador, apagada. */
    public function duplicate(Request $request, string $flow, DuplicateFlow $duplicate, SaveFlow $save): JsonResponse
    {
        Gate::authorize('ws.manageMarketing');
        /** @var User $user */
        $user = $request->user();
        $copy = $duplicate->handle($this->find($flow), $user->id);

        return response()->json(FlowPresenter::detail($copy, $save->issues($copy), true), 201);
    }

    /** POST flows */
    public function store(Request $request, SaveFlow $save): JsonResponse
    {
        Gate::authorize('ws.manageMarketing');
        $data = $request->validate([
            'name' => ['required', 'string', 'max:160'], 'description' => ['nullable', 'string', 'max:500'],
            // «Crear automatización al entrar» desde una columna del embudo (0.46.0): nace con el disparador de esa etapa.
            'lead_stage' => ['nullable', 'array'],
            'lead_stage.pipeline' => ['required_with:lead_stage', 'string', 'max:40'],
            'lead_stage.stage' => ['required_with:lead_stage', 'string', 'max:32'],
        ]);
        // Desde cero, lo primero es elegir cuándo empieza (0.84.0): antes nacía como «Inscripción manual».
        $trigger = ['type' => null];
        if (isset($data['lead_stage'])) {
            $pipeline = LeadPipeline::findByPublicId((string) $data['lead_stage']['pipeline']);
            $stage = (string) $data['lead_stage']['stage'];
            if ($pipeline === null || $pipeline->stage($stage) === null) {
                throw ValidationException::withMessages(['lead_stage' => __('Esa etapa no existe en el embudo.')]);
            }
            $trigger = self::stageTrigger($pipeline, $stage);
        }
        unset($data['lead_stage']);
        /** @var User $user */
        $user = $request->user();
        $result = $this->run(fn () => $save->handle(null, $data + ['trigger' => $trigger, 'graph' => SaveFlow::emptyGraph()], $user->id));

        return response()->json(FlowPresenter::detail($result['flow'], $result['issues'], true), 201);
    }

    /**
     * El disparador «un lead entra a esta etapa de este embudo» (`lead.stage_changed` con `to` y `pipeline_id`, v11).
     *
     * @return array<string, mixed>
     */
    public static function stageTrigger(LeadPipeline $pipeline, string $stage): array
    {
        return ['type' => 'event', 'event' => 'lead.stage_changed', 'filters' => [
            ['prop' => 'to', 'operator' => 'eq', 'value' => $stage],
            ['prop' => 'pipeline_id', 'operator' => 'eq', 'value' => $pipeline->publicId()],
        ]];
    }

    /** GET flows/{flow} */
    public function show(string $flow, SaveFlow $save): JsonResponse
    {
        Gate::authorize('ws.viewDashboards');
        $model = $this->find($flow);

        return response()->json(FlowPresenter::detail($model, $save->issues($model), Gate::allows('ws.manageMarketing')));
    }

    /** PATCH flows/{flow}: ajustes y grafo del borrador */
    public function update(Request $request, string $flow, SaveFlow $save): JsonResponse
    {
        Gate::authorize('ws.manageMarketing');
        $model = $this->find($flow);
        $data = $request->validate([
            'name' => ['sometimes', 'string', 'max:160'],
            'description' => ['sometimes', 'nullable', 'string', 'max:500'],
            'trigger' => ['sometimes', 'array'],
            'goal' => ['sometimes', 'nullable', 'array'],
            'reentry_policy' => ['sometimes', 'array'],
            'exclusions' => ['sometimes', 'array', 'max:20'],
            'holdout_pct' => ['sometimes', 'integer'],
            'graph' => ['sometimes', 'array'],
            'graph.nodes' => ['sometimes', 'array', 'max:120'],
            'graph.edges' => ['sometimes', 'array', 'max:300'],
        ]);
        $result = $this->run(fn () => DB::transaction(function () use ($request, $model, $save, $data): array {
            $locked = Flow::query()->whereKey($model->id)->lockForUpdate()->firstOrFail();
            EditRevision::check($request->input('base_revision'), SaveFlow::revision($locked));

            return $save->handle($locked, $data);
        }));

        return response()->json(FlowPresenter::detail($result['flow'], $result['issues'], true));
    }

    /** DELETE flows/{flow}: borra un borrador que nunca corrió; si corrió, se archiva. */
    public function destroy(string $flow, ChangeFlowStatus $status, RecordAuditLog $audit): JsonResponse
    {
        Gate::authorize('ws.manageMarketing');
        $model = $this->find($flow);
        if ($model->current_version_id === null && ! FlowRun::query()->where('flow_id', $model->id)->exists()) {
            FlowVersion::query()->where('flow_id', $model->id)->delete();
            $model->delete();
            $audit->handle('flow.deleted', $model, ['name' => $model->name], $model->workspace_id);

            return response()->json(['deleted' => true]);
        }
        $this->run(fn () => $status->handle($model, Flow::ARCHIVED));

        return response()->json(['deleted' => false, 'archived' => true]);
    }

    /**
     * POST flows/{flow}/webhook-token (0.67.0, auditoría C15): «Regenerar la URL» del webhook de entrada. La de antes deja
     * de valer en el momento.
     */
    public function rotateWebhookToken(Request $request, string $flow, RotateFlowWebhookToken $rotate, SaveFlow $save): JsonResponse
    {
        Gate::authorize('ws.manageMarketing');
        $model = $this->find($flow);
        if (! in_array('webhook', [$model->trigger['type'] ?? null, $model->editing()['trigger']['type'] ?? null], true)) {
            abort(404);
        }
        $rotate->handle($model, (string) $request->user()?->getAuthIdentifier());

        return response()->json(FlowPresenter::detail($model->refresh(), $save->issues($model), true));
    }

    /** POST flows/{flow}/restore/{version}: copia una versión publicada al borrador */
    public function restore(string $flow, string $version, SaveFlow $save): JsonResponse
    {
        Gate::authorize('ws.manageMarketing');
        $model = $this->find($flow);
        $source = FlowVersion::query()->where('flow_id', $model->id)->whereKey(PrefixedId::decode(FlowVersion::ID_PREFIX, $version) ?? '-')->firstOrFail();
        $save->saveDraft($model, (array) $source->graph);
        // Con el disparador, la meta y las reglas que tenía esa versión (las de antes de la 0.78.0 no los guardaron).
        $save->draftSettings($model, (array) ($source->settings ?? []));

        return response()->json(FlowPresenter::detail($model->refresh(), $save->issues($model), true));
    }

    /** GET flows/{flow}/versions/{version} */
    public function version(string $flow, string $version): JsonResponse
    {
        Gate::authorize('ws.viewDashboards');
        $model = $this->find($flow);
        $v = FlowVersion::query()->where('flow_id', $model->id)->whereKey(PrefixedId::decode(FlowVersion::ID_PREFIX, $version) ?? '-')->firstOrFail();

        return response()->json(['id' => $v->publicId(), 'version' => $v->version, 'published_at' => $v->published_at?->toIso8601String(), 'graph' => $v->graph]);
    }

    /** GET flows/{flow}/analytics?days=30 */
    public function analytics(Request $request, string $flow, FlowAnalytics $analytics): JsonResponse
    {
        Gate::authorize('ws.viewDashboards');
        $model = $this->find($flow);
        $days = (int) $request->query('days', '0');
        $from = $days > 0 ? CarbonImmutable::now()->subDays(min($days, 730)) : null;

        return response()->json($analytics->handle($model, $from));
    }

    /** GET flows/{flow}/runs?status=&page= */
    public function runs(Request $request, string $flow): JsonResponse
    {
        // 0.67.0 (auditoría D5): como el detalle del flujo, y solo con el nombre de las personas que quien pide ya ve.
        Gate::authorize('ws.viewDashboards');
        Gate::authorize('ws.viewAssignedContacts');
        $model = $this->find($flow);
        $status = (string) $request->query('status', '');
        $page = FlowRun::query()->where('flow_id', $model->id)
            ->where(fn ($q) => $q->whereNull('trigger_key')->orWhere('trigger_key', 'not like', 'test:%'))
            ->when(in_array($status, ['active', 'waiting', 'completed', 'exited', 'failed'], true), fn ($q) => $q->where('status', $status))
            ->orderByDesc('started_at')->paginate(25);
        $visible = Contact::query()->whereKey(collect($page->items())->pluck('contact_id')->unique()->all());
        ContactAccess::scope($visible);
        $contacts = $visible->get()->keyBy('id');
        // «Si el cliente dice…» (0.93.0): con qué frase entró, solo de quien se puede ver.
        $said = SaidQuotes::of(collect($page->items())->filter(fn (FlowRun $run): bool => $contacts->has($run->contact_id))->mapWithKeys(fn (FlowRun $run): array => [$run->id => ($run->context ?? [])['said'] ?? null])->all());
        $undone = UndoneSteps::of(array_values(array_map(fn (FlowRun $run): string => $run->id, $page->items())));

        return response()->json([
            'data' => collect($page->items())->map(function (FlowRun $run) use ($contacts, $said, $undone) {
                $contact = $contacts->get($run->contact_id);

                return [
                    'id' => $run->publicId(),
                    'contact' => $contact === null ? null : ['id' => $contact->publicId(), 'name' => $contact->displayName()],
                    'status' => $run->status,
                    'current_node_id' => $run->current_node_id,
                    'is_holdout' => $run->is_holdout,
                    'exit_reason' => $run->exit_reason,
                    'said' => $said[$run->id] ?? null,
                    'next_run_at' => $run->next_run_at?->toIso8601String(),
                    'started_at' => $run->started_at->toIso8601String(),
                    'ended_at' => $run->ended_at?->toIso8601String(),
                    // «Cuando algo no pasa» (0.93.0): por qué entró y, si ya no hacía falta, qué había pasado.
                    'watch' => WatchWords::run($run),
                    // Lo que no hizo y por qué (0.93.0): alguien tomó el chat, ya no hay chat, el mensaje no salió.
                    'undone' => $undone[$run->id] ?? [],
                ];
            })->values(),
            'meta' => ['total' => $page->total(), 'page' => $page->currentPage(), 'last_page' => $page->lastPage()],
        ]);
    }

    /** POST flows/{flow}/test {contact_id?, phone?} */
    public function test(Request $request, string $flow, StartTestRun $start): JsonResponse
    {
        Gate::authorize('ws.manageMarketing');
        $model = $this->find($flow);
        $data = $request->validate(['contact_id' => ['nullable', 'string', 'max:40'], 'phone' => ['nullable', 'string', 'max:30']]);
        $contact = isset($data['contact_id']) ? (Contact::findByPublicId($data['contact_id']) ?? abort(404)) : null;
        $phone = isset($data['phone']) ? Phone::toE164($data['phone'], (string) ($this->current->get()->country ?: 'CO')) : null;
        if ($phone === null && trim((string) ($data['phone'] ?? '')) !== '') {
            throw ValidationException::withMessages(['phone' => __('Revisa el número: escríbelo como lo marcas o con el indicativo del país (+57…).')]);
        }
        /** @var User $user */
        $user = $request->user();
        $result = $this->run(fn () => $start->handle($model, $user, $contact, $phone));

        return response()->json(['run_id' => $result['run']->publicId(), 'status' => $result['run']->status, 'steps' => $result['steps']]);
    }

    /** POST flows/{flow}/enroll {contact_ids[]} (entrada manual) */
    public function enroll(Request $request, string $flow, EnrollContacts $enroll): JsonResponse
    {
        Gate::authorize('ws.manageMarketing');
        $model = $this->find($flow);
        $data = $request->validate(['contact_ids' => ['required', 'array', 'min:1', 'max:1000'], 'contact_ids.*' => ['string', 'max:40']]);
        if (! $model->isActive()) {
            throw (new InvalidFlow(['status' => __('Activa la automatización para inscribir personas.')]))->toValidationException();
        }
        $ids = array_values(array_filter(array_map(fn ($id) => PrefixedId::decode(Contact::ID_PREFIX, (string) $id), $data['contact_ids'])));

        return response()->json(['entered' => $enroll->handle($model, $ids)]);
    }

    /**
     * GET flows/library: los 35 flujos listos con lo que necesita la galería de «Nueva automatización»: objetivo,
     * tipo de negocio, verticales y lugar recomendado para la vertical del espacio de trabajo (LibraryCatalog), la
     * estrategia que lo usa, los canales, cuántos mensajes manda y la forma del recorrido para su miniatura.
     */
    public function library(): JsonResponse
    {
        Gate::authorize('ws.viewDashboards');
        $workspaceId = $this->current->id();
        // Las de WhatsApp cuentan cuando están listas o enlazadas con una aprobada (no las de la galería en borrador).
        $existing = collect(TemplateRef::usableKeys($workspaceId));
        $created = LibraryCopies::ids();
        $profile = VerticalCatalog::forWorkspace($this->current->get());
        $vertical = $profile['vertical'];
        $byChat = StrategyContext::for($this->current->get())->sellsByChat();

        $hasWhatsapp = LibraryAdapter::hasWhatsapp($workspaceId);
        $hasEmail = LibraryAdapter::hasEmail($workspaceId);
        $hasPush = LibraryAdapter::hasPush($workspaceId);
        $needs = app(LibraryNeeds::class);

        return response()->json(['data' => array_map(function (array $f) use ($existing, $created, $workspaceId, $hasWhatsapp, $hasEmail, $hasPush, $vertical, $byChat, $needs) {
            $f = LibraryAdapter::forWorkspace($f, $workspaceId, $hasWhatsapp, $hasEmail, null, $hasPush);
            $graph = is_array($f['graph']) ? $f['graph'] : null;
            $keys = $graph !== null ? LibraryAdapter::templateKeys($graph) : [];

            return [
                'key' => $f['key'], 'number' => $f['number'], 'name' => $f['name'], 'description' => $f['description'], 'phase' => $f['phase'],
                'available' => $f['graph'] !== null,
                'module' => $f['module'] ?? null,
                'trigger' => $f['trigger'],
                'goal_event' => $f['goal']['event'] ?? null,
                'templates' => $keys,
                // Las de la biblioteca de M08 se instalan al crear el flujo; faltan las demás (las aprobadas de WhatsApp).
                'missing_templates' => array_values(array_filter($keys, fn ($k) => ! $existing->has($k) && ! LibraryAdapter::installable($k))),
                'created_flow_id' => isset($created[$f['key']]) ? PrefixedId::encode(Flow::ID_PREFIX, $created[$f['key']]) : null,
                'steps' => count((array) ($f['graph']['nodes'] ?? [])),
                'goal' => LibraryCatalog::goal($f['key']),
                'audience' => LibraryCatalog::audience($f['key']),
                'needs_orders' => LibraryCatalog::needsOrders($f['key']),
                'verticals' => LibraryCatalog::verticals($f['key']),
                'rank' => LibraryCatalog::rank($f['key'], $vertical, $byChat),
                'strategy' => LibraryCatalog::strategy($f['key']),
                'channels' => LibraryCatalog::channels($graph),
                'messages' => LibraryCatalog::messages($graph),
                // El descuento que da a cada persona, en porcentaje (0.84.0): se dice antes de activarla.
                'discount' => $graph === null ? null : (LibraryDiscount::of($graph)['percent'] ?? null),
                // La forma del recorrido para la miniatura de la galería (0.61.0): los pasos sin su configuración.
                'shape' => LibraryCatalog::shape($graph),
                // Lo que hace falta para que sirva y si ya está (0.93.0): un medio de pago, la agenda, la tienda.
                'needs' => $needs->for($this->current->get(), $f),
            ];
        }, FlowLibrary::all()), 'meta' => ['whatsapp_connected' => $hasWhatsapp, 'goals' => LibraryCatalog::GOALS, 'vertical' => $vertical, 'business_type' => $profile['business_type']]]);
    }

    /**
     * GET flows/library/{key}: el recorrido de un flujo listo antes de crearlo (el grafo como quedaría en este espacio
     * de trabajo, el disparador, la meta y la reentrada) y sus mensajes con los datos de ejemplo (LibraryPreview). Con
     * `discount`, como queda con otro porcentaje o, con 0, sin el cupón ni los mensajes que lo anuncian (0.84.0).
     */
    public function libraryShow(Request $request, string $key, LibraryPreview $preview, LibraryNeeds $needs): JsonResponse
    {
        Gate::authorize('ws.viewDashboards');
        $percent = self::discount($request);
        $definition = FlowLibrary::find($key) ?? abort(404);
        $workspaceId = $this->current->id();
        $flow = LibraryAdapter::forWorkspace($definition, $workspaceId);
        $graph = is_array($flow['graph']) ? $flow['graph'] : null;
        $discount = $graph !== null ? LibraryDiscount::of($graph) : null;
        if ($graph !== null) {
            $flow['graph'] = $graph = $this->run(fn () => LibraryDiscount::apply($graph, $percent));
        }

        return response()->json([
            'key' => $flow['key'], 'number' => $flow['number'], 'name' => $flow['name'], 'description' => $flow['description'],
            'module' => $flow['module'] ?? null,
            'trigger' => $this->ownSegment($flow['trigger']), 'goal' => $flow['goal'], 'reentry_policy' => $flow['reentry_policy'],
            'graph' => $graph,
            'messages' => $graph !== null ? $preview->messages($this->current->get(), $flow) : [],
            // El de la biblioteca, aunque se esté viendo con otro: con ese se empieza.
            'discount' => $discount,
            // Cada cupón lo crea la tienda: sin ella, esos mensajes no saldrían.
            'coupons_available' => $discount === null || CampaignCoupon::siteAvailable($workspaceId),
            'whatsapp_connected' => LibraryAdapter::hasWhatsapp($workspaceId),
            'needs_approval' => $graph !== null && LibraryAdapter::needsApproval($graph, $workspaceId),
            'needs' => $needs->for($this->current->get(), $definition),
        ]);
    }

    /**
     * La biblioteca nombra el grupo por su clave («rfm_at_risk»): con el de este negocio se puede decir su nombre.
     *
     * @param  array<string, mixed>|null  $trigger
     * @return array<string, mixed>|null
     */
    private function ownSegment(?array $trigger): ?array
    {
        $key = $trigger['system_key'] ?? null;

        return is_string($key) ? ['segment_id' => Segment::query()->where('system_key', $key)->first()?->publicId()] + (array) $trigger : $trigger;
    }

    /** El porcentaje que pide quien la va a crear: 0 la quiere sin descuento; sin el dato, el de la biblioteca. */
    private static function discount(Request $request): ?int
    {
        $data = $request->validate(['discount' => ['nullable', 'integer', 'min:0', 'max:100']], attributes: ['discount' => __('descuento')]);

        return isset($data['discount']) ? (int) $data['discount'] : null;
    }

    /** POST flows/library/{key} {activate, discount}: 201 con la nueva; 200 y `existing` con la que ya tenía, tal como está (0.84.0). */
    public function fromLibrary(Request $request, string $key, CreateFlowFromLibrary $create): JsonResponse
    {
        Gate::authorize('ws.manageMarketing');
        /** @var User $user */
        $user = $request->user();
        $percent = self::discount($request);
        $result = $this->run(fn () => $create->handle($key, $request->boolean('activate'), $user->id, discount: $percent));

        return response()->json(FlowPresenter::detail($result['flow'], $result['issues'], true) + ['activated' => $result['activated'], 'existing' => $result['existing']], $result['existing'] ? 200 : 201);
    }

    /** GET flows/options: lo que el constructor necesita para elegir */
    public function options(SchemaRegistry $schemas): JsonResponse
    {
        Gate::authorize('ws.viewDashboards');
        $workspaceId = $this->current->id();
        $events = array_values(array_filter($schemas->knownEvents(), fn (string $e) => ! str_starts_with($e, 'flow.') && ! str_starts_with($e, 'catalog.') && ! str_starts_with($e, 'site.')));
        sort($events);
        $nodes = [];
        foreach (NodeTypes::TYPES as $type => $meta) {
            if ($type === NodeTypes::TRIGGER) {
                continue;
            }
            $node = ['type' => $type, 'category' => $meta['category'], 'phase' => null, 'branches' => $meta['branches'] === 'dynamic' ? 'dynamic' : $meta['branches']];
            if ($type === NodeTypes::SEND_PUSH) {
                // «Aviso del navegador» (0.57.0): los topes del título y el texto y a dónde puede llevar.
                $node += ['limits' => ['title' => PushPayload::TITLE_MAX, 'body' => PushPayload::BODY_MAX], 'links' => SendPushHandler::LINKS];
            }
            $nodes[] = $node;
        }

        return response()->json([
            'nodes' => $nodes,
            'events' => $events,
            // Con lo que el paso muestra del mensaje (M3): el texto, el asunto y el estado de Meta.
            'templates' => TemplatePreview::options($workspaceId),
            'segments' => Segment::query()->where('kind', Segment::KIND_DYNAMIC)->orderBy('is_system')->orderBy('name')->get(['id', 'name', 'is_system', 'system_key'])
                ->map(fn (Segment $s) => ['id' => $s->publicId(), 'name' => $s->name, 'is_system' => $s->is_system, 'audience' => SegmentLibrary::audienceOf($s->system_key)])->values(),
            'flows' => Flow::query()->where('status', '!=', Flow::ARCHIVED)->orderBy('name')->get(['id', 'name'])->map(fn (Flow $f) => ['id' => $f->publicId(), 'name' => $f->name])->values(),
            'date_attributes' => FlowRules::DATE_ATTRIBUTES,
            // Los datos que trae cada inicio (0.84.0): qué mensajes sirven para él.
            'event_data' => TriggerData::events(),
            'date_data' => TriggerData::dates(),
            // Lo normal en la tienda entre la primera y la segunda compra: el disparador `second_purchase_due` en palabras.
            'second_purchase' => SecondPurchaseDays::cached($workspaceId),
            'threshold_metrics' => DateTriggersCommand::METRICS,
            // «Cuando algo no pasa» (0.93.0): lo que se puede esperar, con sus tiempos y si este negocio lo puede usar.
            'watches' => $this->watches(),
            // «Dar un cupón» solo a quien lo necesita (0.94.0): la regla con la que empieza.
            'coupon_need' => NeedRule::forWorkspace($workspaceId)->toArray(),
            // Para «Asignar a una persona», «Crear tarea» y «Mover etapa del lead».
            'team' => $this->current->get()->users()->orderBy('name')->get(['users.id', 'users.name'])->map(fn (User $u) => ['id' => $u->publicId(), 'name' => $u->name])->values(),
            // Lo que se le puede hacer al chat (0.93.0): a qué equipo pasarlo, con qué resultado cerrarlo, si la IA atiende y si una promoción espera
            // a que termine de chatear (`ChatGuard`).
            'chat' => $this->chat(),
            'lead_stages' => self::leadStages(),
            // Para los filtros en palabras (0.81.0): los embudos, las formas de pago y los estados de pedido de sus tiendas.
            'lead_pipelines' => LeadPipeline::query()->orderByDesc('is_default')->orderBy('created_at')->get()->map(fn (LeadPipeline $p) => ['id' => $p->publicId(), 'name' => $p->name])->values(),
            // Por qué se pierde una venta (0.92.0): para «Mover etapa del lead» y para filtrar cuando se pierde.
            'lost_reasons' => array_map(fn (array $r) => ['id' => $r['key'], 'name' => $r['label'], 'off' => $r['off']], LostReasons::for($workspaceId)->all()),
            ...OrderFilterOptions::cached($workspaceId),
            // El WhatsApp por el que salen los pasos de WhatsApp y lo que puede (ChannelCapabilities): el constructor avisa
            // si un paso usa algo que ese número no manda (marketing, botones, plantillas, imagen del encabezado).
            'whatsapp' => self::whatsapp(),
            // Los números entre los que se puede elegir en el paso de WhatsApp (0.77.0); con uno, el paso no pregunta.
            'whatsapp_numbers' => (new WhatsAppSender($workspaceId))->choices(),
        ]);
    }

    /**
     * «Cuando algo no pasa» (0.93.0): lo que se puede esperar, con sus tiempos, lo que se puede elegir en cada uno, lo que la app ya hace sola por
     * lo mismo y las otras automatizaciones prendidas que también le hablan a esa persona por eso.
     *
     * @return list<array<string, mixed>>
     */
    private function watches(): array
    {
        $workspace = $this->current->get();
        $active = Flow::query()->where('status', Flow::ACTIVE)->orderBy('name')->get(['id', 'name', 'trigger', 'template_key']);
        $out = [];
        foreach (app(WatchedMoments::class)->all() as $moment) {
            $span = $moment->span();
            $available = $moment->available($workspace);
            $same = $active->filter(fn (Flow $f): bool => WatchRule::name($f->trigger) === 'watch.'.$moment->key() || in_array($f->template_key, FlowLibrary::SAME_AS[$moment->key()] ?? [], true));
            $out[] = ['key' => $moment->key(), 'subject' => $moment->subject(), 'direction' => $moment->direction(), 'units' => $span['units'], 'min' => $span['min'], 'max' => $span['max'],
                'default' => ['value' => $span['value'], 'unit' => $span['unit']], 'business_hours' => $moment->businessHours(), 'data' => $moment->data(), 'like' => $moment->like(),
                'available' => $available, 'choices' => $available ? $moment->choices($workspace) : [], 'alongside' => $available ? $moment->alongside($workspace) : [],
                'flows' => $same->map(fn (Flow $f): array => ['id' => $f->publicId(), 'name' => $f->name])->values()->all()];
        }

        return $out;
    }

    /** @return array{teams: list<array{id: string, name: string}>, outcomes: list<array{key: string, name: string, color: string}>, outcome_mode: string, ai: bool, promo_waits: int|null} */
    private function chat(): array
    {
        $workspace = $this->current->get();
        $outcomes = CloseOutcomes::options($workspace);

        return [
            'teams' => array_values(InboxTeam::query()->orderBy('name')->get(['id', 'name'])->map(fn (InboxTeam $t): array => ['id' => $t->publicId(), 'name' => $t->name])->all()),
            'outcomes' => $outcomes['outcomes'],
            'outcome_mode' => $outcomes['mode'],
            'ai' => (bool) AgentSettings::current($workspace->id)->enabled,
            'promo_waits' => ChatGuard::settings($workspace)['pause_active_chat'] ? ChatGuard::ACTIVE_HOURS : null,
        ];
    }

    /** @return array{name: string, provider: string, official: bool, marketing: bool, templates: bool, buttons: bool, media: bool}|null */
    private static function whatsapp(): ?array
    {
        $account = ChannelAccount::defaultFor(Channel::WhatsApp);
        if ($account === null) {
            return null;
        }
        $caps = app(DriverRegistry::class)->capabilitiesOf($account);

        return ['name' => (string) $account->display_name, 'provider' => (string) $account->provider, 'official' => $caps->official, 'marketing' => $caps->marketing,
            'templates' => $caps->templates, 'buttons' => $caps->buttons, 'media' => $caps->media !== []];
    }

    /**
     * Las etapas de los pipelines de leads (sin repetir la clave), con el pipeline de cada una.
     *
     * @return list<array{key: string, label: string, kind: string, pipeline: string}>
     */
    private static function leadStages(): array
    {
        $pipelines = LeadPipeline::query()->orderByDesc('is_default')->orderBy('created_at')->get();
        $out = [];
        foreach ($pipelines->isEmpty() ? [null] : $pipelines->all() as $p) {
            foreach ($p !== null ? $p->stages : LeadDefaults::STAGES as $stage) {
                $out[$stage['key']] ??= ['key' => $stage['key'], 'label' => $p !== null ? $stage['label'] : __($stage['label']), 'kind' => $stage['kind'], 'pipeline' => $p !== null ? $p->name : __('Ventas')];
            }
        }

        return array_values($out);
    }
}
