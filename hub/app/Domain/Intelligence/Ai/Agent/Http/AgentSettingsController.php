<?php

declare(strict_types=1);

namespace App\Domain\Intelligence\Ai\Agent\Http;

use App\Domain\Billing\Contracts\Entitlements;
use App\Domain\Bookings\Models\BookingService;
use App\Domain\Intelligence\Ai\Agent\Models\AgentSettings;
use App\Domain\Intelligence\Ai\Agent\SalesAgent;
use App\Domain\Intelligence\Ai\Contracts\AiGateway;
use App\Domain\Intelligence\Ai\Support\AiFailureMessage;
use App\Domain\Messaging\Enums\Channel;
use App\Domain\Messaging\Models\ChannelAccount;
use App\Domain\Services\Leads\Models\LeadQualificationSet;
use App\Domain\Sites\Models\Site;
use App\Domain\Workspaces\Actions\RecordAuditLog;
use App\Domain\Workspaces\Support\BusinessHours;
use App\Support\Tenancy\CurrentWorkspace;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;

/** Ajustes del agente de ventas y «Probar el agente» (M11). */
final class AgentSettingsController
{
    public function __construct(private readonly CurrentWorkspace $current) {}

    public function show(AiGateway $ai, Entitlements $entitlements): JsonResponse
    {
        Gate::authorize('ws.useInbox');
        $ws = $this->current->get();

        return response()->json([
            'settings' => self::present(AgentSettings::current($ws->id)),
            'ai_available' => $ai->available($ws->id),
            'store_connected' => Site::query()->whereIn('status', [Site::STATUS_CONNECTED, Site::STATUS_DEGRADED])->exists(),
            'can_manage' => Gate::allows('ws.manageInbox'),
            // Dónde responde (las cuentas activas que conversan) y con qué horario pasa a las personas.
            'channels' => array_values(array_map('strval', ChannelAccount::query()->where('status', 'active')
                ->whereIn('channel', [Channel::WhatsApp->value, Channel::Messenger->value, Channel::Instagram->value])
                ->distinct()->orderBy('channel')->pluck('channel')->map(fn ($c) => $c instanceof Channel ? $c->value : (string) $c)->all())),
            'business_hours' => BusinessHours::of($ws),
            // Servicios: el agente califica con las preguntas de Leads → Calificación y agenda con los servicios de la agenda.
            'services' => [
                'qualification' => [
                    'sets' => LeadQualificationSet::query()->count(),
                    'active' => LeadQualificationSet::query()->where('active', true)->count(),
                ],
                'booking' => [
                    'module' => $entitlements->allows($ws, 'bookings'),
                    'services' => BookingService::query()->where('active', true)->count(),
                ],
            ],
        ]);
    }

    public function update(Request $request, RecordAuditLog $audit): JsonResponse
    {
        Gate::authorize('ws.manageInbox');
        $ws = $this->current->get();
        $data = $request->validate([
            'enabled' => ['required', 'boolean'],
            'default_mode' => ['required', Rule::in(AgentSettings::MODES)],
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
            // Cuándo y a quién atiende (0.8.0). Las pantallas de antes mandaban el horario dentro de handoff_rules.hours.
            'attention' => ['sometimes', 'array'],
            'attention.when' => ['required_with:attention', Rule::in(AgentSettings::WHEN)],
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
            'max_steps' => ['required', 'integer', 'between:2,10'],
            // El estudio del agente (0.10.0): personalidad, avatar, instrucciones propias, habilidades y seguimiento.
            'personality' => ['sometimes', 'array'],
            'personality.style' => ['sometimes', Rule::in(AgentSettings::STYLES)],
            'personality.address' => ['sometimes', Rule::in(AgentSettings::ADDRESS)],
            'personality.emojis' => ['sometimes', Rule::in(AgentSettings::EMOJIS)],
            'personality.length' => ['sometimes', Rule::in(AgentSettings::LENGTHS)],
            'personality.greeting' => ['sometimes', 'nullable', 'string', 'max:200'],
            'avatar' => ['sometimes', 'nullable', 'string', 'max:16', 'regex:/^[^\pL\pN\s<>"\'\/]{1,16}$/u'],
            'instructions' => ['sometimes', 'nullable', 'string', 'max:'.AgentSettings::INSTRUCTIONS_MAX],
            'skills' => ['sometimes', 'array'],
            'skills.*' => ['boolean'],
            'follow_up' => ['sometimes', 'array'],
            'follow_up.enabled' => ['sometimes', 'boolean'],
            'follow_up.after_hours' => ['sometimes', 'integer', Rule::in(AgentSettings::FOLLOW_UP_HOURS)],
            'follow_up.max' => ['sometimes', 'integer', 'between:1,2'],
            // Cómo aprende (0.12.0): solo, pidiendo aprobación o nada; y si recuerda lo que dice cada persona.
            'learning' => ['sometimes', 'array'],
            'learning.mode' => ['sometimes', Rule::in(AgentSettings::LEARNING_MODES)],
            'learning.memory' => ['sometimes', 'boolean'],
            'learning.ask' => ['sometimes', 'boolean'],
            'learning.organize' => ['sometimes', 'boolean'],
        ], [
            'discount_rules.coupon_code.required_if' => __('Escribe el código del cupón que el agente puede aplicar.'),
            'discount_rules.description.required_if' => __('Describe el descuento como el agente lo va a ofrecer.'),
            'handoff_rules.hours.end.after' => __('La hora de cierre debe ser después de la de apertura.'),
            'persona_name.regex' => __('Usa solo letras y espacios para el nombre del asesor.'),
            'avatar.regex' => __('El avatar es un emoji.'),
            'instructions.max' => __('Las instrucciones pueden tener hasta :max caracteres: deja lo esencial y lo demás pásalo a «Lo que sabe».', ['max' => AgentSettings::INSTRUCTIONS_MAX]),
        ]);
        $settings = AgentSettings::current($ws->id);
        $before = $settings->exists ? self::present($settings) : null;
        // Las políticas viven ahora en la ficha del negocio (PUT agent/knowledge/profile); si una versión anterior
        // de la pantalla las manda, se guardan ahí sin borrar lo demás de la ficha.
        if (array_key_exists('policies', $data)) {
            $policies = array_map(fn ($v) => trim((string) $v), array_intersect_key((array) $data['policies'], array_flip(AgentSettings::POLICY_KEYS)));
            $settings->profile = array_replace(array_fill_keys(AgentSettings::PROFILE_KEYS, ''), (array) ($settings->profile ?? $settings->policies ?? []), $policies);
        }
        $settings->fill([
            'workspace_id' => $ws->id, 'enabled' => $data['enabled'], 'default_mode' => $data['default_mode'],
            'scope' => array_key_exists('scope', $data) ? $data['scope'] : $settings->scope, 'tone' => $data['tone'] ?? null,
            'persona_name' => array_key_exists('persona_name', $data) ? (trim((string) $data['persona_name']) ?: null) : $settings->persona_name,
            'handoff_rules' => self::handoffRules($settings, (array) ($data['handoff_rules'] ?? [])),
            'attention' => self::attentionRules($settings, $data),
            'discount_rules' => ['enabled' => (bool) ($data['discount_rules']['enabled'] ?? false), 'coupon_code' => $data['discount_rules']['coupon_code'] ?? null,
                'min_subtotal' => $data['discount_rules']['min_subtotal'] ?? null, 'description' => $data['discount_rules']['description'] ?? null],
            'max_steps' => $data['max_steps'], 'updated_by' => $request->user()?->getAuthIdentifier(),
        ]);
        // El estudio (0.10.0): lo que no se manda queda como estaba.
        if (array_key_exists('personality', $data)) {
            $settings->personality = array_replace($settings->personalityRules(), array_intersect_key((array) $data['personality'], array_flip(['style', 'address', 'emojis', 'length', 'greeting'])));
            $settings->personality = (new AgentSettings(['personality' => $settings->personality]))->personalityRules();
        }
        if (array_key_exists('avatar', $data)) {
            $settings->avatar = trim((string) $data['avatar']) ?: null;
        }
        if (array_key_exists('instructions', $data)) {
            $settings->instructions = trim((string) $data['instructions']) ?: null;
        }
        if (array_key_exists('skills', $data)) {
            $settings->skills = array_replace($settings->skillRules(), array_map('boolval', array_intersect_key((array) $data['skills'], AgentSettings::SKILLS)));
        }
        if (array_key_exists('follow_up', $data)) {
            $settings->follow_up = (new AgentSettings(['follow_up' => array_replace($settings->followUpRules(), (array) $data['follow_up'])]))->followUpRules();
        }
        if (array_key_exists('learning', $data)) {
            $settings->learning = (new AgentSettings(['learning' => array_replace($settings->learningRules(), array_intersect_key((array) $data['learning'], array_flip(['mode', 'memory', 'ask', 'organize'])))]))->learningRules();
        }
        $settings->save();
        $audit->handle('agent.settings_updated', null, ['before' => $before, 'after' => self::present($settings)], $ws->id, null, (string) $request->user()?->getAuthIdentifier());

        return response()->json(['settings' => self::present($settings)]);
    }

    public function sandbox(Request $request, SalesAgent $agent): JsonResponse
    {
        Gate::authorize('ws.manageInbox');
        $data = $request->validate([
            'messages' => ['required', 'array', 'min:1', 'max:20'],
            'messages.*.role' => ['required', Rule::in(['user', 'assistant'])],
            'messages.*.content' => ['required', 'string', 'max:1000'],
        ]);
        $turn = $agent->sandbox($this->current->get(), array_values($data['messages']));
        $validation = (array) ($turn->validation ?? []);
        $admin = (bool) ($request->user()?->getAttributes()['is_platform_admin'] ?? false);
        // Por qué no respondió, en palabras (lote 0.5.1): el administrador de la plataforma ve lo que contestó Anthropic.
        $error = $turn->status === 'failed' && is_string($validation['error'] ?? null)
            ? AiFailureMessage::for($validation['error'], self::stringOrNull($validation['error_code'] ?? null), self::stringOrNull($validation['error_detail'] ?? null), 'sales_agent', $admin)
            : null;
        if (! $admin) {
            unset($validation['error_detail']);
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
        ]);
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
            'skills' => $s->skillRules(), 'follow_up' => $s->followUpRules(), 'learning' => $s->learningRules(),
            'policies' => $policies, 'handoff_rules' => $handoff, 'attention' => $s->attentionRules(), 'discount_rules' => $discount, 'max_steps' => (int) ($s->max_steps ?: 6),
            'updated_at' => $s->updated_at?->toIso8601String(),
        ];
    }
}
