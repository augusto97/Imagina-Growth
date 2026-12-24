<?php

declare(strict_types=1);

namespace App\Domain\Intelligence\Ai\Agent\Http;

use App\Domain\Intelligence\Ai\Agent\Actions\TrainAgent;
use App\Domain\Intelligence\Ai\Agent\Models\AgentQuestion;
use App\Domain\Intelligence\Ai\Agent\Models\AgentTraining;
use App\Domain\Intelligence\Ai\Agent\Models\AgentTrainingMessage;
use App\Domain\Intelligence\Ai\Agent\Support\VisibleTurns;
use App\Domain\Intelligence\Ai\Support\AiAvailability;
use App\Domain\Workspaces\Models\Workspace;
use App\Support\Ids\PrefixedId;
use App\Support\Tenancy\CurrentWorkspace;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;

/**
 * «Entrenar» (0.38.0, inteligencia.md §6.20): el chat donde el agente con IA aprende de una persona del equipo. Lo usa
 * cualquiera que atiende la bandeja (`ws.useInbox`); quien la administra (`ws.manageInbox`) aplica los cambios y los
 * demás los mandan a «Por revisar». Cada persona ve solo sus conversaciones.
 */
final class AgentTrainingController
{
    public function __construct(private readonly CurrentWorkspace $current, private readonly VisibleTurns $visible) {}

    /** GET agent/training: la conversación abierta de la persona (o null), si puede aplicar y si hay IA. */
    public function show(Request $request, AiAvailability $availability): JsonResponse
    {
        Gate::authorize('ws.useInbox');
        $ws = $this->current->get();
        $training = AgentTraining::query()->where('workspace_id', $ws->id)->where('user_id', self::user($request))->where('status', 'open')
            ->orderByDesc('updated_at')->first();
        $reason = $availability->reason($ws->id);

        return response()->json([
            'data' => $training !== null ? self::present($ws, $training) : null,
            'can_apply' => Gate::allows('ws.manageInbox'),
            'ai_available' => $reason === null,
            'ai_unavailable' => $reason,
            'text_max' => TrainAgent::TEXT_MAX,
            'pending_questions' => AgentQuestion::query()->where('workspace_id', $ws->id)->where('status', 'pending')->count(),
        ]);
    }

    /** POST agent/training {kind, turn?, question?}: empieza una conversación nueva (cierra la anterior). */
    public function start(Request $request, TrainAgent $train): JsonResponse
    {
        Gate::authorize('ws.useInbox');
        $ws = $this->current->get();
        $data = $request->validate([
            'kind' => ['required', Rule::in(AgentTraining::KINDS)],
            'turn' => ['nullable', 'string', 'max:40'],
            'question' => ['nullable', 'string', 'max:40'],
        ]);
        // Solo una respuesta de un chat que ve: la conversación trae lo que escribió el cliente (0.87.0).
        $turn = $data['kind'] === 'turn' ? $this->visible->find($request, (string) ($data['turn'] ?? '')) : null;
        $question = null;
        if ($data['kind'] === 'question') {
            $id = PrefixedId::decode(AgentQuestion::ID_PREFIX, (string) ($data['question'] ?? ''));
            $question = ($id !== null ? AgentQuestion::query()->where('workspace_id', $ws->id)->whereKey($id)->first() : null) ?? abort(404);
        }
        $training = $train->start($ws, self::user($request), (string) $data['kind'], $turn, $question);

        return response()->json(['data' => self::present($ws, $training)], 201);
    }

    /** POST agent/training/{training}/messages {text}: la persona responde y el agente propone. */
    public function message(Request $request, string $training, TrainAgent $train): JsonResponse
    {
        Gate::authorize('ws.useInbox');
        $ws = $this->current->get();
        $t = self::own($ws, $request, $training);
        $data = $request->validate(['text' => ['required', 'string', 'max:'.TrainAgent::TEXT_MAX]]);
        $out = $train->reply($ws, $t, (string) $data['text']);

        return response()->json(['data' => [self::presentMessage($ws, $out['owner']), self::presentMessage($ws, $out['agent'])]], 201);
    }

    /** POST agent/training/messages/{message}/apply {edits?}: aplica los cambios o los manda a revisión. */
    public function apply(Request $request, string $message, TrainAgent $train): JsonResponse
    {
        Gate::authorize('ws.useInbox');
        $ws = $this->current->get();
        $m = self::ownMessage($ws, $request, $message);
        $edits = self::edits($request->validate(self::editRules()));
        $train->apply($ws, $m, self::user($request), Gate::allows('ws.manageInbox'), $edits);

        return response()->json(['data' => self::presentMessage($ws, $m->refresh())]);
    }

    /** @return array<string, list<string>> lo que la persona puede cambiar de una propuesta antes de aplicarla */
    public static function editRules(): array
    {
        return [
            'edits' => ['nullable', 'array', 'max:10'],
            'edits.*.text' => ['nullable', 'string', 'max:5000'],
            'edits.*.question' => ['nullable', 'string', 'max:500'],
            'edits.*.skip' => ['nullable', 'boolean'],
        ];
    }

    /**
     * @param  array<string, mixed>  $data  validado con `editRules()`
     * @return array<int, array{text: string|null, question: string|null, skip: bool}>
     */
    public static function edits(array $data): array
    {
        $edits = [];
        foreach ((array) ($data['edits'] ?? []) as $i => $e) {
            $edits[(int) $i] = ['text' => $e['text'] ?? null, 'question' => $e['question'] ?? null, 'skip' => (bool) ($e['skip'] ?? false)];
        }

        return $edits;
    }

    /** POST agent/training/messages/{message}/dismiss: así no. */
    public function dismiss(Request $request, string $message, TrainAgent $train): JsonResponse
    {
        Gate::authorize('ws.useInbox');
        $ws = $this->current->get();
        $m = self::ownMessage($ws, $request, $message);
        $train->dismiss($ws, $m, self::user($request));

        return response()->json(['data' => self::presentMessage($ws, $m->refresh())]);
    }

    /** @return array<string, mixed> */
    public static function present(Workspace $workspace, AgentTraining $training): array
    {
        $context = (array) ($training->context ?? []);
        $messages = AgentTrainingMessage::query()->where('workspace_id', $workspace->id)->where('training_id', $training->id)->orderBy('id')->get();

        return [
            'id' => $training->publicId(), 'kind' => $training->kind(), 'status' => $training->status,
            'context' => [
                'kind' => $training->kind(),
                'turn' => $context['turn'] ?? null, 'question' => $context['question'] ?? null,
                'customer' => $context['customer'] ?? null, 'reply' => $context['reply'] ?? null,
            ],
            'messages' => $messages->map(fn (AgentTrainingMessage $m) => self::presentMessage($workspace, $m))->values()->all(),
            'created_at' => $training->created_at?->toIso8601String(),
        ];
    }

    /** @return array<string, mixed> */
    public static function presentMessage(Workspace $workspace, AgentTrainingMessage $m): array
    {
        $changes = (array) ($m->changes ?? []);

        return [
            'id' => $m->publicId(), 'role' => $m->role, 'text' => $m->text,
            'ask' => isset($m->ask['kind']) ? (string) $m->ask['kind'] : null,
            // El antes es como está ahora: solo tiene sentido mientras el cambio espera.
            'changes' => $changes === [] ? [] : array_map(fn (array $row) => $m->change_status === 'pending' ? $row : [...$row, 'before' => null],
                AgentProposalController::changeRows($workspace, $changes)),
            'change_status' => $m->change_status, 'origin' => $m->origin,
            'created_at' => $m->created_at?->toIso8601String(),
        ];
    }

    private static function own(Workspace $workspace, Request $request, string $publicId): AgentTraining
    {
        $id = PrefixedId::decode(AgentTraining::ID_PREFIX, $publicId);

        return ($id !== null ? AgentTraining::query()->where('workspace_id', $workspace->id)->where('user_id', self::user($request))->whereKey($id)->first() : null)
            ?? abort(404);
    }

    private static function ownMessage(Workspace $workspace, Request $request, string $publicId): AgentTrainingMessage
    {
        $id = PrefixedId::decode(AgentTrainingMessage::ID_PREFIX, $publicId);
        $m = $id !== null ? AgentTrainingMessage::query()->where('workspace_id', $workspace->id)->whereKey($id)->first() : null;
        if ($m === null || ! AgentTraining::query()->where('workspace_id', $workspace->id)->where('user_id', self::user($request))->whereKey($m->training_id)->exists()) {
            abort(404);
        }

        return $m;
    }

    private static function user(Request $request): string
    {
        return (string) $request->user()?->getAuthIdentifier();
    }
}
