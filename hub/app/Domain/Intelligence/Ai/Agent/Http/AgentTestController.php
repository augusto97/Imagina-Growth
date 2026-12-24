<?php

declare(strict_types=1);

namespace App\Domain\Intelligence\Ai\Agent\Http;

use App\Domain\Intelligence\Ai\Agent\Actions\DraftAgentTestCase;
use App\Domain\Intelligence\Ai\Agent\Actions\SaveAgentProcedure;
use App\Domain\Intelligence\Ai\Agent\Actions\SaveAgentTestCase;
use App\Domain\Intelligence\Ai\Agent\Actions\StartAgentTestRun;
use App\Domain\Intelligence\Ai\Agent\Jobs\SuggestAgentTestCases;
use App\Domain\Intelligence\Ai\Agent\Models\AgentProcedure;
use App\Domain\Intelligence\Ai\Agent\Models\AgentSettings;
use App\Domain\Intelligence\Ai\Agent\Models\AgentTestCase;
use App\Domain\Intelligence\Ai\Agent\Models\AgentTestResult;
use App\Domain\Intelligence\Ai\Agent\Models\AgentTestRun;
use App\Domain\Intelligence\Ai\Agent\Models\AgentTurn;
use App\Domain\Intelligence\Ai\Agent\Support\AgentTests;
use App\Domain\Intelligence\Ai\Contracts\AiGateway;
use App\Domain\Messaging\Models\Conversation;
use App\Domain\Messaging\Models\Message;
use App\Domain\Workspaces\Actions\RecordAuditLog;
use App\Support\Tenancy\CurrentWorkspace;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;

/**
 * Casos de prueba y simulaciones del agente (0.18.0, inteligencia.md §6.15, modulos.md M11 «Calidad»): la lista con su
 * último resultado, crear a mano o desde un chat real o «Pruébalo», los que sugiere la IA, correr uno, todos o «Probar
 * antes de publicar» (lo publicado contra el borrador, con las regresiones) y la opción «Probar siempre antes de
 * publicar». Ver: `ws.useInbox`; cambiar y correr: `ws.manageInbox`. Rutas en routes/api/agent.php.
 */
final class AgentTestController
{
    public function __construct(private readonly CurrentWorkspace $current) {}

    public function index(AiGateway $ai): JsonResponse
    {
        Gate::authorize('ws.useInbox');
        $ws = $this->current->get();
        $cases = AgentTestCase::kept()->orderByRaw("case when status = 'suggested' then 1 else 0 end")->orderByDesc('created_at')->orderByDesc('id')->get();
        $last = self::ownRuns()->orderByDesc('created_at')->first();
        if ($last !== null) {
            AgentTests::expireStale($last);
        }

        return response()->json([
            'cases' => $cases->where('status', '!=', 'suggested')->map(fn (AgentTestCase $c) => AgentTests::presentCase($c))->values(),
            'suggestions' => $cases->where('status', 'suggested')->map(fn (AgentTestCase $c) => AgentTests::presentCase($c))->values(),
            'last_run' => $last !== null ? AgentTests::presentRun($last) : null,
            'settings' => AgentSettings::current($ws->id)->qualityRules(),
            'limits' => ['max_cases' => (int) config('igr-ai.tests.max_cases', 25), 'daily_runs' => (int) config('igr-ai.tests.daily_runs', 20),
                'runs_today' => AgentTestRun::query()->where('created_at', '>=', Carbon::now()->subDay())->count(), 'max_saved' => (int) config('igr-ai.tests.max_saved', 100)],
            'procedures' => AgentProcedure::query()->where('reviewed', true)->where('pending_delete', false)->orderBy('position')->get(['key', 'name'])
                ->map(fn (AgentProcedure $p) => ['key' => $p->key, 'name' => $p->name])->values(),
            'tools' => SaveAgentProcedure::toolChoices(),
            'suggesting' => Cache::has(SuggestAgentTestCases::runningKey($ws->id)),
            'suggest_result' => Cache::get(SuggestAgentTestCases::resultKey($ws->id)),
            'ai_available' => $ai->available($ws->id),
            'can_manage' => Gate::allows('ws.manageInbox'),
        ]);
    }

    public function store(Request $request, SaveAgentTestCase $save): JsonResponse
    {
        Gate::authorize('ws.manageInbox');
        $data = $request->validate(SaveAgentTestCase::rules() + [
            'origin' => ['sometimes', Rule::in(['own', 'chat', 'sandbox'])],
            'conversation' => ['sometimes', 'nullable', 'string', 'max:40'],
        ]);
        $conversationId = null;
        if (($data['origin'] ?? 'own') === 'chat' && is_string($data['conversation'] ?? null)) {
            $conversationId = (Conversation::findByPublicId($data['conversation']) ?? abort(404))->id;
        }
        $case = $save->create($this->current->get(), $data, (string) ($data['origin'] ?? 'own'), self::user($request), $conversationId);

        return response()->json(['case' => AgentTests::presentCase($case)], 201);
    }

    public function update(Request $request, string $case, SaveAgentTestCase $save): JsonResponse
    {
        Gate::authorize('ws.manageInbox');
        $model = self::find($case);
        $data = $request->validate(SaveAgentTestCase::rules(true));

        return response()->json(['case' => AgentTests::presentCase($save->update($model, $data, self::user($request)))]);
    }

    public function destroy(Request $request, string $case, SaveAgentTestCase $save): JsonResponse
    {
        Gate::authorize('ws.manageInbox');
        $save->delete(self::find($case), self::user($request));

        return response()->json(['deleted' => true]);
    }

    /** Aceptar un caso que sugirió la IA (con lo que el dueño le cambió). */
    public function accept(Request $request, string $case, SaveAgentTestCase $save): JsonResponse
    {
        Gate::authorize('ws.manageInbox');
        $model = self::find($case, true);
        $data = $request->validate(SaveAgentTestCase::rules(true));

        return response()->json(['case' => AgentTests::presentCase($save->accept($model, $data, self::user($request)))]);
    }

    public function dismiss(Request $request, string $case, SaveAgentTestCase $save): JsonResponse
    {
        Gate::authorize('ws.manageInbox');
        $save->delete(self::find($case, true), self::user($request));

        return response()->json(['deleted' => true]);
    }

    /**
     * «Guardar como caso de prueba» desde un chat real o desde la revisión de un turno: el borrador (sin guardar) con los
     * últimos mensajes del cliente sin datos personales y la situación del chat.
     */
    public function draftFromChat(Request $request, DraftAgentTestCase $draft): JsonResponse
    {
        Gate::authorize('ws.manageInbox');
        $data = $request->validate([
            'conversation' => ['required_without:turn', 'nullable', 'string', 'max:40'],
            'turn' => ['required_without:conversation', 'nullable', 'string', 'max:40'],
            'message' => ['sometimes', 'nullable', 'string', 'max:40'],
        ]);
        $until = null;
        if (is_string($data['turn'] ?? null)) {
            $turn = AgentTurn::findByPublicId($data['turn']) ?? abort(404);
            $conversation = $turn->conversation_id !== null ? Conversation::query()->find($turn->conversation_id) : null;
            $until = $turn->inbound_message_id;
        } else {
            $conversation = Conversation::findByPublicId((string) $data['conversation']);
            if (is_string($data['message'] ?? null)) {
                $until = Message::findByPublicId($data['message'])?->id;
            }
        }
        if ($conversation === null) {
            abort(404);
        }

        return response()->json(['draft' => $draft->fromChat($conversation, $until)]);
    }

    /** «Sugerir casos»: la IA propone casos con lo que sabe el agente y los temas de los chats (en cola). */
    public function suggest(Request $request, AiGateway $ai): JsonResponse
    {
        Gate::authorize('ws.manageInbox');
        $ws = $this->current->get();
        if (! $ai->available($ws->id)) {
            return response()->json(['message' => __('La IA no está disponible ahora. Inténtalo en un rato.')], 422);
        }
        Cache::put(SuggestAgentTestCases::runningKey($ws->id), true, 600);
        Cache::forget(SuggestAgentTestCases::resultKey($ws->id));
        SuggestAgentTestCases::dispatch($ws->id, self::user($request));

        return response()->json(['queued' => true], 202);
    }

    /** «Correr todos», uno o algunos casos, o «Probar antes de publicar» (`compare`). */
    public function run(Request $request, StartAgentTestRun $start): JsonResponse
    {
        Gate::authorize('ws.manageInbox');
        $data = $request->validate([
            'target' => ['required', Rule::in(AgentTestRun::TARGETS)],
            'cases' => ['sometimes', 'nullable', 'array', 'max:'.(int) config('igr-ai.tests.max_cases', 25)],
            'cases.*' => ['string', 'max:40'],
            'purpose' => ['sometimes', Rule::in(['manual', 'before_publish'])],
        ]);
        $cases = is_array($data['cases'] ?? null) ? array_values(array_map('strval', $data['cases'])) : null;
        $run = $start->handle($this->current->get(), (string) $data['target'], $cases, (string) ($data['purpose'] ?? 'manual'), self::user($request));

        return response()->json(['run' => AgentTests::presentRun($run)], 202);
    }

    public function runs(): JsonResponse
    {
        Gate::authorize('ws.useInbox');

        return response()->json(['runs' => self::ownRuns()->orderByDesc('created_at')->limit(10)->get()
            ->map(fn (AgentTestRun $r) => AgentTests::presentRun($r))->values()]);
    }

    /** Una corrida con lo de cada caso: en `compare`, lo publicado y el borrador lado a lado y si es una regresión. */
    public function showRun(string $run): JsonResponse
    {
        Gate::authorize('ws.useInbox');
        $model = AgentTestRun::findByPublicId($run) ?? abort(404);
        AgentTests::expireStale($model);
        $results = AgentTestResult::query()->where('run_id', $model->id)->get()->groupBy('case_id');
        $cases = AgentTestCase::query()->whereIn('id', (array) $model->case_ids)->get()->keyBy('id');
        $rows = [];
        foreach ((array) $model->case_ids as $caseId) {
            $case = $cases->get($caseId);
            $byTarget = [];
            foreach ($results->get($caseId, collect()) as $r) {
                $byTarget[$r->target] = AgentTests::presentResult($r);
            }
            $rows[] = [
                'case' => $case !== null ? ['id' => $case->publicId(), 'name' => $case->name] : ['id' => null, 'name' => __('Caso borrado')],
                'results' => (object) $byTarget,
                'regression' => ($byTarget['published']['status'] ?? null) === 'pass' && ($byTarget['draft']['status'] ?? null) === 'fail',
            ];
        }

        return response()->json(['run' => AgentTests::presentRun($model), 'cases' => $rows]);
    }

    /** «Calificar mis chats» y «Probar siempre antes de publicar»: se guardan al instante (no van al borrador). */
    public function settings(Request $request, RecordAuditLog $audit): JsonResponse
    {
        Gate::authorize('ws.manageInbox');
        $ws = $this->current->get();
        $data = $request->validate(['score_chats' => ['sometimes', 'boolean'], 'test_before_publish' => ['sometimes', 'boolean']]);
        $settings = AgentSettings::current($ws->id);
        $settings->fill(['workspace_id' => $ws->id, 'quality' => array_replace($settings->qualityRules(), array_map('boolval', $data))]);
        $settings->save();
        $audit->handle('agent.quality_settings_changed', null, $data, $ws->id, null, self::user($request));

        return response()->json(['settings' => $settings->qualityRules()]);
    }

    /**
     * Las corridas del negocio, sin las que prueban una respuesta de «Lo que más te frena» (0.89.0).
     *
     * @return Builder<AgentTestRun>
     */
    private static function ownRuns(): Builder
    {
        return AgentTestRun::query()->where('purpose', '!=', AgentTestRun::FRICTION);
    }

    private static function find(string $publicId, bool $suggested = false): AgentTestCase
    {
        $model = AgentTestCase::findByPublicId($publicId);
        if ($model === null || $model->status === AgentTestCase::TRIAL || ($model->status === 'suggested') !== $suggested) {
            abort(404);
        }

        return $model;
    }

    private static function user(Request $request): ?string
    {
        $id = $request->user()?->getAuthIdentifier();

        return is_string($id) ? $id : null;
    }
}
