<?php

declare(strict_types=1);

namespace App\Domain\Intelligence\Ai\Agent\Http;

use App\Domain\Billing\Contracts\Entitlements;
use App\Domain\Bookings\Models\BookingPackage;
use App\Domain\Bookings\Models\BookingService;
use App\Domain\Bookings\Packages\PackageCatalog;
use App\Domain\Intelligence\Ai\Agent\Actions\SendTurnFiles;
use App\Domain\Intelligence\Ai\Agent\FollowUp\FollowUpRules;
use App\Domain\Intelligence\Ai\Agent\Models\AgentProcedure;
use App\Domain\Intelligence\Ai\Agent\Models\AgentProfile;
use App\Domain\Intelligence\Ai\Agent\Models\AgentSettings;
use App\Domain\Intelligence\Ai\Agent\SalesAgent;
use App\Domain\Intelligence\Ai\Agent\Support\AgentCharges;
use App\Domain\Intelligence\Ai\Agent\Support\AgentConditions;
use App\Domain\Intelligence\Ai\Agent\Support\AgentConfig;
use App\Domain\Intelligence\Ai\Agent\Support\AgentDraftPatch;
use App\Domain\Intelligence\Ai\Agent\Support\AgentMail;
use App\Domain\Intelligence\Ai\Agent\Support\ChatOrganizing;
use App\Domain\Intelligence\Ai\Agent\Support\DraftConflict;
use App\Domain\Intelligence\Ai\Agent\Support\ReviewTopics;
use App\Domain\Intelligence\Ai\Support\AiAvailability;
use App\Domain\Intelligence\Ai\Support\AiFailureMessage;
use App\Domain\Messaging\Email\Mailbox\Mailboxes;
use App\Domain\Messaging\Email\Mailbox\MailSignatures;
use App\Domain\Messaging\Enums\Channel;
use App\Domain\Messaging\Models\ChannelAccount;
use App\Domain\Messaging\Models\InboundMailbox;
use App\Domain\Payments\Actions\CreatePaymentLink;
use App\Domain\Payments\Models\PaymentAccount;
use App\Domain\Payments\Models\PaymentLink;
use App\Domain\Services\Leads\Models\LeadQualificationSet;
use App\Domain\Sites\Models\Site;
use App\Domain\Workspaces\Actions\RecordAuditLog;
use App\Domain\Workspaces\Models\Workspace;
use App\Domain\Workspaces\Support\BusinessHours;
use App\Support\Tenancy\CurrentWorkspace;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * Ajustes del agente de ventas y «Probar el agente» (M11). Desde la 0.17.0 el estudio edita un borrador
 * (`?view=draft` al leer y `draft: true` al guardar, `AgentConfig`); sin eso, se lee y se guarda lo publicado, como antes.
 * Desde la 0.77.0 el estudio guarda solo lo que cambió y con qué valor lo encontró (`AgentDraftPatch`).
 */
final class AgentSettingsController
{
    public function __construct(private readonly CurrentWorkspace $current) {}

    public function show(Request $request, AiAvailability $availability, Entitlements $entitlements): JsonResponse
    {
        Gate::authorize('ws.useInbox');
        $ws = $this->current->get();
        $published = AgentSettings::current($ws->id);
        // Por qué no hay IA (0.26.1): `disabled`, `plan` o `budget` (AiAvailability), para decirlo con su acción.
        $unavailable = $availability->reason($ws->id);

        return response()->json([
            'settings' => self::present($request->query('view') === 'draft' ? AgentConfig::overlay($published) : $published),
            // Lo que atiende hoy (0.77.0): el resumen dice cómo responde ahora, no cómo respondería al publicar.
            'live' => ['attention' => $published->attentionRules()],
            // Lo que falta publicar (0.17.0): cuántos cambios y desde cuándo.
            'draft' => AgentConfigController::summary($ws->id, $published),
            'ai_available' => $unavailable === null,
            'ai_unavailable' => $unavailable,
            'store_connected' => Site::query()->whereIn('status', [Site::STATUS_CONNECTED, Site::STATUS_DEGRADED])->exists(),
            'can_manage' => Gate::allows('ws.manageInbox'),
            // Dónde responde (las cuentas activas que conversan) y con qué horario pasa a las personas.
            'channels' => array_values(array_map('strval', ChannelAccount::query()->whereIn('status', ChannelAccount::CONNECTED)
                ->whereIn('channel', [Channel::WhatsApp->value, Channel::Messenger->value, Channel::Instagram->value, Channel::Web->value])
                ->distinct()->orderBy('channel')->pluck('channel')->map(fn ($c) => $c instanceof Channel ? $c->value : (string) $c)->all())),
            // Las direcciones que reciben correos (0.96.0): con más de una, cada una puede tener su modo.
            'mailboxes' => self::mailboxes(),
            'business_hours' => BusinessHours::of($ws),
            // Los topes de las instrucciones por secciones (0.17.0): el medidor de cada sección y el del total.
            'instruction_limits' => ['total' => AgentSettings::INSTRUCTIONS_MAX, 'section' => AgentSettings::SECTION_MAX,
                'sections' => AgentSettings::SECTIONS_MAX, 'title' => AgentSettings::SECTION_TITLE_MAX],
            // Servicios: el agente califica con las preguntas de Leads → Calificación y agenda con los servicios de la agenda.
            'services' => [
                'qualification' => [
                    'sets' => LeadQualificationSet::query()->count(),
                    'active' => LeadQualificationSet::query()->where('active', true)->count(),
                ],
                'booking' => [
                    'module' => $entitlements->allows($ws, 'bookings'),
                    'services' => BookingService::query()->where('active', true)->count(),
                    // Los paquetes que el agente puede vender si cobra (0.83.0); sin ninguno no se manda.
                ] + (($packages = self::packages($ws)) !== [] ? ['packages' => $packages] : []),
            ],
            // «Claude y ChatGPT» (0.90.0): la dirección del conector y si el plan lo incluye.
            'mcp' => ['url' => rtrim((string) config('app.url'), '/').'/api/mcp', 'in_plan' => $entitlements->allows($ws, 'mcp')],
        ]);
    }

    /** @return list<array{id: string, name: string, address: string}> */
    private static function mailboxes(): array
    {
        $out = [];
        foreach (InboundMailbox::query()->orderBy('created_at')->orderBy('id')->get() as $box) {
            if (($account = Mailboxes::account($box)) === null) {
                continue;
            }
            $out[] = ['id' => $account->publicId(), 'name' => (string) $account->display_name, 'address' => (string) ($box->public_address ?? Mailboxes::address($box))];
        }

        return $out;
    }

    /**
     * Cómo escribe los correos (0.96.0, `AgentMail::VOICE`): se guarda con los ajustes y también se prueba sin guardarlo.
     *
     * @return array<string, list<mixed>>
     */
    private static function mailVoice(string $prefix): array
    {
        return [
            $prefix.'tone' => ['sometimes', 'nullable', 'string', 'max:'.AgentMail::TONE_MAX],
            $prefix.'length' => ['sometimes', Rule::in(array_keys(AgentMail::LENGTHS))],
            $prefix.'emojis' => ['sometimes', Rule::in(AgentMail::EMOJIS)],
            $prefix.'greeting' => ['sometimes', 'nullable', 'string', 'max:'.AgentMail::LINE_MAX],
            $prefix.'closing' => ['sometimes', 'nullable', 'string', 'max:'.AgentMail::LINE_MAX],
            $prefix.'examples' => ['sometimes', 'array', 'max:'.AgentMail::EXAMPLES_MAX],
            $prefix.'examples.*.id' => ['sometimes', 'nullable', 'string', 'max:16'],
            $prefix.'examples.*.mail' => ['required', 'string', 'max:'.AgentMail::EXAMPLE_MAIL_MAX],
            $prefix.'examples.*.reply' => ['required', 'string', 'max:'.AgentMail::EXAMPLE_REPLY_MAX],
        ];
    }

    /** @return list<string> los paquetes de sesiones que se venden por el chat (0.83.0) */
    private static function packages(Workspace $ws): array
    {
        return array_map(fn (BookingPackage $p): string => $p->name, app(PackageCatalog::class)->offered($ws, 'chat'));
    }

    public function update(Request $request, RecordAuditLog $audit): JsonResponse
    {
        Gate::authorize('ws.manageInbox');
        $ws = $this->current->get();
        // En borrador llega solo lo que se cambió (0.77.0): nada es obligatorio y lo que falta queda como está.
        $draft = $request->boolean('draft');
        $required = $draft ? 'sometimes' : 'required';
        $data = $request->validate([
            // Borrador (0.17.0): lo de «Cómo atiende», las instrucciones y la ficha quedan sin publicar; encender, el modo y
            // cómo aprende se guardan al instante.
            'draft' => ['sometimes', 'boolean'],
            // Cómo estaba lo que se cambió cuando se abrió la pantalla (`AgentDraftPatch`) y, si alguien más lo cambió entre
            // tanto y la persona decidió dejar lo suyo, `overwrite`.
            'base' => ['sometimes', 'array'],
            'overwrite' => ['sometimes', 'boolean'],
            'enabled' => [$required, 'boolean'],
            'default_mode' => [$required, Rule::in(AgentSettings::MODES)],
            'scope' => ['nullable', 'string', 'max:500'],
            'tone' => ['nullable', 'string', 'max:255'],
            // El nombre con el que se presenta (0.6.0); sin él, «del equipo de …». Sin enlaces ni signos raros.
            'persona_name' => ['sometimes', 'nullable', 'string', 'max:40', 'regex:/^[\pL\pM .\'-]+$/u'],
            'policies' => ['array'],
            'policies.*' => ['nullable', 'string', 'max:1500'],
            'handoff_rules' => ['array'],
            'handoff_rules.keywords' => ['array', 'max:30'],
            'handoff_rules.keywords.*' => ['string', 'max:40'],
            'handoff_rules.intents' => ['array'],
            'handoff_rules.intents.*' => [Rule::in(['complaint', 'support', 'purchase'])],
            'handoff_rules.on_sale' => ['sometimes', 'boolean'],
            'handoff_rules.on_booking' => ['sometimes', 'boolean'],
            'handoff_rules.notify_sale' => ['sometimes', 'boolean'],
            'handoff_rules.unreadable_media' => ['sometimes', Rule::in(['ask', 'handoff'])],
            // Cuando no sabe algo (0.87.0): le pregunta al equipo o pasa el chat, y cuánto espera la respuesta.
            'handoff_rules.unknown_answer' => ['sometimes', Rule::in(AgentSettings::UNKNOWN_ANSWER)],
            'handoff_rules.team_wait_minutes' => ['sometimes', 'integer', Rule::in(AgentSettings::TEAM_WAIT_MINUTES)],
            // Cuándo y a quién atiende (0.8.0). Las pantallas de antes mandaban el horario dentro de handoff_rules.hours.
            'attention' => ['sometimes', 'array'],
            'attention.when' => [$draft ? 'sometimes' : 'required_with:attention', Rule::in(AgentSettings::WHEN)],
            'attention.wait_minutes' => ['sometimes', 'integer', 'between:1,120'],
            'attention.instant_out_of_hours' => ['sometimes', 'boolean'],
            'attention.who' => ['sometimes', Rule::in(AgentSettings::WHO)],
            'attention.resume_hours' => ['sometimes', 'nullable', 'integer', 'between:1,168'],
            'handoff_rules.hours' => ['array'],
            'handoff_rules.hours.mode' => [Rule::in(['always', 'out_of_hours'])],
            'handoff_rules.hours.days' => ['array'],
            'handoff_rules.hours.days.*' => ['integer', 'between:1,7'],
            'handoff_rules.hours.start' => ['nullable', 'date_format:H:i'],
            'handoff_rules.hours.end' => ['nullable', 'date_format:H:i', 'after:handoff_rules.hours.start'],
            'discount_rules' => ['array'],
            'discount_rules.enabled' => ['boolean'],
            'discount_rules.coupon_code' => ['nullable', 'string', 'max:40', 'required_if:discount_rules.enabled,true'],
            'discount_rules.min_subtotal' => ['nullable', 'numeric', 'min:0'],
            'discount_rules.description' => ['nullable', 'string', 'max:160', 'required_if:discount_rules.enabled,true'],
            'max_steps' => [$required, 'integer', 'between:2,10'],
            // El estudio del agente (0.10.0): personalidad, avatar, instrucciones propias, habilidades y seguimiento.
            'personality' => ['sometimes', 'array'],
            'personality.style' => ['sometimes', Rule::in(AgentSettings::STYLES)],
            'personality.address' => ['sometimes', Rule::in(AgentSettings::ADDRESS)],
            'personality.emojis' => ['sometimes', Rule::in(AgentSettings::EMOJIS)],
            'personality.length' => ['sometimes', Rule::in(AgentSettings::LENGTHS)],
            'personality.greeting' => ['sometimes', 'nullable', 'string', 'max:200'],
            'avatar' => ['sometimes', 'nullable', 'string', 'max:16', 'regex:/^[^\pL\pN\s<>"\'\/]{1,16}$/u'],
            'instructions' => ['sometimes', 'nullable', 'string', 'max:'.AgentSettings::INSTRUCTIONS_MAX],
            // Las instrucciones por secciones (0.17.0), cada una con su condición opcional.
            'instruction_sections' => ['sometimes', 'nullable', 'array', 'max:'.AgentSettings::SECTIONS_MAX],
            'instruction_sections.*.key' => ['required', 'string', 'regex:'.AgentSettings::SECTION_KEY, 'distinct'],
            'instruction_sections.*.title' => ['required', 'string', 'max:'.AgentSettings::SECTION_TITLE_MAX],
            'instruction_sections.*.body' => ['present', 'nullable', 'string', 'max:'.AgentSettings::SECTION_MAX],
            'instruction_sections.*.conditions' => ['sometimes', 'nullable', 'array'],
            'instruction_sections.*.conditions.hours' => ['sometimes', Rule::in(AgentConditions::HOURS)],
            'instruction_sections.*.conditions.channels' => ['sometimes', 'array'],
            'instruction_sections.*.conditions.channels.*' => [Rule::in(AgentConditions::CHANNELS)],
            'instruction_sections.*.conditions.customer' => ['sometimes', Rule::in(AgentConditions::CUSTOMER)],
            'instruction_sections.*.conditions.source' => ['sometimes', Rule::in(AgentConditions::SOURCE)],
            // «También para los demás agentes» (0.23.0).
            'instruction_sections.*.shared' => ['sometimes', 'boolean'],
            'skills' => ['sometimes', 'array'],
            'skills.*' => ['boolean'],
            'follow_up' => ['sometimes', 'array'],
            'follow_up.enabled' => ['sometimes', 'boolean'],
            // Seguimiento completo (0.73.0): de 1 a 5 mensajes, cada uno con su espera desde el anterior.
            'follow_up.steps' => ['sometimes', 'array', 'min:1', 'max:'.FollowUpRules::MAX_STEPS],
            'follow_up.steps.*' => ['integer', Rule::in(FollowUpRules::WAITS)],
            'follow_up.team' => ['sometimes', 'boolean'],
            'follow_up.best_hour' => ['sometimes', 'boolean'],
            'follow_up.ask_permission' => ['sometimes', 'boolean'],
            'follow_up.other_channels' => ['sometimes', 'boolean'],
            'follow_up.paid_templates' => ['sometimes', 'boolean'],
            // Como se mandaba antes de la 0.73.0.
            'follow_up.after_hours' => ['sometimes', 'integer', Rule::in(FollowUpRules::WAITS)],
            'follow_up.max' => ['sometimes', 'integer', 'between:1,2'],
            // Cómo aprende (0.12.0): solo, pidiendo aprobación o nada; y si recuerda lo que dice cada persona.
            'learning' => ['sometimes', 'array'],
            'learning.mode' => ['sometimes', Rule::in(AgentSettings::LEARNING_MODES)],
            'learning.memory' => ['sometimes', 'boolean'],
            'learning.ask' => ['sometimes', 'boolean'],
            'learning.organize' => ['sometimes', 'boolean'],
            // El revisor en temas delicados (0.22.0): entra en el borrador como «Cómo atiende».
            'review' => ['sometimes', 'array'],
            'review.enabled' => ['sometimes', 'boolean'],
            'review.topics' => ['sometimes', 'array'],
            'review.topics.*' => ['boolean'],
            'review.custom' => ['sometimes', 'array', 'max:'.ReviewTopics::CUSTOM_MAX],
            'review.custom.*.key' => ['required', 'string', 'regex:'.AgentSettings::SECTION_KEY, 'distinct', Rule::notIn(ReviewTopics::BUILT_IN)],
            'review.custom.*.title' => ['required', 'string', 'max:'.ReviewTopics::TITLE_MAX],
            'review.custom.*.description' => ['sometimes', 'nullable', 'string', 'max:'.ReviewTopics::DESCRIPTION_MAX],
            'review.timeout_minutes' => ['sometimes', 'integer', Rule::in(ReviewTopics::TIMEOUTS)],
            'review.on_timeout' => ['sometimes', Rule::in(ReviewTopics::ON_TIMEOUT)],
            'review.hold_message' => ['sometimes', 'boolean'],
            'review.hold_text' => ['sometimes', 'nullable', 'string', 'max:'.ReviewTopics::HOLD_TEXT_MAX],
            // Lo que ordena en el chat (0.24.0): etiquetas de una lista, campos del contacto, notas y cerrar.
            'organize' => ['sometimes', 'array'],
            'organize.labels' => ['sometimes', 'array'],
            'organize.labels.enabled' => ['sometimes', 'boolean'],
            'organize.labels.list' => ['sometimes', 'array', 'max:'.ChatOrganizing::LABELS_MAX],
            'organize.labels.list.*.name' => ['required', 'string', 'max:'.ChatOrganizing::LABEL_MAX],
            'organize.labels.list.*.when' => ['sometimes', 'nullable', 'string', 'max:'.ChatOrganizing::WHEN_MAX],
            'organize.fields' => ['sometimes', 'array'],
            'organize.fields.enabled' => ['sometimes', 'boolean'],
            'organize.notes' => ['sometimes', 'array'],
            'organize.notes.enabled' => ['sometimes', 'boolean'],
            'organize.notes.when' => ['sometimes', 'nullable', 'string', 'max:'.ChatOrganizing::WHEN_MAX],
            'organize.close' => ['sometimes', 'array'],
            'organize.close.enabled' => ['sometimes', 'boolean'],
            'organize.close.when' => ['sometimes', 'nullable', 'string', 'max:'.ChatOrganizing::WHEN_MAX],
            'organize.stage' => ['sometimes', 'array'],
            'organize.stage.enabled' => ['sometimes', 'boolean'],
            // Lo que puede cobrar (0.80.0): los valores los escribe el negocio, nunca la IA.
            'charges' => ['sometimes', 'array'],
            'charges.enabled' => ['sometimes', 'boolean'],
            'charges.currency' => ['sometimes', 'nullable', 'string', 'regex:/^[A-Z]{3}$/'],
            'charges.per_person' => ['sometimes', 'integer', 'min:1', 'max:'.AgentCharges::PER_PERSON_MAX],
            'charges.per_day' => ['sometimes', 'integer', 'min:1', 'max:'.AgentCharges::PER_DAY_MAX],
            'charges.items' => ['sometimes', 'array', 'max:'.AgentCharges::ITEMS_MAX],
            'charges.items.*.key' => ['sometimes', 'nullable', 'string', 'regex:'.AgentCharges::KEY],
            'charges.items.*.concept' => ['required', 'string', 'max:'.AgentCharges::CONCEPT_MAX],
            'charges.items.*.amount' => ['required', 'numeric', 'gt:0', 'max:'.CreatePaymentLink::MAX_AMOUNT],
            'charges.items.*.kind' => ['sometimes', Rule::in(PaymentLink::KINDS)],
            'charges.items.*.when' => ['sometimes', 'nullable', 'string', 'max:'.AgentCharges::WHEN_MAX],
            // Cómo atiende los correos (0.96.0): nace sin contestar.
            'mail' => ['sometimes', 'array'],
            'mail.mode' => ['sometimes', Rule::in(AgentMail::MODES)],
            'mail.addresses' => ['sometimes', 'array', 'max:50'],
            'mail.addresses.*' => [Rule::in(AgentMail::MODES)],
            ...self::mailVoice('mail.'),
        ], [
            'discount_rules.coupon_code.required_if' => __('Escribe el código del cupón que el agente puede aplicar.'),
            'discount_rules.description.required_if' => __('Describe el descuento como el agente lo va a ofrecer.'),
            'handoff_rules.hours.end.after' => __('La hora de cierre debe ser después de la de apertura.'),
            'persona_name.regex' => __('Usa solo letras y espacios para el nombre del asesor.'),
            'avatar.regex' => __('El avatar es un emoji.'),
            'instructions.max' => __('Las instrucciones pueden tener hasta :max caracteres: deja lo esencial y lo demás pásalo a «Lo que sabe».', ['max' => AgentSettings::INSTRUCTIONS_MAX]),
            'instruction_sections.max' => __('Las instrucciones pueden tener hasta :max secciones.', ['max' => AgentSettings::SECTIONS_MAX]),
            'instruction_sections.*.body.max' => __('Una sección puede tener hasta :max caracteres: pártela en dos o pasa lo largo a «Lo que sabe».', ['max' => AgentSettings::SECTION_MAX]),
            'instruction_sections.*.key.distinct' => __('Hay dos secciones con el mismo nombre corto.'),
            'review.custom.*.key.regex' => __('El nombre corto de un tema va en minúsculas, sin tildes ni espacios (letras, números y _).'),
            'review.custom.*.key.distinct' => __('Hay dos temas con el mismo nombre corto.'),
            'review.custom.*.key.not_in' => __('Ese nombre corto ya es de un tema de fábrica: usa otro.'),
        ], [
            'review.custom.*.title' => __('el nombre del tema'), 'review.custom.*.description' => __('la descripción del tema'),
            'review.timeout_minutes' => __('el tiempo de espera'), 'review.on_timeout' => __('qué hacer si nadie revisa'), 'review.hold_text' => __('el mensaje de espera'),
            'organize.labels.list.*.name' => __('el nombre de la etiqueta'), 'organize.labels.list.*.when' => __('cuándo ponerla'),
            'organize.notes.when' => __('cuándo dejar una nota'), 'organize.close.when' => __('cuándo cerrar el chat'),
            'charges.items.*.concept' => __('qué se cobra'), 'charges.items.*.amount' => __('el valor'), 'charges.items.*.when' => __('cuándo cobrarlo'),
            'charges.per_person' => __('los cobros por persona'), 'charges.per_day' => __('los cobros al día'),
            'mail.tone' => __('las notas de cómo escribe'), 'mail.greeting' => __('el saludo'), 'mail.closing' => __('la despedida'),
            'mail.examples.*.mail' => __('lo que escribió el cliente'), 'mail.examples.*.reply' => __('lo que respondes tú'),
        ]);
        $sections = null;
        if (is_array($data['instruction_sections'] ?? null)) {
            $total = array_sum(array_map(fn (array $s) => mb_strlen(trim((string) ($s['body'] ?? ''))), $data['instruction_sections']));
            if ($total > AgentSettings::INSTRUCTIONS_MAX) {
                throw ValidationException::withMessages(['instruction_sections' => __('Las instrucciones pueden tener hasta :max caracteres entre todas las secciones: deja lo esencial y lo demás pásalo a «Lo que sabe» o a un procedimiento.',
                    ['max' => number_format(AgentSettings::INSTRUCTIONS_MAX, 0, ',', '.')])]);
            }
            $sections = AgentSettings::normalizeSections($data['instruction_sections']);
        }
        $user = $request->user()?->getAuthIdentifier();
        $user = is_string($user) ? $user : null;

        // Con la fila tomada: dos guardados a la vez se suman en vez de que el último borre lo del otro.
        return DB::transaction(function () use ($ws, $data, $draft, $sections, $user, $audit): JsonResponse {
            $published = AgentSettings::query()->where('workspace_id', $ws->id)->lockForUpdate()->first() ?? AgentSettings::current($ws->id);

            return $this->save($ws->id, $published, $data, $draft, $sections, $user, $audit);
        });
    }

    /**
     * @param  array<string, mixed>  $data
     * @param  list<array{key: string, title: string, body: string, conditions: array{hours: string, channels: list<string>, customer: string, source: string}, shared?: true}>|null  $sections
     */
    private function save(string $workspaceId, AgentSettings $published, array $data, bool $draft, ?array $sections, ?string $user, RecordAuditLog $audit): JsonResponse
    {
        // En borrador se edita una copia (lo publicado con el borrador encima); lo demás, directo sobre lo publicado.
        $settings = $draft ? AgentConfig::overlay($published) : $published;
        $before = $settings->exists ? self::present($settings) : null;
        if ($draft) {
            $data = AgentDraftPatch::fromWholeForm($data, self::present($published));
            $sections = array_key_exists('instruction_sections', $data) ? $sections : null;
            $conflicts = ($data['overwrite'] ?? false) ? [] : AgentDraftPatch::conflicts($data, self::present($settings));
            if ($conflicts !== []) {
                return response()->json((new DraftConflict($conflicts))->body() + ['settings' => self::present($settings), 'draft' => AgentConfigController::summary($workspaceId, $published)], 409);
            }
        }
        // Las políticas viven ahora en la ficha del negocio (PUT agent/knowledge/profile); si una versión anterior
        // de la pantalla las manda, se guardan ahí sin borrar lo demás de la ficha.
        if (array_key_exists('policies', $data)) {
            $policies = array_map(fn ($v) => trim((string) $v), array_intersect_key((array) $data['policies'], array_flip(AgentSettings::POLICY_KEYS)));
            $settings->profile = array_replace(array_fill_keys(AgentSettings::PROFILE_KEYS, ''), (array) ($settings->profile ?? $settings->policies ?? []), $policies);
        }
        $settings->fill([
            'workspace_id' => $workspaceId, 'enabled' => $data['enabled'] ?? $settings->enabled, 'default_mode' => $data['default_mode'] ?? ($settings->default_mode ?: 'off'),
            'scope' => array_key_exists('scope', $data) ? $data['scope'] : $settings->scope, 'tone' => $draft && ! array_key_exists('tone', $data) ? $settings->tone : ($data['tone'] ?? null),
            'persona_name' => array_key_exists('persona_name', $data) ? (trim((string) $data['persona_name']) ?: null) : $settings->persona_name,
            'handoff_rules' => self::handoffRules($settings, (array) ($data['handoff_rules'] ?? [])),
            'attention' => self::attentionRules($settings, $data),
            'discount_rules' => $draft && ! array_key_exists('discount_rules', $data) ? $settings->discount_rules
                : ['enabled' => (bool) ($data['discount_rules']['enabled'] ?? false), 'coupon_code' => $data['discount_rules']['coupon_code'] ?? null,
                    'min_subtotal' => $data['discount_rules']['min_subtotal'] ?? null, 'description' => $data['discount_rules']['description'] ?? null],
            'max_steps' => $data['max_steps'] ?? ($settings->max_steps ?: 6), 'updated_by' => $user,
        ]);
        // El estudio (0.10.0): lo que no se manda queda como estaba.
        if (array_key_exists('personality', $data)) {
            $settings->personality = array_replace($settings->personalityRules(), array_intersect_key((array) $data['personality'], array_flip(['style', 'address', 'emojis', 'length', 'greeting'])));
            $settings->personality = (new AgentSettings(['personality' => $settings->personality]))->personalityRules();
        }
        if (array_key_exists('avatar', $data)) {
            $settings->avatar = trim((string) $data['avatar']) ?: null;
        }
        // Una pantalla que devuelve lo que leyó con las secciones sin tocar y un texto nuevo en `instructions` cambió el texto.
        $sectionsUntouched = $sections !== null && $sections === $settings->instructionSections() && array_key_exists('instructions', $data);
        if (($sections !== null || array_key_exists('instruction_sections', $data)) && ! $sectionsUntouched) {
            // Por secciones (0.17.0): `instructions` queda con el texto unido (para volver atrás).
            $sections ??= [];
            $settings->instruction_sections = $sections;
            $settings->instructions = $sections !== [] ? $settings->instructionsText($sections) : null;
        } elseif (array_key_exists('instructions', $data)) {
            // Una pantalla de antes manda el texto de siempre: si no lo cambió, las secciones quedan como estaban; si lo
            // cambió, ese texto pasa a ser la única sección.
            $text = trim((string) $data['instructions']);
            if ($text !== trim((string) ($settings->instructions ?? ''))) {
                $settings->instruction_sections = null;
                $settings->instructions = $text !== '' ? $text : null;
            }
        }
        if (array_key_exists('skills', $data)) {
            $settings->skills = array_replace($settings->skillRules(), array_map('boolval', array_intersect_key((array) $data['skills'], AgentSettings::SKILLS)));
        }
        if (array_key_exists('follow_up', $data)) {
            $settings->follow_up = FollowUpRules::merge((array) $data['follow_up'], $settings->followUpRules());
        }
        if (array_key_exists('learning', $data)) {
            $settings->learning = (new AgentSettings(['learning' => array_replace($settings->learningRules(), array_intersect_key((array) $data['learning'], array_flip(['mode', 'memory', 'ask', 'organize'])))]))->learningRules();
        }
        if (array_key_exists('review', $data)) {
            $current = $settings->reviewRules();
            $in = (array) $data['review'];
            $next = array_replace($current, array_intersect_key($in, array_flip(['enabled', 'custom', 'timeout_minutes', 'on_timeout', 'hold_message', 'hold_text'])));
            if (is_array($in['topics'] ?? null)) {
                $next['topics'] = array_replace($current['topics'], array_map('boolval', array_intersect_key($in['topics'], array_flip(ReviewTopics::BUILT_IN))));
            }
            $settings->review = (new AgentSettings(['review' => $next]))->reviewRules();
        }
        if (array_key_exists('organize', $data)) {
            $current = $settings->organizeRules();
            $in = (array) $data['organize'];
            foreach (['labels', 'fields', 'notes', 'close', 'stage'] as $part) {
                if (is_array($in[$part] ?? null)) {
                    $current[$part] = array_replace($current[$part], array_intersect_key($in[$part], $current[$part]));
                }
            }
            $organize = ChatOrganizing::normalize($current);
            if ($organize['labels']['enabled'] && $organize['labels']['list'] === []) {
                throw ValidationException::withMessages(['organize.labels.list' => __('Escribe al menos una etiqueta que pueda poner la IA.')]);
            }
            $settings->organize = $organize;
        }
        if (array_key_exists('charges', $data)) {
            $charges = array_replace($settings->chargeRules(), array_intersect_key((array) $data['charges'], array_flip(['enabled', 'currency', 'per_person', 'per_day', 'items'])));
            $charges['currency'] ??= PaymentAccount::preferred()?->currency;
            $charges = AgentCharges::normalize($charges);
            // Con paquetes en venta (0.83.0) tiene algo que cobrar aunque la lista esté vacía.
            if ($charges['enabled'] && $charges['items'] === [] && self::packages($this->current->get()) === []) {
                throw ValidationException::withMessages(['charges.items' => __('Escribe al menos un cobro con su valor.')]);
            }
            $settings->setAttribute('charges', $charges);
        }
        if (array_key_exists('mail', $data)) {
            $settings->setAttribute('mail', AgentMail::normalize(array_replace($settings->mailRules(), (array) $data['mail'])));
        }
        if ($draft) {
            $published->fill(['workspace_id' => $workspaceId, 'enabled' => $settings->enabled, 'default_mode' => $settings->default_mode,
                'learning' => $settings->learning, 'updated_by' => $user]);
            AgentConfig::storeDraft($published, $settings, $user);
            $published->save();
        } else {
            AgentConfig::prune($settings);
            $settings->save();
        }
        $audit->handle($draft ? 'agent.settings_drafted' : 'agent.settings_updated', null, ['before' => $before, 'after' => self::present($settings)], $workspaceId, null, (string) $user);

        return response()->json(['settings' => self::present($draft ? AgentConfig::overlay($published) : $settings), 'draft' => AgentConfigController::summary($workspaceId, $published)]);
    }

    public function sandbox(Request $request, SalesAgent $agent): JsonResponse
    {
        Gate::authorize('ws.manageInbox');
        $byMail = $request->input('situation.channel') === Channel::Email->value;
        $data = $request->validate([
            'messages' => ['required', 'array', 'min:1', 'max:20'],
            'messages.*.role' => ['required', Rule::in(['user', 'assistant'])],
            'messages.*.content' => ['required', 'string', 'max:'.($byMail ? AgentMail::EXAMPLE_REPLY_MAX * 4 : 1000)],
            // «Pruébalo» del correo (0.96.0): cómo escribe con lo que está en pantalla y todavía no se guardó.
            'mail' => ['sometimes', 'nullable', 'array'],
            ...self::mailVoice('mail.'),
            // «Probar este procedimiento» (0.17.0): uno guardado (aunque esté apagado) y la situación que se quiere probar.
            'procedure' => ['sometimes', 'nullable', 'string', 'max:40'],
            'situation' => ['sometimes', 'nullable', 'array'],
            'situation.hours' => ['sometimes', 'nullable', Rule::in(['open', 'closed'])],
            'situation.customer' => ['sometimes', 'nullable', Rule::in(['new', 'returning'])],
            'situation.channel' => ['sometimes', 'nullable', Rule::in(AgentConditions::CHANNELS)],
            'situation.source' => ['sometimes', 'nullable', Rule::in(['ad', 'other'])],
            // La etapa del embudo de la prueba (0.46.0): qué hace la IA ahí y a cuáles puede pasar (`LeadStagePlace`).
            'situation.stage' => ['sometimes', 'nullable', 'string', 'regex:/^[a-z][a-z0-9_]{0,31}$/'],
            // «Pruébalo» usa el borrador; con «Probar lo publicado», lo que usa el agente en los chats.
            'config' => ['sometimes', Rule::in(['draft', 'published'])],
            // Varios agentes (0.23.0): qué agente prueba (su clave o `main`) o `route`, que lo elijan las reglas.
            'agent' => ['sometimes', 'nullable', 'string', 'regex:'.AgentProfile::KEY],
        ]);
        $ws = $this->current->get();
        $procedure = null;
        if (is_string($data['procedure'] ?? null) && $data['procedure'] !== '') {
            $procedure = AgentProcedure::findByPublicId($data['procedure']);
            if ($procedure === null || $procedure->workspace_id !== $ws->id) {
                abort(404);
            }
            if (($data['config'] ?? 'draft') === 'published') {
                $procedure = $procedure->asPublished() ?? $procedure;
            }
        }
        $situation = is_array($data['situation'] ?? null) ? array_filter($data['situation'], fn ($v) => is_string($v) && $v !== '') : null;
        $turn = $agent->sandbox($ws, array_values($data['messages']), $procedure, $situation ?: null, (string) ($data['config'] ?? 'draft'),
            is_string($data['agent'] ?? null) ? $data['agent'] : null, mail: $byMail && is_array($data['mail'] ?? null) ? $data['mail'] : null);
        $validation = (array) ($turn->validation ?? []);
        $admin = (bool) ($request->user()?->getAttributes()['is_platform_admin'] ?? false);
        // Por qué no respondió, en palabras (lote 0.5.1): el administrador de la plataforma ve lo que contestó Anthropic.
        $error = $turn->status === 'failed' && is_string($validation['error'] ?? null)
            ? AiFailureMessage::for($validation['error'], self::stringOrNull($validation['error_code'] ?? null), self::stringOrNull($validation['error_detail'] ?? null), 'sales_agent', $admin, $ws->id)
            : null;
        if (! $admin) {
            unset($validation['error_detail']);
        }
        // El revisor (0.22.0): en un chat real esta respuesta esperaría la aprobación de una persona (`validation.review`
        // {topic, title?}: el título solo en los temas propios; la SPA lo dice debajo de la respuesta).
        if ($turn->approval_topic !== null) {
            $validation['review'] = ReviewTopics::describe(AgentConfig::for($ws->id, (string) ($data['config'] ?? 'draft'))->settings, $turn->approval_topic);
        }

        return response()->json([
            'id' => $turn->publicId(), 'status' => $turn->status, 'reply' => $turn->suggestion, 'handoff_reason' => $turn->handoff_reason,
            'handoff_summary' => is_string($validation['handoff_summary'] ?? null) ? $validation['handoff_summary'] : null,
            'team_notified' => is_string($validation['team_notified'] ?? null) ? $validation['team_notified'] : null,
            'flagged' => $turn->flagged, 'tool_calls' => $turn->tool_calls ?? [], 'validation' => $validation, 'error' => $error,
            // Cuánto tardó y, para el administrador de la plataforma, cuánto costó (0.6.0).
            'latency_ms' => $turn->latency_ms,
            'usage' => $admin ? ['tokens_in' => $turn->tokens_in, 'tokens_out' => $turn->tokens_out, 'tokens_cached' => $turn->tokens_cached,
                'cost_usd' => $turn->cost_usd !== null ? (float) $turn->cost_usd : null] : null,
            // Las fuentes de la biblioteca que leyó esta respuesta («Lo que sabe»).
            'sources' => array_values((array) ($validation['sources'] ?? [])),
            // Los archivos que le mandaría al cliente (0.87.0); en la prueba no sale nada.
            'files' => SendTurnFiles::shown($turn),
            // Los procedimientos que abrió (0.17.0).
            'procedures' => array_values((array) ($validation['procedures'] ?? [])),
            // Varios agentes (0.23.0): quién respondió, si lo eligieron las reglas y los traspasos de la prueba.
            'agent' => is_array($validation['agent'] ?? null) ? $validation['agent'] : AgentConfig::mainBrief(AgentConfig::for($ws->id, (string) ($data['config'] ?? 'draft'))->settings),
            'routed' => is_array($validation['routed'] ?? null) ? $validation['routed'] : null,
            'transfers' => array_values((array) ($validation['transfers'] ?? [])),
            // Lo que habría ordenado en el chat (0.24.0): etiquetas, campos, nota y cierre; en la prueba no se aplica.
            'organize' => array_values((array) ($validation['organize'] ?? [])),
        ] + ($byMail ? ['signature' => MailSignatures::business($ws)] : []));
    }

    /**
     * Las reglas de traspaso que se guardan: palabras e intenciones opcionales, y pasar al equipo al decidir comprar o al
     * agendar. Lo que no se manda queda como estaba.
     *
     * @param  array<string, mixed>  $input
     * @return array<string, mixed>
     */
    private static function handoffRules(AgentSettings $settings, array $input): array
    {
        $current = $settings->handoffRules();
        unset($current['hours'], $current['out_of_hours']);
        $keywords = array_key_exists('keywords', $input)
            ? array_values(array_unique(array_filter(array_map(fn ($k) => mb_substr(trim((string) $k), 0, 40), (array) $input['keywords']), fn ($k) => $k !== '')))
            : $current['keywords'];

        return [
            'keywords' => $keywords,
            'intents' => array_key_exists('intents', $input) ? array_values(array_unique(array_map('strval', (array) $input['intents']))) : $current['intents'],
            'on_sale' => array_key_exists('on_sale', $input) ? (bool) $input['on_sale'] : (bool) $current['on_sale'],
            'on_booking' => array_key_exists('on_booking', $input) ? (bool) $input['on_booking'] : (bool) $current['on_booking'],
            'notify_sale' => array_key_exists('notify_sale', $input) ? (bool) $input['notify_sale'] : (bool) $current['notify_sale'],
            'unreadable_media' => in_array($input['unreadable_media'] ?? null, ['ask', 'handoff'], true) ? (string) $input['unreadable_media'] : (string) $current['unreadable_media'],
            'unknown_answer' => in_array($input['unknown_answer'] ?? null, AgentSettings::UNKNOWN_ANSWER, true) ? (string) $input['unknown_answer'] : (string) $current['unknown_answer'],
            'team_wait_minutes' => in_array((int) ($input['team_wait_minutes'] ?? 0), AgentSettings::TEAM_WAIT_MINUTES, true) ? (int) $input['team_wait_minutes'] : (int) $current['team_wait_minutes'],
        ];
    }

    /**
     * Cuándo y a quién atiende. Una pantalla de antes que solo manda el horario (`handoff_rules.hours.mode`) cambia
     * «siempre» o «solo fuera del horario».
     *
     * @param  array<string, mixed>  $data
     * @return array{when: string, wait_minutes: int, instant_out_of_hours: bool, who: string, resume_hours: int|null}
     */
    private static function attentionRules(AgentSettings $settings, array $data): array
    {
        $current = $settings->attentionRules();
        $input = (array) ($data['attention'] ?? []);
        if (! isset($data['attention']) && isset($data['handoff_rules']['hours']['mode'])) {
            $input = ['when' => $data['handoff_rules']['hours']['mode'] === 'out_of_hours' ? 'out_of_hours' : ($current['when'] === 'out_of_hours' ? 'always' : $current['when'])];
        }
        $merged = array_replace($current, array_intersect_key($input, $current));

        return (new AgentSettings(['attention' => $merged]))->attentionRules();
    }

    private static function stringOrNull(mixed $value): ?string
    {
        return is_string($value) && $value !== '' ? $value : null;
    }

    /** @return array<string, mixed> */
    public static function present(AgentSettings $s): array
    {
        $profile = (array) ($s->profile ?? $s->policies ?? []);
        $policies = [];
        foreach (AgentSettings::POLICY_KEYS as $key) {
            $policies[$key] = (string) ($profile[$key] ?? '');
        }
        $handoff = $s->handoffRules();
        unset($handoff['hours'], $handoff['out_of_hours']);
        $discount = array_replace(['enabled' => false, 'coupon_code' => null, 'min_subtotal' => null, 'description' => null], (array) ($s->discount_rules ?? []));

        return [
            'enabled' => (bool) $s->enabled, 'default_mode' => $s->default_mode ?: 'off', 'scope' => $s->scope, 'tone' => $s->tone,
            'persona_name' => $s->persona_name,
            'personality' => $s->personalityRules(), 'avatar' => $s->avatar, 'instructions' => $s->instructions,
            // `shared` (0.23.0) siempre como booleano para la pantalla.
            'instruction_sections' => array_map(fn (array $section) => $section + ['shared' => false], $s->instructionSections()),
            'skills' => $s->skillRules(), 'follow_up' => $s->followUpRules(), 'learning' => $s->learningRules(),
            'review' => ['hold_text' => ReviewTopics::holdText($s)] + $s->reviewRules(),
            'organize' => $s->organizeRules(),
            'charges' => $s->chargeRules(),
            'mail' => $s->mailRules(),
            'policies' => $policies, 'handoff_rules' => $handoff, 'attention' => $s->attentionRules(), 'discount_rules' => $discount, 'max_steps' => (int) ($s->max_steps ?: 6),
            'updated_at' => $s->updated_at?->toIso8601String(),
        ];
    }
}
