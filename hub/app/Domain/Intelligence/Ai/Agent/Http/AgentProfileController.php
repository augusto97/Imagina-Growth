<?php

declare(strict_types=1);

namespace App\Domain\Intelligence\Ai\Agent\Http;

use App\Domain\Inbox\Premium\InboxAccess;
use App\Domain\Intelligence\Ai\Agent\Actions\ChangeConversationAgent;
use App\Domain\Intelligence\Ai\Agent\Actions\SaveAgentProfile;
use App\Domain\Intelligence\Ai\Agent\Actions\SaveAgentRouting;
use App\Domain\Intelligence\Ai\Agent\Models\AgentAction;
use App\Domain\Intelligence\Ai\Agent\Models\AgentProfile;
use App\Domain\Intelligence\Ai\Agent\Models\AgentSettings;
use App\Domain\Intelligence\Ai\Agent\Queries\AgentBreakdown;
use App\Domain\Intelligence\Ai\Agent\Support\AgentAttention;
use App\Domain\Intelligence\Ai\Agent\Support\AgentConditions;
use App\Domain\Intelligence\Ai\Agent\Support\AgentConfig;
use App\Domain\Intelligence\Ai\Agent\Support\AgentConfigView;
use App\Domain\Intelligence\Ai\Agent\Support\AgentDraftPatch;
use App\Domain\Intelligence\Ai\Agent\Support\AgentLimitReached;
use App\Domain\Intelligence\Ai\Agent\Support\AgentLimits;
use App\Domain\Intelligence\Ai\Agent\Support\AgentRoleTemplates;
use App\Domain\Intelligence\Ai\Agent\Support\AgentRouter;
use App\Domain\Intelligence\Ai\Agent\Support\AgentRouting;
use App\Domain\Intelligence\Ai\Agent\Support\DraftConflict;
use App\Domain\Intelligence\Ai\Support\PiiScrubber;
use App\Domain\Messaging\Enums\Channel;
use App\Domain\Messaging\Models\ChannelAccount;
use App\Domain\Strategies\Support\StrategyContext;
use App\Domain\Workspaces\Models\User;
use App\Domain\Workspaces\Models\Workspace;
use App\Support\Ids\PrefixedId;
use App\Support\Tenancy\CurrentWorkspace;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;

/**
 * Los agentes con una función y «A quién va cada chat» (0.23.0, docs/diseno/varios-agentes.md §3.7, inteligencia.md
 * §6.18): la lista con sus reglas, el tope del plan, las plantillas y lo de los 30 días; crear desde una plantilla,
 * cambiar, borrar y restaurar (en el borrador), pausar, reanudar y ordenar (al instante), las reglas (en el borrador) y
 * «Probar una situación». Ver: `ws.useInbox`; cambiar: `ws.manageInbox`. La clave del principal es `main`; el principal
 * no va en `agents` (se edita con `agent/settings`).
 */
final class AgentProfileController
{
    /** Días de lo que se muestra por agente en la lista. */
    public const STATS_DAYS = 30;

    public function __construct(private readonly CurrentWorkspace $current) {}

    public function index(Request $request, AgentBreakdown $breakdown): JsonResponse
    {
        Gate::authorize('ws.useInbox');
        $ws = $this->current->get();
        $published = self::published($request);
        $view = AgentConfig::for($ws->id, $published ? 'published' : 'draft');
        // En el borrador también los que se borran al publicar (la SPA los marca y deja restaurarlos).
        $agents = $published ? $view->agents : AgentProfile::query()->where('workspace_id', $ws->id)->orderBy('position')->orderBy('created_at')->get()->all();
        $stats = self::stats($ws, $breakdown);

        return response()->json([
            'agents' => array_map(fn (AgentProfile $a) => self::row($a, $stats), $agents),
            // Las cifras del principal, como las de cada agente (la tarjeta del principal también las muestra).
            'main_stats_30d' => $stats[AgentProfile::MAIN] ?? null,
            'routing' => AgentRouting::normalize($view->settings->getAttribute('routing')),
            'limits' => AgentLimits::summary($ws),
            'templates' => AgentRoleTemplates::all(($ctx = StrategyContext::for($ws))->businessType(), ! $ctx->sellsByChat()),
            'topics' => AgentRouting::topics(),
            'accounts' => self::accounts($ws->id),
        ]);
    }

    public function show(Request $request, string $agent, AgentBreakdown $breakdown): JsonResponse
    {
        Gate::authorize('ws.useInbox');
        $ws = $this->current->get();
        $view = AgentConfig::for($ws->id, self::published($request) ? 'published' : 'draft');
        $model = $view->find($agent) ?? (self::published($request) ? null : AgentProfile::query()->where('workspace_id', $ws->id)->where('key', $agent)->first());
        abort_if($model === null, 404);

        return response()->json([
            'agent' => self::row($model, self::stats($ws, $breakdown)),
            'effective' => self::effective($ws->id, AgentConfig::forAgent($view, $model->key), $model),
        ]);
    }

    public function store(Request $request, SaveAgentProfile $save): JsonResponse
    {
        Gate::authorize('ws.manageInbox');
        $data = $request->validate([
            'template' => ['required', 'string', Rule::in(AgentRoleTemplates::KEYS)],
            'name' => ['sometimes', 'nullable', 'string', 'max:'.AgentProfile::NAME_MAX],
        ]);
        try {
            $agent = $save->create($this->current->get(), (string) $data['template'], isset($data['name']) ? (string) $data['name'] : null, self::user($request));
        } catch (AgentLimitReached $e) {
            return self::limit($e);
        }

        return response()->json(['agent' => self::row($agent, [])], 201);
    }

    public function update(Request $request, string $agent, SaveAgentProfile $save, AgentBreakdown $breakdown): JsonResponse
    {
        Gate::authorize('ws.manageInbox');
        $ws = $this->current->get();
        $data = $request->validate([
            'name' => ['sometimes', 'string', 'max:'.AgentProfile::NAME_MAX],
            'avatar' => ['sometimes', 'nullable', 'string', 'max:16', 'regex:/^[^\pL\pN\s<>"\'\/]{1,16}$/u'],
            'description' => ['sometimes', 'nullable', 'string', 'max:'.AgentProfile::DESCRIPTION_MAX],
            // Cómo estaba lo que se cambió (0.77.0): si otra persona cambió lo mismo, se pregunta en lugar de pisarlo.
            'base' => ['sometimes', 'array'],
            'overwrite' => ['sometimes', 'boolean'],
            'own' => ['sometimes', 'array'],
            'own.persona_name' => ['sometimes', 'nullable', 'string', 'max:40', 'regex:/^[\pL\pM .\'-]+$/u'],
            'own.personality' => ['sometimes', 'nullable', 'array'],
            'own.scope' => ['sometimes', 'nullable', 'string', 'max:500'],
            'own.instruction_sections' => ['sometimes', 'nullable', 'array', 'max:'.AgentSettings::SECTIONS_MAX],
            'own.instruction_sections.*.title' => ['nullable', 'string', 'max:80'],
            'own.instruction_sections.*.body' => ['nullable', 'string', 'max:'.AgentSettings::INSTRUCTIONS_MAX],
            'own.skills' => ['sometimes', 'nullable', 'array'],
            'own.skills.*' => ['boolean'],
            'own.actions' => ['sometimes', 'nullable', 'array', 'max:50'],
            'own.actions.*' => ['string', 'regex:'.AgentAction::KEY],
            'own.discount_rules' => ['sometimes', 'nullable', 'array'],
            'own.discount_rules.enabled' => ['sometimes', 'boolean'],
            'own.discount_rules.coupon_code' => ['nullable', 'string', 'max:40'],
            'own.discount_rules.min_subtotal' => ['nullable', 'numeric', 'min:0'],
            'own.discount_rules.description' => ['nullable', 'string', 'max:160'],
            'own.follow_up' => ['sometimes', 'nullable', 'array'],
            'own.max_steps' => ['sometimes', 'nullable', 'integer', 'between:2,10'],
            'transfer' => ['sometimes', 'array'],
            'transfer.enabled' => ['sometimes', 'boolean'],
            'transfer.to' => ['sometimes', 'nullable', 'array', 'max:'.AgentProfile::MAX_KEYS],
            'transfer.to.*' => ['string', 'regex:'.AgentProfile::KEY],
            'transfer.when' => ['sometimes', 'nullable', 'string', 'max:'.AgentProfile::WHEN_MAX],
            'handoff_assignees' => ['sometimes', 'array', 'max:'.AgentProfile::ASSIGNEES_MAX],
            'handoff_assignees.*' => ['string', 'regex:/^usr_[0-9A-Z]{26}$/'],
        ], [
            'own.persona_name.regex' => __('Usa solo letras y espacios para el nombre del asesor.'),
        ]);
        $row = self::draftRow($ws->id, $agent);
        $conflicts = $request->boolean('overwrite') ? [] : AgentDraftPatch::conflicts($data, self::row($row, []), ['own']);
        if ($conflicts !== []) {
            return response()->json((new DraftConflict($conflicts))->body() + ['agent' => self::row($row, self::stats($ws, $breakdown))], 409);
        }
        $model = $save->update($ws, $row, array_diff_key($data, ['base' => 1, 'overwrite' => 1]), self::user($request));

        return response()->json(['agent' => self::row($model, self::stats($ws, $breakdown))]);
    }

    public function destroy(Request $request, string $agent, SaveAgentProfile $save): JsonResponse
    {
        Gate::authorize('ws.manageInbox');
        $ws = $this->current->get();
        $model = self::draftRow($ws->id, $agent);
        $save->delete($ws, $model, self::user($request));
        $fresh = AgentProfile::query()->whereKey($model->id)->first();

        return response()->json(['agent' => $fresh !== null ? self::row($fresh, []) : null]);
    }

    /** Devuelve un agente que se borraba al publicar (extra de la API: `POST agent/agents/{key}/restore`). */
    public function restore(Request $request, string $agent, SaveAgentProfile $save): JsonResponse
    {
        Gate::authorize('ws.manageInbox');
        $ws = $this->current->get();
        try {
            $model = $save->restore($ws, self::draftRow($ws->id, $agent), self::user($request));
        } catch (AgentLimitReached $e) {
            return self::limit($e);
        }

        return response()->json(['agent' => self::row($model, [])]);
    }

    public function pause(Request $request, string $agent, SaveAgentProfile $save): JsonResponse
    {
        return $this->status($request, $agent, 'paused', $save);
    }

    public function resume(Request $request, string $agent, SaveAgentProfile $save): JsonResponse
    {
        return $this->status($request, $agent, 'active', $save);
    }

    public function order(Request $request, SaveAgentProfile $save): JsonResponse
    {
        Gate::authorize('ws.manageInbox');
        $data = $request->validate(['keys' => ['required', 'array', 'max:'.AgentProfile::MAX_KEYS], 'keys.*' => ['string', 'regex:'.AgentProfile::KEY]]);
        $save->order($this->current->get(), array_values(array_map('strval', $data['keys'])), self::user($request));

        return response()->json(['keys' => AgentProfile::query()->orderBy('position')->orderBy('created_at')->pluck('key')->map(fn ($k) => (string) $k)->values()]);
    }

    public function routing(Request $request, SaveAgentRouting $save): JsonResponse
    {
        Gate::authorize('ws.manageInbox');
        $data = $request->validate([
            'rules' => ['present', 'array', 'max:'.AgentRouting::MAX_RULES],
            // Las reglas como estaban al abrir la pantalla (0.77.0).
            'base' => ['sometimes', 'array', 'max:'.AgentRouting::MAX_RULES],
            'rules.*.agent' => ['required', 'string', 'regex:'.AgentProfile::KEY],
            'rules.*.conditions' => ['sometimes', 'array'],
            'rules.*.conditions.channels' => ['sometimes', 'array'],
            'rules.*.conditions.channels.*' => ['string', Rule::in(AgentConditions::CHANNELS)],
            'rules.*.conditions.accounts' => ['sometimes', 'array', 'max:'.AgentRouting::ACCOUNTS_MAX],
            'rules.*.conditions.accounts.*' => ['string', 'regex:/^cha_[0-9A-Z]{26}$/'],
            'rules.*.conditions.source' => ['sometimes', Rule::in(AgentConditions::SOURCE)],
            'rules.*.conditions.customer' => ['sometimes', Rule::in(AgentConditions::CUSTOMER)],
            'rules.*.conditions.hours' => ['sometimes', Rule::in(AgentConditions::HOURS)],
            'rules.*.conditions.topic' => ['sometimes', 'nullable', Rule::in(AgentRouting::TOPICS)],
            // Sin `sometimes`: un tema propio sin descripción se rechaza (si no, la regla quedaría sin tema y tomaría todos los chats).
            'rules.*.conditions.topic_text' => ['nullable', 'string', 'max:'.AgentRouting::TOPIC_TEXT_MAX, 'required_if:rules.*.conditions.topic,custom'],
        ], [
            'rules.*.conditions.topic_text.required_if' => __('Describe el tema propio en pocas palabras.'),
        ]);

        $base = array_key_exists('base', $data) ? array_values((array) $data['base']) : null;
        try {
            return response()->json(['routing' => $save->handle($this->current->get(), array_values((array) $data['rules']), self::user($request), $base)]);
        } catch (DraftConflict $e) {
            return response()->json($e->body() + ['routing' => SaveAgentRouting::draft($this->current->get()->id)], 409);
        }
    }

    public function simulate(Request $request, AgentRouter $router): JsonResponse
    {
        Gate::authorize('ws.useInbox');
        $ws = $this->current->get();
        $data = $request->validate([
            'channel' => ['required', Rule::in(AgentConditions::CHANNELS)],
            'account_id' => ['nullable', 'string', 'regex:/^cha_[0-9A-Z]{26}$/'],
            'source' => ['nullable', Rule::in(['any', 'ad', 'other'])],
            'customer' => ['nullable', Rule::in(AgentConditions::CUSTOMER)],
            'hours' => ['nullable', Rule::in(AgentConditions::HOURS)],
            'text' => ['nullable', 'string', 'max:1000'],
            'view' => ['nullable', Rule::in(['draft', 'published'])],
        ]);
        $view = AgentConfig::for($ws->id, ($data['view'] ?? 'draft') === 'published' ? 'published' : 'draft');
        $hours = in_array($data['hours'] ?? null, ['open', 'closed'], true)
            ? (string) $data['hours']
            : (AgentAttention::outOfHours($ws, $view->settings) ? 'closed' : 'open');
        $situation = [
            'hours' => $hours, 'channel' => (string) $data['channel'],
            'customer' => ($data['customer'] ?? null) === 'returning' ? 'returning' : 'new',
            'source' => ($data['source'] ?? null) === 'ad' ? 'ad' : 'other',
        ];
        $text = (string) PiiScrubber::scrub(trim((string) ($data['text'] ?? '')));

        return response()->json($router->decide($ws->id, $view, $situation, $data['account_id'] ?? null, $text)->toArray());
    }

    /**
     * `PUT inbox/conversations/{id}/ai-agent {agent: clave | 'main' | null}`: cambia a mano el agente del chat (con los
     * permisos del chat, `InboxAccess`). Solo un agente publicado y activo; `main` o null = el principal.
     */
    public function conversation(Request $request, string $conversation, InboxAccess $access, ChangeConversationAgent $change): JsonResponse
    {
        $c = $access->find($request, $conversation);
        $data = $request->validate(['agent' => ['present', 'nullable', 'string', 'regex:'.AgentProfile::KEY]]);
        $key = isset($data['agent']) ? (string) $data['agent'] : AgentProfile::MAIN;
        $to = null;
        if ($key !== AgentProfile::MAIN) {
            $to = AgentConfig::published($c->workspace_id)->find($key);
            if ($to === null || ! $to->isActive()) {
                return response()->json(['message' => __('Ese agente no está atendiendo (en pausa, sin publicar o borrado).'), 'errors' => ['agent' => [__('Ese agente no está atendiendo (en pausa, sin publicar o borrado).')]]], 422);
            }
        }
        $change->handle($c, $to, InboxAccess::userId($request));

        return response()->json(['ai_agent' => $to?->brief() ?? AgentConfig::mainBrief(AgentSettings::current($c->workspace_id))]);
    }

    private function status(Request $request, string $agent, string $status, SaveAgentProfile $save): JsonResponse
    {
        Gate::authorize('ws.manageInbox');
        $ws = $this->current->get();
        try {
            $model = $save->setStatus($ws, self::draftRow($ws->id, $agent), $status, self::user($request));
        } catch (AgentLimitReached $e) {
            return self::limit($e);
        }

        return response()->json(['agent' => self::row($model, [])]);
    }

    /**
     * Una fila de la lista (`AgentRow` de §3.7).
     *
     * @param  array<string, array<string, mixed>>  $stats  clave → lo de los 30 días
     * @return array<string, mixed>
     */
    public static function row(AgentProfile $a, array $stats): array
    {
        $own = [];
        foreach (AgentProfile::OWN_FIELDS as $field) {
            $own[$field] = $a->getAttribute($field);
        }

        return [
            'key' => $a->key, 'name' => $a->name, 'role' => $a->role, 'avatar' => $a->avatar, 'description' => $a->description,
            'status' => $a->status, 'is_new' => ! is_array($a->published), 'pending_delete' => (bool) $a->pending_delete,
            'own' => $own, 'transfer' => $a->transferRules(),
            'handoff_assignees' => array_values(array_map(fn ($id) => PrefixedId::encode(User::ID_PREFIX, (string) $id), (array) ($a->handoff_assignees ?? []))),
            'stats_30d' => $stats[$a->key] ?? ['chats' => 0, 'resolved' => 0, 'handoffs' => 0, 'transfers_out' => 0, 'transfers_in' => 0,
                'avg_score' => null, 'revenue' => '0', 'orders' => 0],
        ];
    }

    /**
     * Lo que rige para el agente (las mismas claves de `own`, con lo del principal donde no personaliza).
     *
     * @return array<string, mixed>
     */
    private static function effective(string $workspaceId, AgentConfigView $view, AgentProfile $agent): array
    {
        $s = $view->settings;
        $actions = AgentAction::query()->where('workspace_id', $workspaceId)->where('status', 'active')->orderBy('created_at')->pluck('key')->map(fn ($k) => (string) $k)->all();
        if (is_array($agent->actions)) {
            $actions = array_values(array_intersect($actions, array_map('strval', $agent->actions)));
        }

        return [
            'persona_name' => $s->persona_name, 'personality' => $s->personalityRules(), 'scope' => $s->scope,
            'instruction_sections' => array_map(fn (array $section) => $section + ['shared' => false], $s->instructionSections()),
            'skills' => $s->skillRules(), 'actions' => $actions,
            'discount_rules' => array_replace(['enabled' => false, 'coupon_code' => null, 'min_subtotal' => null, 'description' => null], (array) ($s->discount_rules ?? [])),
            'follow_up' => $s->followUpRules(), 'max_steps' => (int) $s->max_steps,
        ];
    }

    /** @return array<string, array<string, mixed>> clave → lo de los 30 días (sin el nombre) */
    private static function stats(Workspace $workspace, AgentBreakdown $breakdown): array
    {
        $out = [];
        foreach ($breakdown->rows($workspace, CarbonImmutable::now()->subDays(self::STATS_DAYS)->startOfDay()) as $r) {
            $out[$r['key']] = array_diff_key($r, ['key' => true, 'name' => true, 'avatar' => true]);
        }

        return $out;
    }

    /** @return list<array{id: string, channel: string, name: string}> las cuentas de conversación para las reglas */
    private static function accounts(string $workspaceId): array
    {
        return array_values(ChannelAccount::query()->where('workspace_id', $workspaceId)->holdsChats()
            ->whereIn('channel', array_map(fn (string $c) => Channel::from($c)->value, AgentConditions::CHANNELS))
            ->whereIn('status', ['active', 'paused', 'error', 'disconnected'])->orderBy('created_at')->limit(50)->get()
            ->map(fn (ChannelAccount $a): array => ['id' => $a->publicId(), 'channel' => $a->channel->value, 'name' => (string) $a->display_name])->all());
    }

    private static function draftRow(string $workspaceId, string $key): AgentProfile
    {
        abort_unless(preg_match(AgentProfile::KEY, $key) === 1, 404);

        return AgentProfile::query()->where('workspace_id', $workspaceId)->where('key', $key)->firstOrFail();
    }

    private static function published(Request $request): bool
    {
        return $request->query('view') === 'published';
    }

    private static function limit(AgentLimitReached $e): JsonResponse
    {
        return response()->json(['message' => $e->getMessage(), 'code' => 'limit', 'upgrade_plan' => $e->upgradePlan, 'max' => $e->max], 422);
    }

    private static function user(Request $request): ?string
    {
        $id = $request->user()?->getAuthIdentifier();

        return is_string($id) ? $id : null;
    }
}
