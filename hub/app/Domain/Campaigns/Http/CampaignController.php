<?php

declare(strict_types=1);

namespace App\Domain\Campaigns\Http;

use App\Domain\Approvals\Http\ApprovalPresenter;
use App\Domain\Campaigns\Actions\ApproveCampaign;
use App\Domain\Campaigns\Actions\CampaignSender;
use App\Domain\Campaigns\Actions\DeleteCampaign;
use App\Domain\Campaigns\Actions\HoldCampaign;
use App\Domain\Campaigns\Actions\ReviewCampaign;
use App\Domain\Campaigns\Actions\StartCampaignMessage;
use App\Domain\Campaigns\Actions\WaitForMetaApproval;
use App\Domain\Campaigns\Audience\AudienceQuery;
use App\Domain\Campaigns\Audience\AudienceReach;
use App\Domain\Campaigns\Models\Campaign;
use App\Domain\Campaigns\Pace\CampaignPace;
use App\Domain\Campaigns\Pace\FirstBatch;
use App\Domain\Campaigns\Pace\Pace;
use App\Domain\Campaigns\Queries\CampaignList;
use App\Domain\Campaigns\Queries\CampaignListDetails;
use App\Domain\Campaigns\Queries\CampaignListResults;
use App\Domain\Campaigns\Queries\CampaignProgress;
use App\Domain\Campaigns\Queries\CampaignReport;
use App\Domain\Campaigns\Support\CampaignCoupon;
use App\Domain\Campaigns\Support\CampaignMessages;
use App\Domain\Campaigns\Support\CommercialCalendar;
use App\Domain\Campaigns\Support\SendSchedule;
use App\Domain\Campaigns\Support\SendWindowExplainer;
use App\Domain\Campaigns\Support\WaRateCard;
use App\Domain\Campaigns\WithoutCoupon\CouponNeed;
use App\Domain\Messaging\Channels\DriverRegistry;
use App\Domain\Messaging\Models\ChannelAccount;
use App\Domain\Messaging\Support\ChannelHealth;
use App\Domain\Messaging\Support\WhatsAppSender;
use App\Domain\Segments\Library\SegmentLibrary;
use App\Domain\Segments\Models\Segment;
use App\Domain\Templates\Http\TemplatePresenter;
use App\Domain\Templates\Models\Template;
use App\Domain\Templates\Support\TemplateChecks;
use App\Domain\Workspaces\Actions\RecordAuditLog;
use App\Domain\Workspaces\Models\User;
use App\Support\Ids\PrefixedId;
use App\Support\Tenancy\CurrentWorkspace;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;

/**
 * API de campañas de la SPA (modulos.md M10). Ver: viewDashboards; crear,
 * editar, aprobar, pausar o cancelar: manageMarketing (queda en la auditoría).
 */
final class CampaignController
{
    public function __construct(private readonly CurrentWorkspace $current) {}

    /**
     * GET campaigns?group=&channel=&q=&page=: la página con sus cifras, el total del mes y cuántas hay en cada grupo.
     * `basic=1` las trae sin cifras (el calendario comercial, «Repetir una que ya salió»).
     */
    public function index(Request $request, CampaignList $list, CampaignListResults $results, CampaignListDetails $details): JsonResponse
    {
        Gate::authorize('ws.viewDashboards');
        $basic = $request->boolean('basic');
        $data = $request->validate([
            'status' => ['nullable', 'string', 'max:20'],
            'group' => ['nullable', Rule::in(['all', ...array_keys(CampaignList::GROUPS), CampaignList::ARCHIVED])],
            'channel' => ['nullable', Rule::in(['all', ...Campaign::CHANNELS])],
            'q' => ['nullable', 'string', 'max:80'],
            'page' => ['nullable', 'integer', 'min:1'],
            'per_page' => ['nullable', 'integer', 'min:1', 'max:'.($basic ? CampaignList::MAX_BASIC : CampaignList::MAX_PER_PAGE)],
            'basic' => ['nullable', 'boolean'],
        ]);
        $page = $list->page($data);
        $campaigns = collect($page->items());
        $meta = ['total' => $page->total(), 'page' => $page->currentPage(), 'per_page' => $page->perPage()];
        $ws = $this->current->get();
        $approvals = ApprovalPresenter::states($ws, array_values($campaigns->all())); // «Esperando que Laura la apruebe» (0.94.0)
        if ($basic) {
            return response()->json(['data' => $campaigns->map(fn (Campaign $c) => CampaignPresenter::make($c) + ['approval' => $approvals[(string) $c->id] ?? null])->values(), 'meta' => $meta]);
        }
        // Destinatarios, envío, dinero, respuestas y ventas en el chat de las que ya empezaron (M6), en lote.
        $figures = $results->figures($ws, $campaigns);
        // A quién va y el mensaje (0.61.0), para la miniatura.
        $described = $details->describe($ws, $campaigns);
        $progress = app(CampaignProgress::class)->handle($ws, $campaigns);

        return response()->json([
            'data' => $campaigns->map(fn (Campaign $c) => CampaignPresenter::make($c)
                + ['approval' => $approvals[(string) $c->id] ?? null]
                + ($figures[(string) $c->id] ?? ['recipients' => null, 'sent' => null, 'money' => null, 'delivery' => null])
                + ['progress' => $progress[(string) $c->id] ?? null]
                + ($described[(string) $c->id] ?? ['audience' => null, 'message' => null]))->values(),
            'meta' => $meta + $list->summary($data['channel'] ?? null) + ['currency' => (string) ($ws->currency ?: 'COP')] + $results->month($ws),
        ]);
    }

    /** POST campaigns {name, channel} */
    public function store(Request $request, RecordAuditLog $audit): JsonResponse
    {
        Gate::authorize('ws.manageMarketing');
        $data = $request->validate([
            'name' => ['required', 'string', 'max:160'],
            'channel' => ['required', Rule::in(Campaign::CHANNELS)],
            // Grupos que ya nacen por fuera: «Dejarlas por fuera de la próxima» en Consumo (0.94.0).
            'segments_exclude' => ['sometimes', 'array', 'max:20'],
            'segments_exclude.*' => ['string', 'max:40'],
        ]);
        $audience = AudienceQuery::normalize(['segments_exclude' => $data['segments_exclude'] ?? []]);
        $gone = AudienceQuery::missing($audience);
        if ($gone !== null) {
            throw ValidationException::withMessages(['segments_exclude' => $gone]);
        }
        /** @var User $user */
        $user = $request->user();
        $campaign = Campaign::query()->create([
            'workspace_id' => $this->current->id(),
            'name' => $data['name'],
            'channel' => $data['channel'],
            'audience' => $audience,
            'created_by' => $user->id,
        ]);
        $audit->handle('campaign.created', $campaign, ['name' => $campaign->name, 'channel' => $campaign->channel], $this->current->id());

        return response()->json(CampaignPresenter::make($campaign, true), 201);
    }

    /** GET campaigns/{campaign} */
    public function show(string $campaign): JsonResponse
    {
        Gate::authorize('ws.viewDashboards');

        return response()->json(CampaignPresenter::make($this->find($campaign), true));
    }

    /** PATCH campaigns/{campaign}: cualquier paso del asistente mientras sea editable. */
    public function update(Request $request, string $campaign): JsonResponse
    {
        Gate::authorize('ws.manageMarketing');
        $model = $this->find($campaign);
        self::assertEditable($model);
        $data = $request->validate([
            'name' => ['sometimes', 'string', 'max:160'],
            'channel' => ['sometimes', Rule::in(Campaign::CHANNELS)],
            'audience' => ['sometimes', 'array'],
            // El número de WhatsApp desde el que sale (0.77.0); null = automático.
            'channel_account_id' => ['sometimes', 'nullable', 'string', 'max:40'],
            'template_id' => ['sometimes', 'nullable', 'string', 'max:40'],
            'variants' => ['sometimes', 'nullable', 'array', 'max:4'],
            'variants.*.key' => ['required', Rule::in(['A', 'B', 'C', 'D'])],
            'variants.*.template_id' => ['required', 'string', 'max:40'],
            'variants.*.weight' => ['sometimes', 'integer', 'min:1', 'max:100'],
            'ab_config' => ['sometimes', 'nullable', 'array'],
            'ab_config.sample_pct' => ['sometimes', 'integer', 'min:5', 'max:50'],
            'ab_config.metric' => ['sometimes', Rule::in(['clicks', 'revenue'])],
            'ab_config.wait_hours' => ['sometimes', 'integer', 'min:1', 'max:72'],
            'holdout_pct' => ['sometimes', 'integer', 'min:0', 'max:50'],
            // Cupón único por persona (0.34.0, M13): null lo quita.
            'coupon' => ['sometimes', 'nullable', 'array'],
            'coupon.kind' => ['required_with:coupon', Rule::in(CampaignCoupon::KINDS)],
            'coupon.amount' => ['nullable', 'numeric', 'min:0', 'max:100000000'],
            'coupon.expires_in_days' => ['sometimes', 'integer', 'min:1', 'max:'.CampaignCoupon::MAX_DAYS],
            'coupon.minimum_amount' => ['sometimes', 'nullable', 'numeric', 'min:0', 'max:100000000'],
            'coupon.prefix' => ['sometimes', 'nullable', 'string', 'max:'.CampaignCoupon::PREFIX_MAX, 'regex:/^[A-Za-z0-9]*$/'],
            'send_mode' => ['sometimes', Rule::in(Campaign::SEND_MODES)],
            'send_at' => ['sometimes', 'nullable', 'date'],
            // «No enviar después de…» y repartirla en días (0.78.0); null los quita.
            'send_until' => ['sometimes', 'nullable', 'date'],
            'daily_cap' => ['sometimes', 'nullable', 'integer', 'min:1', 'max:1000000'],
            // Por tandas, al ritmo del equipo (0.93.0): null = sale de una vez.
            ...['pace' => ['sometimes', 'nullable', 'array']] + CampaignPaceController::rules(),
        ]);
        if (array_key_exists('audience', $data)) {
            try {
                $data['audience'] = AudienceQuery::normalize($data['audience']);
            } catch (InvalidArgumentException $e) {
                throw ValidationException::withMessages(['audience' => $e->getMessage()]);
            }
        }
        $channel = $data['channel'] ?? $model->channel;
        if ($channel !== 'whatsapp') {
            $data['channel_account_id'] = null;
            $data['daily_cap'] = null; // el límite diario es de Meta
        } elseif (isset($data['channel_account_id'])) {
            $data['channel_account_id'] = $this->number($data['channel_account_id']);
        }
        if (array_key_exists('pace', $data)) {
            $data['pace'] = Pace::from($data['pace'])?->toArray();
            if ($data['pace'] !== null) {
                $data['daily_cap'] = null; // el ritmo ya cuenta el tope del número: que decida una sola cosa
            }
        }
        $templateFields = array_intersect(['template_id', 'variants'], array_keys($data)) !== [];
        // Otro canal sin mensaje nuevo: los mensajes de antes ya no sirven (0.62.0) y se borran al guardar.
        if (isset($data['channel']) && $data['channel'] !== $model->channel && ! $templateFields) {
            $data['template_id'] = null;
            $data['variants'] = null;
        }
        if (array_key_exists('template_id', $data) && $data['template_id'] !== null) {
            $data['template_id'] = $this->templateKey($data['template_id'], $channel, 'template_id', $model);
        }
        if (array_key_exists('variants', $data) && $data['variants'] !== null) {
            $variants = [];
            foreach ((array) $data['variants'] as $i => $v) {
                $variants[] = ['key' => (string) $v['key'], 'template_id' => $this->templateKey((string) $v['template_id'], $channel, "variants.$i.template_id", $model), 'weight' => (int) ($v['weight'] ?? 1)];
            }
            if (count(array_unique(array_column($variants, 'key'))) !== count($variants)) {
                throw ValidationException::withMessages(['variants' => __('Cada variante necesita una letra distinta.')]);
            }
            usort($variants, fn (array $a, array $b) => strcmp($a['key'], $b['key']));
            $data['variants'] = count($variants) > 1 ? $variants : null;
            if (count($variants) === 1) {
                $data['template_id'] = $variants[0]['template_id'];
            }
        }
        foreach (['send_at', 'send_until'] as $field) {
            if (isset($data[$field])) {
                $data[$field] = CarbonImmutable::parse((string) $data[$field])->utc();
            }
        }
        if (array_key_exists('coupon', $data)) {
            $data['coupon'] = $this->coupon($data['coupon']);
        }
        if ((array_key_exists('coupon', $data) && $data['coupon'] === null) || (isset($data['channel']) && $data['channel'] !== $model->channel)) {
            $data['coupon_need'] = null; // sin cupón no hay a quién dejar de dárselo, y su mensaje era del otro canal (0.94.0)
        }
        if (array_key_exists('ab_config', $data) && is_array($data['ab_config'])) {
            $data['ab_config'] = ['sample_pct' => (int) ($data['ab_config']['sample_pct'] ?? 20), 'metric' => (string) ($data['ab_config']['metric'] ?? 'clicks'), 'wait_hours' => (int) ($data['ab_config']['wait_hours'] ?? 4)];
        }
        /** @var User $user */
        $user = $request->user();
        $model = DB::transaction(function () use ($model, $data, $user): Campaign {
            $locked = Campaign::query()->lockForUpdate()->findOrFail($model->id);
            self::assertEditable($locked); // pudo empezar a enviarse desde que se leyó (0.84.0)
            $renamed = isset($data['name']) && $data['name'] !== $locked->name;
            if ($renamed) {
                $locked->name = (string) $data['name']; // las copias de abajo ya nacen con el nombre nuevo
            }
            // Una plantilla de Plantillas se copia como mensaje propio de la campaña (0.62.0): editarla aquí no la cambia.
            if (array_key_exists('template_id', $data) && $data['template_id'] !== null && ! array_key_exists('variants', $data)) {
                $data['template_id'] = $this->own($locked, $data['template_id'], 'A', $user->id);
            }
            if (is_array($data['variants'] ?? null)) {
                foreach ($data['variants'] as $i => $v) {
                    $data['variants'][$i]['template_id'] = $this->own($locked, (string) $v['template_id'], $v['key'], $user->id);
                }
                $data['template_id'] = $data['variants'][0]['template_id'];
            } elseif (array_key_exists('variants', $data) && isset($data['template_id']) && is_string($data['template_id'])) {
                $data['template_id'] = $this->own($locked, $data['template_id'], 'A', $user->id);
            }
            // Cambiar algo invalida la revisión anterior.
            $locked->fill($data)->forceFill(['cost_estimate' => null, 'compliance_check' => null]);
            $locked->coupon_need = CouponNeed::fresh($locked->coupon_need);
            if ($locked->status === Campaign::AWAITING_META || array_intersect(['channel', 'channel_account_id', 'template_id', 'variants'], array_keys($data)) !== []) {
                $locked->meta_wait = null; // deja de esperar a Meta, o cambió el contenido que Meta rechazó
            }
            if (in_array($locked->status, [Campaign::SCHEDULED, Campaign::PREPARING, Campaign::AWAITING_META], true)) {
                $locked->status = Campaign::DRAFT; // otra aprobación con la revisión nueva
            }
            $locked->save();
            CampaignMessages::prune($locked);
            if ($renamed || array_key_exists('variants', $data)) {
                CampaignMessages::rename($locked); // también al quitar versiones: la que queda sola se llama como la campaña
            }

            return $locked;
        });

        return response()->json(CampaignPresenter::make($model, true));
    }

    /** DELETE campaigns/{campaign}: un borrador o una cancelada que no envió nada (0.84.0, revisión M29) */
    public function destroy(string $campaign, DeleteCampaign $delete): JsonResponse
    {
        Gate::authorize('ws.manageMarketing');
        $model = $this->find($campaign);
        if (! $model->isDeletable()) {
            throw ValidationException::withMessages(['status' => $model->isArchivable()
                ? __('Ya envió mensajes: archívala para quitarla de la lista. Sus resultados siguen contando.')
                : __('Cancélala primero: solo se borran los borradores y las canceladas que no enviaron nada.')]);
        }
        $delete->handle($model);

        return response()->json(['ok' => true]);
    }

    /** POST campaigns/{campaign}/archive | restore: la quita de la lista (o la vuelve a mostrar); sus resultados siguen contando (M29). */
    public function archive(string $campaign, RecordAuditLog $audit): JsonResponse
    {
        Gate::authorize('ws.manageMarketing');
        $model = $this->find($campaign);
        if (! $model->isArchivable()) {
            throw ValidationException::withMessages(['status' => __('Solo se archivan las que ya terminaron o se cancelaron.')]);
        }

        return $this->setArchived($model, true, $audit);
    }

    public function restore(string $campaign, RecordAuditLog $audit): JsonResponse
    {
        Gate::authorize('ws.manageMarketing');

        return $this->setArchived($this->find($campaign), false, $audit);
    }

    private function setArchived(Campaign $model, bool $archived, RecordAuditLog $audit): JsonResponse
    {
        if (($model->archived_at !== null) !== $archived) {
            // Sin tocar `updated_at`: al volver a mostrarla queda en su lugar de la lista.
            Campaign::query()->whereKey($model->id)->toBase()->update(['archived_at' => $archived ? now() : null]);
            $audit->handle($archived ? 'campaign.archived' : 'campaign.restored', $model, ['name' => $model->name], $this->current->id());
        }

        return response()->json(CampaignPresenter::make($model->refresh()));
    }

    /** POST campaigns/{campaign}/duplicate */
    public function duplicate(Request $request, string $campaign): JsonResponse
    {
        Gate::authorize('ws.manageMarketing');
        $model = $this->find($campaign);
        /** @var User $user */
        $user = $request->user();
        $copy = DB::transaction(function () use ($model, $user): Campaign {
            $copy = $model->replicate(['status', 'cost_estimate', 'compliance_check', 'stats', 'started_at', 'finished_at', 'winner_variant', 'meta_wait', 'send_until', 'pace_state']);
            $copy->forceFill(['name' => mb_substr(__('Copia de :name', ['name' => $model->name]), 0, 160), 'status' => Campaign::DRAFT, 'created_by' => $user->id,
                'coupon_need' => CouponNeed::fresh($model->coupon_need)])->save();
            // Sus mensajes propios pasan a la copia como mensajes nuevos de ella (0.62.0).
            CampaignMessages::duplicateInto($model, $copy, $user->id);

            return $copy;
        });

        return response()->json(CampaignPresenter::make($copy, true), 201);
    }

    /**
     * POST campaigns/{campaign}/message {variant, from: blank|template|design, template_id?, key?}: «¿Con qué empiezas?»
     * del asistente (0.62.0). Crea el mensaje propio de la variante y lo pone en la campaña.
     */
    public function startMessage(Request $request, string $campaign, StartCampaignMessage $start): JsonResponse
    {
        Gate::authorize('ws.manageMarketing');
        $model = $this->find($campaign);
        $data = $request->validate([
            // `plain`: el mensaje sin cupón (0.94.0).
            'variant' => ['required', Rule::in([...CampaignMessages::VARIANTS, CouponNeed::PLAIN])],
            'from' => ['required', Rule::in(StartCampaignMessage::FROM)],
            'template_id' => ['required_if:from,template', 'nullable', 'string', 'max:40'],
            'key' => ['required_if:from,design', 'nullable', 'string', 'max:60', 'regex:/^[a-z0-9_]+$/'],
        ]);
        /** @var User $user */
        $user = $request->user();
        $result = $start->handle($this->current->get(), $model, (string) $data['variant'], (string) $data['from'],
            isset($data['template_id']) ? (string) $data['template_id'] : null, isset($data['key']) ? (string) $data['key'] : null, $user->id);
        $message = $result['message']->refresh();

        return response()->json([
            'campaign' => CampaignPresenter::make($result['campaign']->refresh(), true),
            'message' => TemplatePresenter::full($message, TemplateChecks::run($message, $this->current->get())),
        ], 201);
    }

    /**
     * POST campaigns/{campaign}/audience-count {audience?}: cuántos contactos tiene la audiencia y, por canal, cuántos
     * aceptaron recibir marketing por él (`by_channel`) con el costo aproximado de WhatsApp (AudienceReach).
     */
    public function audienceCount(Request $request, string $campaign, AudienceReach $reach): JsonResponse
    {
        Gate::authorize('ws.viewDashboards');
        $model = $this->find($campaign);
        try {
            $definition = $request->has('audience') ? AudienceQuery::normalize((array) $request->input('audience')) : ($model->audience ?? []);
        } catch (InvalidArgumentException $e) {
            throw ValidationException::withMessages(['audience' => $e->getMessage()]);
        }
        $result = $reach->handle($this->current->get(), $definition);

        return response()->json(['count' => $result['total'], 'by_channel' => $result['channels'], 'whatsapp_cost' => $result['whatsapp_cost']]);
    }

    /**
     * GET campaigns/send-window?mode=&at=: a qué hora saldría la campaña según la ventana legal del país y, si se
     * mueve, por qué (SendWindowExplainer), para explicarlo en el paso «Cuándo» antes de guardar.
     */
    public function sendWindow(Request $request): JsonResponse
    {
        Gate::authorize('ws.viewDashboards');
        $data = $request->validate(['mode' => ['sometimes', Rule::in(Campaign::SEND_MODES)], 'at' => ['sometimes', 'nullable', 'date']]);
        $at = isset($data['at']) && is_string($data['at']) ? CarbonImmutable::parse($data['at']) : null;

        return response()->json(SendWindowExplainer::explain($this->current->get(), (string) ($data['mode'] ?? 'now'), $at));
    }

    /** POST campaigns/{campaign}/review: costo y revisión de cumplimiento. */
    public function review(string $campaign, ReviewCampaign $review): JsonResponse
    {
        Gate::authorize('ws.manageMarketing');
        $model = $this->find($campaign);
        ApproveCampaign::assertReady($model);
        $result = $review->handle($this->current->get(), $model);

        return response()->json(['cost' => $result['cost'], 'compliance' => CampaignPresenter::compliance($result['compliance']), 'campaign' => CampaignPresenter::make($model->refresh(), true)]);
    }

    /** POST campaigns/{campaign}/schedule {plain_later?}: aprueba y programa (o envía ya). Con `plain_later`, los del mensaje sin cupón esperan a Meta (0.94.0). */
    public function schedule(Request $request, string $campaign, ApproveCampaign $approve): JsonResponse
    {
        Gate::authorize('ws.manageMarketing');
        $model = $this->find($campaign);
        if ($model->status !== Campaign::DRAFT) {
            throw ValidationException::withMessages(['status' => __('Solo se aprueba una campaña en borrador.')]);
        }

        return response()->json(CampaignPresenter::make($approve->handle($this->current->get(), $model, auth()->id() !== null ? (string) auth()->id() : null, plainLater: $request->boolean('plain_later')), true));
    }

    /**
     * POST campaigns/{campaign}/wait-for-meta: «Programar cuando Meta la apruebe» (0.28.0, M5). La campaña de WhatsApp
     * queda esperando y se programa sola cuando Meta aprueba su plantilla; si la rechaza, vuelve a borrador con el motivo.
     */
    public function waitForMeta(string $campaign, WaitForMetaApproval $wait): JsonResponse
    {
        Gate::authorize('ws.manageMarketing');
        $model = $this->find($campaign);

        return response()->json(CampaignPresenter::make($wait->handle($this->current->get(), $model, auth()->id() !== null ? (string) auth()->id() : null), true));
    }

    /** POST campaigns/{campaign}/pause | resume | cancel */
    public function pause(string $campaign, RecordAuditLog $audit): JsonResponse
    {
        return $this->transition($campaign, 'pause', $audit);
    }

    public function resume(string $campaign, RecordAuditLog $audit): JsonResponse
    {
        return $this->transition($campaign, 'resume', $audit);
    }

    public function cancel(string $campaign, RecordAuditLog $audit): JsonResponse
    {
        return $this->transition($campaign, 'cancel', $audit);
    }

    /** GET campaigns/{campaign}/report */
    public function report(string $campaign, CampaignReport $report): JsonResponse
    {
        Gate::authorize('ws.viewDashboards');
        $model = $this->find($campaign);

        return response()->json(['campaign' => CampaignPresenter::make($model, true), 'report' => $report->handle($this->current->get(), $model)]);
    }

    /** GET campaigns/options: segmentos y plantillas para el asistente. */
    public function options(): JsonResponse
    {
        Gate::authorize('ws.viewDashboards');
        $ws = $this->current->get();
        // `audience` (0.84.0): para tiendas, para servicios o para los dos; el asistente muestra solo los del tipo de negocio.
        $segments = Segment::query()->orderBy('is_system')->orderBy('name')->get()
            ->map(fn (Segment $s) => ['id' => $s->publicId(), 'name' => $s->name, 'member_count' => $s->member_count, 'is_system' => $s->is_system, 'folder' => $s->folder, 'audience' => SegmentLibrary::audienceOf($s->system_key)])->values();
        // `wa_status`: el estado en Meta de una de WhatsApp (null sin enlazar), para elegir solo aprobadas o escribir una nueva (0.28.0).
        $templates = DB::table('templates')->leftJoin('wa_templates', function ($j) use ($ws) {
            $j->on('wa_templates.id', '=', 'templates.wa_template_id')->where('wa_templates.workspace_id', '=', $ws->id);
        })->where('templates.workspace_id', $ws->id)->where('templates.status', '!=', 'archived')->whereNull('templates.campaign_id')
            ->orderBy('templates.name')->select(['templates.id', 'templates.name', 'templates.channel', 'templates.category', 'templates.subject', 'templates.status', 'wa_templates.status as wa_status'])
            // `shows_coupon` (0.34.0, M13): si el mensaje ya muestra el código del cupón; una pista para el asistente, la revisión decide.
            ->selectRaw("(CONCAT_WS(' ', templates.subject, templates.body_mjml, templates.body_html, templates.body_text, templates.wa_compose) LIKE '%cupon.codigo%') AS shows_coupon")
            ->get()
            ->map(fn ($t) => ['id' => CampaignPresenter::template((string) $t->id), 'name' => (string) $t->name, 'channel' => (string) $t->channel, 'category' => (string) $t->category, 'subject' => $t->subject, 'status' => (string) $t->status,
                'wa_status' => $t->wa_status !== null ? strtoupper((string) $t->wa_status) : null, 'shows_coupon' => (bool) $t->shows_coupon])->values();
        // Un canal cuenta para campañas solo si alguna de sus cuentas activas manda marketing: un WhatsApp no oficial
        // (Imagina Whats, Zender) no sirve para campañas (cumplimiento.md §5.2, ChannelCapabilities).
        // Los avisos del navegador (0.57.0) no van en campañas: solo automatizaciones y «Avísame».
        $rows = DB::table('channel_accounts')->where('workspace_id', $ws->id)->where('provider', '!=', ChannelAccount::MAILBOX)->whereIn('status', ChannelAccount::CONNECTED)->where('channel', '!=', 'push')->get(['channel', 'provider']);
        $registry = app(DriverRegistry::class);
        $accounts = $rows->filter(fn ($r) => isset(DriverRegistry::PROVIDERS[(string) $r->provider]) && $registry->for((string) $r->provider)->capabilities()->marketing)
            ->pluck('channel')->unique()->values();

        return response()->json([
            'segments' => $segments,
            'templates' => $templates,
            'active_channels' => $accounts,
            // Los números de WhatsApp desde los que puede salir (0.77.0): el asistente pregunta cuál solo si hay varios.
            'whatsapp_numbers' => (new WhatsAppSender($ws->id))->choices(),
            // Canales conectados que no mandan marketing (hoy, solo un WhatsApp no oficial): la campaña dice por qué.
            'marketing_blocked' => $rows->pluck('channel')->unique()->diff($accounts)->values(),
            'rules' => AudienceQuery::RULES,
            'workspace' => ['timezone' => $ws->timezone, 'country' => $ws->country, 'currency' => $ws->currency],
            // ¿Se puede dar un cupón por persona? Con un sitio conectado que los cree (0.34.0, M13).
            'coupons' => ['available' => CampaignCoupon::siteAvailable($ws->id), 'max_days' => CampaignCoupon::MAX_DAYS, 'prefix_max' => CampaignCoupon::PREFIX_MAX],
            'wa_rates' => ['effective_from' => WaRateCard::latestEffectiveFrom()?->toDateString(), 'stale' => WaRateCard::isStale(), 'source_url' => WaRateCard::SOURCE_URL],
        ]);
    }

    /** GET campaigns/calendar?year=&country= */
    public function calendar(Request $request): JsonResponse
    {
        Gate::authorize('ws.viewDashboards');
        $data = $request->validate([
            'year' => ['sometimes', 'integer', 'min:2020', 'max:2100'],
            'country' => ['sometimes', Rule::in(['CO', 'MX', 'VE'])],
        ]);
        $ws = $this->current->get();
        $year = (int) ($data['year'] ?? now()->setTimezone($ws->timezone ?: 'America/Bogota')->year);
        $country = (string) ($data['country'] ?? (in_array($ws->country, ['CO', 'MX', 'VE'], true) ? $ws->country : 'CO'));
        $from = (new CarbonImmutable(sprintf('%04d-01-01 00:00:00', $year), $ws->timezone ?: 'America/Bogota'))->utc();
        $campaigns = Campaign::query()->where(function ($q) use ($from) {
            $q->whereBetween('send_at', [$from, $from->addYear()])->orWhereBetween('started_at', [$from, $from->addYear()]);
        })->whereNotIn('status', [Campaign::CANCELLED])->get();
        $approvals = ApprovalPresenter::states($ws, array_values($campaigns->all()));

        return response()->json([
            'year' => $year,
            'country' => $country,
            'events' => CommercialCalendar::forYear($year, $country),
            'campaigns' => $campaigns->map(fn (Campaign $c) => CampaignPresenter::make($c) + ['approval' => $approvals[(string) $c->id] ?? null])->values(),
        ]);
    }

    private function transition(string $campaign, string $action, RecordAuditLog $audit): JsonResponse
    {
        Gate::authorize('ws.manageMarketing');
        $model = $this->find($campaign);
        $sender = app(CampaignSender::class);
        $held = $action === 'resume' ? HoldCampaign::state($model) : null;
        $heldBy = is_string($held['account_id'] ?? null) ? ChannelAccount::query()->find($held['account_id']) : null;
        // Lo decide la base (0.84.0, `Campaign::moveTo`): la campaña pudo cambiar de estado mientras la persona tocaba el botón.
        $done = match ($action) {
            'pause' => $model->moveTo(Campaign::PAUSED, [Campaign::SCHEDULED, Campaign::PREPARING, Campaign::SENDING]),
            'resume' => $this->resumeFrom($model, $sender),
            default => $sender->cancel($model),
        };
        if (! $done) {
            throw ValidationException::withMessages(['status' => match ($action) {
                'pause' => __('Solo se pausa una campaña programada o en envío.'),
                'resume' => __('La campaña no está pausada.'),
                default => __('Esta campaña ya no se puede cancelar.'),
            }]);
        }
        if ($action === 'resume') {
            if (($held['reason'] ?? null) === FirstBatch::REASON) {
                CampaignPace::accept($model, auth()->id() !== null ? (string) auth()->id() : null); // vio cómo salió la prueba y dice que siga (0.93.0)
            }
            if ($heldBy !== null) {
                app(ChannelHealth::class)->retry($heldBy); // la detuvo un problema del canal (0.77.0): quien reanuda dice que ya lo arregló
            }
            $sender->resumeMessages($model); // los que ya estaban en la fila cuando se pausó
        }
        $audit->handle('campaign.'.($action === 'pause' ? 'paused' : ($action === 'resume' ? 'resumed' : 'cancelled')), $model, [], $this->current->id());

        return response()->json(CampaignPresenter::make($model->refresh(), true));
    }

    /**
     * Sigue donde iba: enviándose, o preparándose si todavía no había empezado y ya le toca. Olvida las fallas de la tienda con los
     * cupones (0.34.0): vuelve a intentar ya.
     */
    private function resumeFrom(Campaign $campaign, CampaignSender $sender): bool
    {
        $changes = ['stats' => HoldCampaign::clear(CampaignSender::withoutCouponPause($campaign))];
        if ($campaign->started_at !== null) {
            return $campaign->moveTo(Campaign::SENDING, [Campaign::PAUSED], $changes);
        }

        return SendSchedule::materializeAt($campaign)->isFuture()
            ? $campaign->moveTo(Campaign::SCHEDULED, [Campaign::PAUSED], $changes)
            : $sender->start($campaign, [Campaign::PAUSED], $changes);
    }

    private static function assertEditable(Campaign $campaign): void
    {
        if (! $campaign->isEditable()) {
            throw ValidationException::withMessages(['status' => __('La campaña ya empezó a enviarse: no se puede editar.')]);
        }
    }

    /**
     * Las reglas del cupón validadas: un porcentaje de 1 a 100 y un monto fijo mayor que 0.
     *
     * @param  array<string, mixed>|null  $raw
     * @return array<string, mixed>|null
     */
    private function coupon(?array $raw): ?array
    {
        if ($raw === null) {
            return null;
        }
        $kind = (string) ($raw['kind'] ?? '');
        $amount = is_numeric($raw['amount'] ?? null) ? (float) $raw['amount'] : 0.0;
        if ($kind === 'percent' && ($amount < 1 || $amount > 100)) {
            throw ValidationException::withMessages(['coupon.amount' => __('El porcentaje del cupón va de 1 a 100.')]);
        }
        if ($kind === 'fixed_cart' && $amount <= 0) {
            throw ValidationException::withMessages(['coupon.amount' => __('El cupón de monto fijo necesita un monto mayor que 0.')]);
        }

        return CampaignCoupon::normalize($raw);
    }

    /** Una plantilla de Plantillas o un mensaje de **esta** campaña, del mismo canal (nunca el mensaje de otra). */
    private function templateKey(?string $id, string $channel, string $field, Campaign $campaign): ?string
    {
        if ($id === null || $id === '') {
            return null;
        }
        $key = CampaignPresenter::templateKey($id);
        $ok = $key !== null && DB::table('templates')->where('workspace_id', $this->current->id())->where('id', $key)
            ->where('channel', $channel)->where('status', '!=', 'archived')
            ->where(fn ($q) => $q->whereNull('campaign_id')->orWhere('campaign_id', $campaign->id))->exists();
        if (! $ok) {
            throw ValidationException::withMessages([$field => __('La plantilla no existe o no es del canal de la campaña.')]);
        }

        return $key;
    }

    /** El ID interno del número elegido, si sigue conectado y manda plantillas de Meta (0.77.0). */
    private function number(string $publicId): string
    {
        if (! in_array($publicId, array_column((new WhatsAppSender($this->current->id()))->choices(), 'id'), true)) {
            throw ValidationException::withMessages(['channel_account_id' => __('Ese número de WhatsApp no está conectado: elige otro o déjalo en automático.')]);
        }

        return (string) PrefixedId::decode(ChannelAccount::ID_PREFIX, $publicId);
    }

    /** El mensaje propio de la variante: el mismo si ya es de la campaña; si es de Plantillas, una copia. */
    private function own(Campaign $campaign, string $templateId, string $variant, ?string $userId): string
    {
        $template = Template::query()->findOrFail($templateId);
        if ($template->campaign_id === $campaign->id) {
            return $template->id;
        }

        return CampaignMessages::copy($campaign, $template, $variant, $userId)->id;
    }

    private function find(string $publicId): Campaign
    {
        return Campaign::findByPublicId($publicId) ?? abort(404);
    }
}
