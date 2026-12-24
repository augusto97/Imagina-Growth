<?php

declare(strict_types=1);

namespace App\Domain\Templates\Http;

use App\Domain\Billing\Support\PlatformSending;
use App\Domain\Campaigns\Support\CampaignMessages;
use App\Domain\Campaigns\Support\CommercialCalendar;
use App\Domain\Consent\Policy\PolicyDecision;
use App\Domain\Contacts\Http\ContactAccess;
use App\Domain\Contacts\Models\Contact;
use App\Domain\Messaging\Calls\Support\CallingAccount;
use App\Domain\Messaging\Contracts\MessageDispatcher;
use App\Domain\Messaging\Data\DispatchResult;
use App\Domain\Messaging\Data\OutboundMessage;
use App\Domain\Messaging\Enums\Channel;
use App\Domain\Messaging\Enums\MessageKind;
use App\Domain\Messaging\Models\ChannelAccount;
use App\Domain\Messaging\Support\WaTemplateBuilder;
use App\Domain\Services\Verticals\VerticalCatalog;
use App\Domain\Templates\Actions\SaveMessageAsTemplate;
use App\Domain\Templates\Actions\SubmitWhatsAppTemplate;
use App\Domain\Templates\Data\RenderContext;
use App\Domain\Templates\Exceptions\TemplateRenderException;
use App\Domain\Templates\Library\InstallLibraryTemplate;
use App\Domain\Templates\Library\TemplateLibrary;
use App\Domain\Templates\Library\WhatsAppLibrary;
use App\Domain\Templates\Liquid\LiquidSandbox;
use App\Domain\Templates\Models\Template;
use App\Domain\Templates\Queries\TemplateUsage;
use App\Domain\Templates\Rendering\LiquidTemplateRenderer;
use App\Domain\Templates\Rendering\SampleData;
use App\Domain\Templates\Rendering\TemplateVariables;
use App\Domain\Templates\Rendering\WhatsAppComponents;
use App\Domain\Templates\Support\BusinessProfile;
use App\Domain\Templates\Support\SmsEstimate;
use App\Domain\Templates\Support\TemplateChecks;
use App\Domain\Templates\Support\TemplateNeeds;
use App\Domain\Templates\Support\VariableCatalog;
use App\Domain\Templates\Support\WhatsAppApproval;
use App\Domain\Workspaces\Actions\RecordAuditLog;
use App\Domain\Workspaces\Models\User;
use App\Domain\Workspaces\Support\BrandKit;
use App\Support\EditRevision;
use App\Support\Html\EmailHtmlSanitizer;
use App\Support\Tenancy\CurrentWorkspace;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/** API de plantillas de la SPA (modulos.md M08). Ver routes/api/templates.php. */
final class TemplateController
{
    private const MAX_HTML = 600_000;

    public function __construct(
        private readonly CurrentWorkspace $current,
        private readonly LiquidSandbox $sandbox,
        private readonly LiquidTemplateRenderer $renderer,
    ) {}

    /** GET templates?channel=&status=&q= */
    public function index(Request $request): JsonResponse
    {
        Gate::authorize('ws.viewDashboards');
        $data = $request->validate([
            'channel' => ['nullable', Rule::in(Template::CHANNELS)],
            'status' => ['nullable', Rule::in([...Template::STATUSES, 'all'])],
            'q' => ['nullable', 'string', 'max:100'],
        ]);
        $status = $data['status'] ?? null;
        // Solo las de Plantillas: el mensaje de cada campaña vive en su campaña (0.62.0).
        $templates = Template::query()->inLibrary()
            ->when($data['channel'] ?? null, fn ($q, $c) => $q->where('channel', $c))
            ->when($status === null, fn ($q) => $q->where('status', '!=', 'archived'))
            ->when($status !== null && $status !== 'all', fn ($q) => $q->where('status', $status))
            ->when($data['q'] ?? null, fn ($q, $term) => $q->where('name', 'like', '%'.addcslashes((string) $term, '%_').'%'))
            ->orderByDesc('updated_at')
            ->get(['id', 'workspace_id', 'campaign_id', 'channel', 'name', 'category', 'subject', 'preheader', 'body_text', 'status', 'library_key', 'wa_template_id', 'wa_next_template_id', 'created_at', 'updated_at']);
        $wa = DB::table('wa_templates')->where('workspace_id', $this->current->id())
            ->whereIn('id', $templates->pluck('wa_template_id')->merge($templates->pluck('wa_next_template_id'))->filter()->all())->get(['id', 'name', 'status', 'rejected_reason', 'components'])
            ->mapWithKeys(fn ($r) => [(string) $r->id => TemplatePresenter::waRow($r)]);
        // ¿Hay un número oficial de WhatsApp activo? Sin él, las de WhatsApp en borrador no se pueden enviar a Meta.
        $connected = DB::table('channel_accounts')->where('workspace_id', $this->current->id())->where('channel', 'whatsapp')
            ->where('provider', 'meta_cloud')->where('status', 'active')->exists();
        $usage = TemplateUsage::for($this->current->id(), $templates->map(fn (Template $t) => ['id' => (string) $t->id, 'library_key' => $t->library_key])->values()->all());

        // De qué habla cada una (0.84.0): una campaña no ofrece las que necesitan un carrito, un pedido o una cita.
        $needs = TemplateNeeds::forWorkspace($this->current->id(), array_values(array_map(strval(...), $templates->modelKeys())));

        return response()->json([
            'data' => $templates->map(fn (Template $t) => TemplatePresenter::summary($t, $wa->get((string) $t->wa_template_id), false, $usage[(string) $t->id] ?? null, $wa->get((string) $t->wa_next_template_id))
                + ($needs[(string) $t->id] ?? ['about' => [], 'needs' => [], 'automation_only' => false]))->values(),
            'meta' => ['whatsapp_connected' => $connected, 'whatsapp_text_only' => WhatsAppApproval::textOnly($this->current->id())],
        ]);
    }

    /**
     * GET templates/blank?channel=whatsapp|email|sms: lo que el editor necesita para empezar una en blanco (los números de
     * WhatsApp, los topes del SMS) sin crear nada (0.84.0): nace con el primer guardado.
     */
    public function blank(Request $request): JsonResponse
    {
        Gate::authorize('ws.manageMarketing');
        $data = $request->validate(['channel' => ['required', Rule::in(Template::CHANNELS)]]);
        $model = new Template(['workspace_id' => $this->current->id(), 'channel' => $data['channel'], 'name' => '']);
        $model->id = (string) Str::ulid(); // solo para armar la respuesta: no se guarda

        return response()->json(['id' => '', 'revision' => null] + TemplatePresenter::full($model, []));
    }

    /** GET templates/{template} */
    public function show(string $template): JsonResponse
    {
        Gate::authorize('ws.viewDashboards');
        $model = $this->find($template);

        return response()->json(TemplatePresenter::full($model, TemplateChecks::run($model, $this->current->get())));
    }

    /** POST templates */
    public function store(Request $request): JsonResponse
    {
        Gate::authorize('ws.manageMarketing');
        $data = $this->validated($request, null);
        /** @var User $user */
        $user = $request->user();
        $model = new Template($data + ['workspace_id' => $this->current->id(), 'created_by' => $user->id]);
        $this->guardSms($model, $data);
        $checks = TemplateChecks::run($model, $this->current->get());
        $this->guardReady($model, $checks);
        $model->save();

        return response()->json(TemplatePresenter::full($model, $checks), 201);
    }

    /** PATCH templates/{template} {…, base_revision?}: con la huella, avisa si alguien la cambió después de abrirla (0.78.0). */
    public function update(Request $request, string $template): JsonResponse
    {
        Gate::authorize('ws.manageMarketing');
        $model = $this->find($template);
        EditRevision::check($request->input('base_revision'), TemplatePresenter::revision($model));
        $data = $this->validated($request, $model);
        $model->fill($data);
        $this->guardSms($model, $data);
        $checks = TemplateChecks::run($model, $this->current->get());
        $this->guardReady($model, $checks);
        // El de una campaña, solo mientras no haya empezado a salir; aprobada, vuelve a borrador (0.84.0).
        $model->isCampaignMessage() ? CampaignMessages::save($model) : $model->save();

        return response()->json(TemplatePresenter::full($model, $checks));
    }

    /**
     * Con errores no queda «lista», ni al crearla ni después.
     *
     * @param  list<array{level: string, code: string, message: string}>  $checks
     */
    private function guardReady(Template $model, array $checks): void
    {
        if ($model->status === 'ready' && TemplateChecks::hasErrors($checks)) {
            throw ValidationException::withMessages(['status' => __('Corrige los errores antes de marcarla como lista: :list', [
                'list' => implode(' ', array_column(array_filter($checks, fn (array $c) => $c['level'] === 'error'), 'message')),
            ])]);
        }
    }

    /** POST templates/{template}/duplicate */
    public function duplicate(Request $request, string $template): JsonResponse
    {
        Gate::authorize('ws.manageMarketing');
        $model = $this->find($template);
        /** @var User $user */
        $user = $request->user();
        $copy = $model->replicate(['library_key', 'campaign_id', 'wa_next_template_id', 'wa_next_variables']);
        $copy->forceFill([
            'campaign_id' => null, // la copia de un mensaje de campaña va a Plantillas
            'name' => mb_substr(__(':name (copia)', ['name' => $model->name]), 0, 160),
            'status' => 'draft',
            'created_by' => $user->id,
        ])->save();

        return response()->json(TemplatePresenter::full($copy, TemplateChecks::run($copy, $this->current->get())), 201);
    }

    /** DELETE templates/{template}: se archiva (los flujos y campañas que la usan conservan la referencia). */
    public function destroy(string $template, RecordAuditLog $audit): JsonResponse
    {
        Gate::authorize('ws.manageMarketing');
        $model = $this->find($template);
        if ($model->isCampaignMessage()) {
            throw ValidationException::withMessages(['template' => __('Este es el mensaje de una campaña: se borra con la campaña.')]);
        }
        $model->forceFill(['status' => 'archived'])->save();
        $audit->handle('template.archived', $model, ['name' => $model->name], $this->current->id());

        return response()->json(['ok' => true]);
    }

    /**
     * POST templates/{template}/save-as-template {name}: «Guardar como plantilla» desde el asistente de campañas (0.62.0).
     * Copia el mensaje de la campaña a Plantillas (sin campaña ni clave de la biblioteca), lista si no tiene errores.
     */
    public function saveAsTemplate(Request $request, string $template, SaveMessageAsTemplate $save): JsonResponse
    {
        Gate::authorize('ws.manageMarketing');
        $data = $request->validate(['name' => ['required', 'string', 'max:160']]);
        /** @var User $user */
        $user = $request->user();
        $copy = $save->handle($this->current->get(), $this->find($template), (string) $data['name'], $user->id);

        return response()->json(TemplatePresenter::full($copy, TemplateChecks::run($copy, $this->current->get())), 201);
    }

    /** POST templates/{template}/preview {contact_id?} */
    public function preview(Request $request, string $template): JsonResponse
    {
        Gate::authorize('ws.viewDashboards');

        return $this->renderPreview($this->find($template), $request);
    }

    /**
     * POST templates/preview: borrador sin guardar (el editor). Con `inbox` y un correo sin cuerpo (0.59.0), solo la línea
     * de la bandeja: el asunto y el preencabezado con los datos de ejemplo, debajo de sus campos.
     */
    public function previewDraft(Request $request): JsonResponse
    {
        Gate::authorize('ws.viewDashboards');
        $data = $request->validate([
            'channel' => ['required', Rule::in(Template::CHANNELS)],
            'category' => ['nullable', Rule::in(Template::CATEGORIES)],
            'subject' => ['nullable', 'string', 'max:250'],
            'preheader' => ['nullable', 'string', 'max:250'],
            'body_html' => ['nullable', 'string', 'max:'.self::MAX_HTML],
            'body_text' => ['nullable', 'string', 'max:5000'],
            'wa_template_id' => ['nullable', 'string', 'max:40'],
            'variables' => ['nullable', 'array'],
            'wa_compose' => ['nullable', 'array'],
            'inbox' => ['sometimes', 'boolean'],
        ]);
        $draft = new Template(['workspace_id' => $this->current->id(), 'category' => $data['category'] ?? 'marketing'] + array_intersect_key($data, array_flip(['channel', 'subject', 'preheader', 'body_html', 'body_text', 'variables', 'wa_compose'])));
        $draft->wa_template_id = $this->waTemplateId($data['wa_template_id'] ?? null);
        if (($data['inbox'] ?? false) && $draft->channel === 'email' && trim((string) $draft->body_html) === '') {
            $draft->body_html = '<p></p>';
        }

        return $this->renderPreview($draft, $request);
    }

    /**
     * POST templates/test-send {subject, preheader, category, body_html, to}: el correo que hay en el editor (sin
     * guardar), con los datos de ejemplo de la vista previa, a una dirección por el canal de correo del espacio de
     * trabajo. Sale como prueba (`isTest`, transaccional: sin consentimiento ni ventana legal) y el asunto lleva
     * «[Prueba]». Responde en palabras si salió o qué falta.
     */
    public function testSend(Request $request, MessageDispatcher $dispatcher): JsonResponse
    {
        Gate::authorize('ws.manageMarketing');
        $data = $request->validate([
            'subject' => ['nullable', 'string', 'max:250'],
            'preheader' => ['nullable', 'string', 'max:250'],
            'category' => ['nullable', Rule::in(Template::CATEGORIES)],
            'body_html' => ['required', 'string', 'max:'.self::MAX_HTML],
            'to' => ['required', 'string', 'max:190', 'email:rfc'],
        ]);
        $workspace = $this->current->get();
        $to = (string) $data['to'];
        $draft = new Template([
            'workspace_id' => $workspace->id,
            'channel' => 'email',
            'category' => $data['category'] ?? 'marketing',
            'subject' => $data['subject'] ?? '',
            'preheader' => $data['preheader'] ?? '',
            'body_html' => $data['body_html'],
        ]);
        $sample = SampleData::forWorkspace($workspace, (string) (TemplateVariables::store($workspace)['url'] ?? ''));
        try {
            $rendered = $this->renderer->renderTemplate($draft, new RenderContext($workspace, null, $sample));
        } catch (TemplateRenderException $e) {
            return response()->json(['sent' => false, 'to' => $to, 'message' => __('La plantilla tiene un error y no se puede enviar: :error', ['error' => $e->getMessage()])]);
        }
        $subject = trim((string) $rendered->subject);
        $result = $dispatcher->dispatch(new OutboundMessage(
            $workspace->id, null, Channel::Email, MessageKind::Transactional, 'system',
            context: [
                'subject' => __('[Prueba]').' '.($subject !== '' ? $subject : __('Correo de prueba de :name', ['name' => $workspace->name])),
                'html' => $rendered->html,
                'text' => $rendered->text,
            ],
            to: $to, isTest: true,
        ));
        $sent = $result->status === DispatchResult::QUEUED;

        return response()->json(['sent' => $sent, 'to' => $to, 'message' => $sent
            ? __('Llega en uno o dos minutos: revisa también la carpeta de spam. Los datos y los enlaces de baja son de ejemplo.')
            : self::testSendProblem((string) $result->reason)]);
    }

    /** Por qué no salió la prueba, en palabras. */
    private static function testSendProblem(string $reason): string
    {
        return match ($reason) {
            PolicyDecision::CHANNEL_UNAVAILABLE => __('No hay un correo conectado para enviar. Conéctalo en Configuración → Conexiones → Correo.'),
            PlatformSending::DENIED => __('Tu plan no incluye el envío de correos por la plataforma: conecta el correo de tu negocio en Configuración → Conexiones → Correo.'),
            'billing_suspended' => __('La cuenta está suspendida por un pago pendiente: los envíos están en pausa.'),
            default => __('No se pudo enviar la prueba (:reason). Intenta de nuevo en unos minutos.', ['reason' => $reason !== '' ? $reason : '—']),
        };
    }

    /** GET templates/variables: catálogo para el selector de variables del editor. */
    public function variables(): JsonResponse
    {
        Gate::authorize('ws.viewDashboards');

        return response()->json(['groups' => VariableCatalog::groups($this->current->get())]);
    }

    /**
     * GET templates/library?industry=&channel= — sin `channel`, las de correo y SMS (como antes de que la biblioteca
     * tuviera WhatsApp); `channel=whatsapp|email|sms` solo ese canal y `channel=all` todas. La galería
     * (`templates/gallery`) es la que muestra las de WhatsApp con su vista previa.
     */
    public function library(Request $request): JsonResponse
    {
        Gate::authorize('ws.viewDashboards');
        $channel = $request->validate(['channel' => ['nullable', Rule::in(['email', 'sms', 'whatsapp', 'all'])]])['channel'] ?? null;
        $industry = $this->industry($request);
        // La más antigua de cada clave (la que usan los flujos): pluck se queda con la última fila.
        $installed = Template::query()->inLibrary()->whereNotNull('library_key')->where('status', '!=', 'archived')
            ->orderByDesc('created_at')->orderByDesc('id')->pluck('id', 'library_key');

        return response()->json([
            'industry' => $industry,
            'industries' => TemplateLibrary::industries(),
            'data' => array_values(array_map(
                fn (array $e) => $e + ['installed_id' => isset($installed[$e['key']]) ? 'tpl_'.$installed[$e['key']] : null],
                array_filter(TemplateLibrary::catalog($industry), fn (array $e) => $channel === 'all' || ($channel === null ? $e['channel'] !== 'whatsapp' : $e['channel'] === $channel)),
            )),
        ]);
    }

    /**
     * GET templates/gallery?goal=&vertical=&channel=&industry= — la galería por objetivo y vertical (rediseño v2
     * §11.5). Sin `vertical`, la del espacio de trabajo; `vertical=all` muestra todas. Las de una fecha comercial (0.85.0), solo las
     * de su país salvo con `all`, y con el texto que se le instala a este negocio (tienda o servicios).
     */
    public function gallery(Request $request): JsonResponse
    {
        Gate::authorize('ws.viewDashboards');
        $data = $request->validate([
            'goal' => ['nullable', Rule::in(TemplateLibrary::GOALS)],
            'vertical' => ['nullable', Rule::in([...VerticalCatalog::keys(), 'all'])],
            'channel' => ['nullable', Rule::in(['email', 'whatsapp'])],
        ]);
        $ws = $this->current->get();
        $own = VerticalCatalog::forWorkspace($ws);
        $vertical = ($data['vertical'] ?? null) === 'all' ? null : ($data['vertical'] ?? $own['vertical']);
        $industry = $this->industry($request) ?? VerticalCatalog::industry($vertical);
        $installed = Template::query()->inLibrary()->whereNotNull('library_key')->where('status', '!=', 'archived')
            ->orderByDesc('created_at')->orderByDesc('id')->get(['id', 'library_key', 'status', 'wa_template_id'])->keyBy('library_key');

        return response()->json([
            'goals' => TemplateLibrary::GOALS,
            'verticals' => VerticalCatalog::keys(),
            'vertical' => $vertical,
            'industry' => $industry,
            'whatsapp_connected' => DB::table('channel_accounts')->where('workspace_id', $this->current->id())->where('channel', 'whatsapp')->where('provider', 'meta_cloud')->whereIn('status', ChannelAccount::CONNECTED)->exists(),
            'data' => array_map(function (array $e) use ($installed) {
                $mine = $installed->get($e['key']);

                return $e + ['installed' => $mine === null ? null : ['id' => 'tpl_'.$mine->id, 'status' => $mine->status, 'linked' => $mine->wa_template_id !== null]];
            }, TemplateLibrary::gallery($data['goal'] ?? null, $vertical, $data['channel'] ?? null, $industry, $vertical === null ? null : CommercialCalendar::country($ws->country), $own)),
        ]);
    }

    /** GET templates/library/{key}/preview?industry= */
    public function libraryPreview(Request $request, string $key): JsonResponse
    {
        Gate::authorize('ws.viewDashboards');
        $entry = TemplateLibrary::entry($key) ?? abort(404);
        $workspace = $this->current->get();
        $draft = new Template(['workspace_id' => $workspace->id] + TemplateLibrary::attributes($key, $this->industry($request), [], BrandKit::color($workspace), TemplateLibrary::servicesFor($workspace, $key)));
        if ($entry['channel'] === 'whatsapp') {
            // Todavía no está aprobada en Meta: la vista previa es el texto propuesto con los datos de ejemplo.
            $sample = SampleData::forWorkspace($workspace, (string) (TemplateVariables::store($workspace)['url'] ?? ''));
            try {
                $text = trim($this->sandbox->render((string) $draft->body_text, $sample + ['tienda' => TemplateVariables::store($workspace)], app(TemplateVariables::class)->register($workspace), __('el texto')));
            } catch (TemplateRenderException $e) {
                return response()->json(['ok' => false, 'message' => $e->getMessage()], 422);
            }
            $compiled = WhatsAppLibrary::compile($entry, (string) $draft->body_text);

            return response()->json(['ok' => true, 'text' => $text, 'whatsapp' => ['name' => $compiled['name'], 'category' => strtolower($compiled['category']),
                'body' => $compiled['body'], 'footer' => $compiled['footer'], 'buttons' => $compiled['buttons']]]);
        }

        return $this->renderPreview($draft, $request);
    }

    /**
     * POST templates/library/{key} {industry?, copy?, submit?, account?} — instala con un clic (idempotente). Las de
     * WhatsApp se envían a revisión de Meta si hay un número oficial activo (`submit`, sí por defecto).
     */
    public function install(Request $request, string $key, InstallLibraryTemplate $install): JsonResponse
    {
        Gate::authorize('ws.manageMarketing');
        if (TemplateLibrary::entry($key) === null) {
            abort(404);
        }
        $data = $request->validate([
            'industry' => ['nullable', Rule::in(TemplateLibrary::industries())], 'copy' => ['nullable', 'boolean'],
            'submit' => ['nullable', 'boolean'], 'account' => ['nullable', 'string', 'max:40'],
        ]);
        /** @var User $user */
        $user = $request->user();
        $result = $install->handle($this->current->get(), $key, $data['industry'] ?? null, $user->id, (bool) ($data['copy'] ?? false),
            ! array_key_exists('submit', $data) || (bool) $data['submit'], $data['account'] ?? null);
        $model = $result['template'];

        return response()->json(TemplatePresenter::full($model, TemplateChecks::run($model, $this->current->get())) + ['whatsapp_submission' => $result['whatsapp']], $result['created'] ? 201 : 200);
    }

    /** GET templates/wa-sources: plantillas de WhatsApp sincronizadas (M07) con las ranuras de parámetros. */
    public function waSources(): JsonResponse
    {
        Gate::authorize('ws.viewDashboards');
        $rows = DB::table('wa_templates')->where('workspace_id', $this->current->id())->orderBy('name')
            ->get(['id', 'name', 'language', 'category', 'status', 'components']);

        return response()->json(['data' => $rows->map(function (object $row): array {
            $components = json_decode((string) $row->components, true);
            $components = is_array($components) ? array_values($components) : [];

            return [
                'id' => (string) $row->id,
                'name' => (string) $row->name,
                'language' => (string) $row->language,
                'category' => strtolower((string) $row->category),
                'status' => strtolower((string) $row->status),
                'slots' => WhatsAppComponents::slots($components),
                'components' => $components,
            ];
        })->values()]);
    }

    /** GET templates/business-profile */
    public function businessProfile(): JsonResponse
    {
        Gate::authorize('ws.viewDashboards');

        return response()->json(BusinessProfile::for($this->current->get()));
    }

    /** PUT templates/business-profile */
    public function updateBusinessProfile(Request $request, RecordAuditLog $audit): JsonResponse
    {
        Gate::authorize('ws.manageWorkspace');
        $data = $request->validate([
            'name' => ['nullable', 'string', 'max:160'],
            'address' => ['nullable', 'string', 'max:250'],
            'contact' => ['nullable', 'string', 'max:160'],
            'whatsapp' => ['nullable', 'string', 'max:20', 'regex:/^\+?[0-9 ]{7,20}$/'],
            'logo_url' => ['nullable', 'url:https', 'max:500'],
        ]);
        $workspace = $this->current->get();
        $settings = $workspace->settings ?? [];
        $settings['business_profile'] = array_map(fn ($v) => trim((string) $v), array_intersect_key($data, array_flip(BusinessProfile::FIELDS))) + BusinessProfile::for($workspace);
        $workspace->forceFill(['settings' => $settings])->save();
        $audit->handle('workspace.business_profile_updated', $workspace, [], $workspace->id);

        return response()->json(BusinessProfile::for($workspace));
    }

    private function renderPreview(Template $template, Request $request): JsonResponse
    {
        $data = $request->validate(['contact_id' => ['nullable', 'string', 'max:40'], 'real' => ['sometimes', 'boolean']]);
        $workspace = $this->current->get();
        $contact = null;
        if (! empty($data['contact_id'])) {
            Gate::authorize('ws.viewAllContacts');
            $contact = ContactAccess::find((string) $data['contact_id']);
        } elseif (($data['real'] ?? false) && Gate::allows('ws.viewAllContacts')) {
            // La burbuja del editor de WhatsApp (0.28.0, M9): con los datos de un cliente real si hay alguno con nombre.
            $query = Contact::query()->whereNotNull('first_name')->orderByDesc('updated_at');
            ContactAccess::scope($query);
            $contact = $query->first();
        }
        $sample = SampleData::forWorkspace($workspace, (string) (TemplateVariables::store($workspace)['url'] ?? ''));
        if ($contact instanceof Contact) {
            unset($sample['contacto']);
        }
        // Un WhatsApp escrito en el editor se ve con su texto, aunque Meta aún no lo apruebe (lo que saldrá tal cual).
        $written = $template->channel === 'whatsapp' && trim((string) $template->body_text) !== '';
        $source = $template;
        if ($written) {
            $source = $template->replicate();
            $source->channel = 'sms';
        }
        try {
            $rendered = $this->renderer->renderTemplate($source, new RenderContext($workspace, $contact, $sample));
        } catch (TemplateRenderException $e) {
            return response()->json(['ok' => false, 'message' => $e->getMessage(), 'checks' => TemplateChecks::run($template, $workspace)], 422);
        }

        return response()->json([
            'ok' => true,
            'subject' => $rendered->subject,
            'preheader' => $rendered->preheader,
            'html' => $rendered->html,
            'text' => $rendered->text,
            'whatsapp' => $rendered->waTemplateName === null ? null : [
                'name' => $rendered->waTemplateName,
                'language' => $rendered->waLanguage,
                'components' => $rendered->waComponents,
            ],
            'sms' => $template->channel === 'sms' ? TemplateChecks::smsSegments((string) $rendered->text) : null,
            'wa_compose' => $written ? SubmitWhatsAppTemplate::compose($template) : null,
            'checks' => TemplateChecks::run($template, $workspace),
            'contact' => $contact === null ? null : ['id' => $contact->publicId(), 'name' => $contact->displayName()],
        ]);
    }

    /**
     * Llamadas de WhatsApp en el editor de una sola pantalla (0.36.0): las reglas de Meta del botón «Llamar por WhatsApp» y
     * del permiso para llamar son las de `WaTemplateBuilder::checkCalling` (con los campos de `wa_compose`), y solo se
     * agregan con el interruptor encendido y un número oficial que recibe llamadas (`CallingAccount::offeredIn`). Lo que la
     * plantilla ya traía se puede dejar o quitar aunque las llamadas se hayan apagado (al enviarla a Meta se vuelve a revisar).
     *
     * @param  array{footer: string, buttons: list<array<string, mixed>>, call_permission?: bool}  $compose
     */
    private function guardCalling(array $compose, string $category, ?Template $model): void
    {
        $permission = $compose['call_permission'] ?? false;
        try {
            WaTemplateBuilder::checkCalling($compose['buttons'], $permission, in_array($category, ['utility', 'transactional'], true) ? 'UTILITY' : 'MARKETING');
        } catch (ValidationException $e) {
            throw ValidationException::withMessages(collect($e->errors())->mapWithKeys(fn (array $m, string $k) => ['wa_compose.'.$k => $m])->all());
        }
        $voice = fn (array $buttons) => array_values(array_filter($buttons, fn (array $b) => $b['type'] === 'VOICE_CALL'));
        if ((! $permission && $voice($compose['buttons']) === []) || CallingAccount::offeredIn($this->current->id())) {
            return;
        }
        $before = $model !== null && $model->channel === 'whatsapp' ? SubmitWhatsAppTemplate::compose($model) : null;
        $keeps = $before !== null && (! $permission || $before['call_permission'])
            && ($voice($compose['buttons']) === [] || $voice($compose['buttons']) == $voice($before['buttons']));
        if (! $keeps) {
            throw ValidationException::withMessages([$permission ? 'wa_compose.call_permission' : 'wa_compose.buttons' => __('Para el botón de llamar o pedir permiso para llamar, activa las llamadas de WhatsApp en tu número oficial (Conexiones → tu número → «Llamadas de WhatsApp»).')]);
        }
    }

    /**
     * @return array<string, mixed>
     */
    private function validated(Request $request, ?Template $model): array
    {
        $creating = $model === null;
        $data = $request->validate([
            'channel' => [$creating ? 'required' : 'prohibited', Rule::in(Template::CHANNELS)],
            'name' => [$creating ? 'required' : 'sometimes', 'string', 'max:160'],
            'category' => ['sometimes', Rule::in(Template::CATEGORIES)],
            'status' => ['sometimes', Rule::in(['draft', 'ready'])],
            'subject' => ['sometimes', 'nullable', 'string', 'max:250'],
            'preheader' => ['sometimes', 'nullable', 'string', 'max:250'],
            'body_mjml' => ['sometimes', 'nullable', 'string', 'max:'.self::MAX_HTML],
            'body_html' => ['sometimes', 'nullable', 'string', 'max:'.self::MAX_HTML],
            'body_text' => ['sometimes', 'nullable', 'string', 'max:5000'],
            'sms_allow_multipart' => ['sometimes', 'boolean'],
            'editor_state' => ['sometimes', 'nullable', 'string', 'max:2000000'],
            'wa_template_id' => ['sometimes', 'nullable', 'string', 'max:40'],
            'variables' => ['sometimes', 'nullable', 'array'],
            'variables.header' => ['sometimes', 'array'],
            'variables.header.*' => ['nullable', 'string', 'max:500'],
            'variables.body' => ['sometimes', 'array'],
            'variables.body.*' => ['nullable', 'string', 'max:500'],
            'variables.buttons' => ['sometimes', 'array'],
            'variables.buttons.*' => ['nullable', 'string', 'max:500'],
            'variables.header_media' => ['sometimes', 'nullable', 'string', 'max:500'],
            // Pie y botones de un WhatsApp escrito en el editor (0.28.0): viajan a Meta con el texto. Desde la 0.36.0 también
            // el botón «Llamar por WhatsApp» (`VOICE_CALL`, con los días que sirve) y «Pedir permiso para llamar».
            'wa_compose' => ['sometimes', 'nullable', 'array'],
            'wa_compose.footer' => ['nullable', 'string', 'max:60'],
            'wa_compose.buttons' => ['sometimes', 'array', 'max:3'],
            'wa_compose.buttons.*.type' => ['required', Rule::in(['URL', 'QUICK_REPLY', 'VOICE_CALL'])],
            'wa_compose.buttons.*.text' => ['required', 'string', 'max:25'],
            'wa_compose.buttons.*.url' => ['nullable', 'required_if:wa_compose.buttons.*.type,URL', 'string', 'max:500'],
            'wa_compose.buttons.*.payload' => ['nullable', 'string', 'max:64'],
            'wa_compose.buttons.*.ttl_days' => ['nullable', 'integer', 'min:'.WaTemplateBuilder::VOICE_CALL_DAYS[0], 'max:'.WaTemplateBuilder::VOICE_CALL_DAYS[1]],
            'wa_compose.call_permission' => ['sometimes', 'boolean'],
        ]);
        if (array_key_exists('wa_compose', $data) && is_array($data['wa_compose'])) {
            $data['wa_compose'] = array_filter([
                'footer' => trim((string) ($data['wa_compose']['footer'] ?? '')),
                'buttons' => array_values(array_map(fn (array $b) => array_filter([
                    'type' => (string) $b['type'],
                    'text' => trim((string) $b['text']),
                    'url' => $b['type'] === 'URL' ? trim((string) ($b['url'] ?? '')) : null,
                    'payload' => $b['type'] === 'QUICK_REPLY' && is_string($b['payload'] ?? null) && $b['payload'] !== '' ? $b['payload'] : null,
                    'ttl_days' => $b['type'] === 'VOICE_CALL' && isset($b['ttl_days']) ? (int) $b['ttl_days'] : null,
                ], fn ($v) => $v !== null), (array) ($data['wa_compose']['buttons'] ?? []))),
                'call_permission' => (bool) ($data['wa_compose']['call_permission'] ?? false) ?: null,
            ], fn ($v) => $v !== null);
            $this->guardCalling($data['wa_compose'], (string) ($data['category'] ?? $model->category ?? 'marketing'), $model);
            // Una de la biblioteca cuyo pie y botones no se tocaron sigue con los de su entrada (y su nombre en Meta).
            $given = ['footer' => $data['wa_compose']['footer'] !== '' ? $data['wa_compose']['footer'] : null, 'buttons' => $data['wa_compose']['buttons'], 'call_permission' => isset($data['wa_compose']['call_permission'])];
            if ($model !== null && $model->wa_compose === null && $given == SubmitWhatsAppTemplate::compose($model)) {
                unset($data['wa_compose']);
            }
        }
        if (array_key_exists('wa_template_id', $data)) {
            $data['wa_template_id'] = $this->waTemplateId($data['wa_template_id']);
        }
        // El correo se guarda limpio (0.67.0, seguridad E1): sin scripts, `on*`, `iframe` ni enlaces `javascript:`, y el
        // proyecto del editor solo si no trae nada que corra en el lienzo.
        foreach (['body_mjml', 'body_html'] as $field) {
            if (array_key_exists($field, $data)) {
                $data[$field] = EmailHtmlSanitizer::clean($data[$field]);
            }
        }
        if (array_key_exists('editor_state', $data)) {
            $data['editor_state'] = EmailHtmlSanitizer::editorState($data['editor_state']);
        }
        // Sintaxis de Liquid: se avisa al guardar, con el campo exacto.
        $errors = [];
        foreach (['subject', 'preheader', 'body_html', 'body_text'] as $field) {
            if (is_string($data[$field] ?? null) && ($error = $this->sandbox->syntaxError($data[$field])) !== null) {
                $errors[$field] = __('Error de Liquid: :msg', ['msg' => $error]);
            }
        }
        foreach ((array) ($data['variables'] ?? []) as $part => $values) {
            foreach (is_array($values) ? $values : [$values] as $key => $source) {
                if (is_string($source) && ($error = $this->sandbox->syntaxError($source)) !== null) {
                    $errors["variables.{$part}".(is_array($values) ? ".{$key}" : '')] = __('Error de Liquid: :msg', ['msg' => $error]);
                }
            }
        }
        if ($errors !== []) {
            throw ValidationException::withMessages($errors);
        }

        return $data;
    }

    /**
     * SMS en un solo mensaje (modulos.md M08): al cambiar el texto o el permiso, el peor caso (variables a su largo
     * máximo) no puede pasar de un mensaje, o de dos si el dueño lo permitió. Solo el dueño cambia ese permiso,
     * porque cada parte se cobra.
     *
     * @param  array<string, mixed>  $data
     */
    private function guardSms(Template $model, array $data): void
    {
        if ($model->channel !== 'sms') {
            return;
        }
        if (array_key_exists('sms_allow_multipart', $data) && (bool) $data['sms_allow_multipart'] !== (bool) $model->getOriginal('sms_allow_multipart', false)
            && ! Gate::allows('ws.manageBilling')) {
            throw ValidationException::withMessages(['sms_allow_multipart' => __('Solo el dueño puede permitir SMS de 2 partes: cada parte se cobra.')]);
        }
        if (! array_key_exists('body_text', $data) && ! array_key_exists('sms_allow_multipart', $data)) {
            return;
        }
        $text = (string) $model->body_text;
        if (trim($text) === '') {
            return;
        }
        $problem = TemplateChecks::smsTooLong(SmsEstimate::forWorkspace($text, $this->current->get()), $model->sms_allow_multipart);
        if ($problem !== null) {
            throw ValidationException::withMessages(['body_text' => $problem]);
        }
    }

    private function waTemplateId(?string $value): ?string
    {
        if ($value === null || $value === '') {
            return null;
        }
        $id = str_contains($value, '_') ? substr($value, (int) strpos($value, '_') + 1) : $value;
        $exists = DB::table('wa_templates')->where('workspace_id', $this->current->id())->where('id', $id)->exists();
        if (! $exists) {
            throw ValidationException::withMessages(['wa_template_id' => __('La plantilla de WhatsApp no existe en este espacio de trabajo.')]);
        }

        return $id;
    }

    private function industry(Request $request): ?string
    {
        $industry = $request->query('industry');
        if (is_string($industry) && in_array($industry, TemplateLibrary::industries(), true)) {
            return $industry;
        }
        $own = $this->current->get()->getAttribute('industry');

        return is_string($own) && in_array($own, TemplateLibrary::industries(), true) ? $own : null;
    }

    private function find(string $publicId): Template
    {
        return Template::findByPublicId($publicId) ?? abort(404);
    }
}
