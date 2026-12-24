<?php

declare(strict_types=1);

namespace App\Domain\Intelligence\Ai\Agent\Http;

use App\Domain\Inbox\Premium\InboxAccess;
use App\Domain\Intelligence\Ai\Agent\Actions\CorrectReply;
use App\Domain\Intelligence\Ai\Agent\Actions\TrainAgent;
use App\Domain\Intelligence\Ai\Agent\Models\AgentTraining;
use App\Domain\Intelligence\Ai\Agent\Models\AgentTrainingMessage;
use App\Domain\Intelligence\Ai\Agent\Models\AgentTurn;
use App\Domain\Intelligence\Ai\Agent\Support\ReplyBasis;
use App\Domain\Intelligence\Ai\Agent\Support\ReplyCorrection;
use App\Domain\Intelligence\Ai\Agent\Support\VisibleTurns;
use App\Domain\Intelligence\Ai\Contracts\AiGateway;
use App\Support\Ids\PrefixedId;
use App\Support\Tenancy\CurrentWorkspace;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;

/**
 * Un mensaje de la IA, visto desde el chat (0.87.0, inteligencia.md §6.25): en qué se basó y corregirlo sin salir. Lo abre quien ve ese
 * chat (`VisibleTurns`; el de otro es 404). Quien administra el agente (`ws.manageInbox`) aplica la corrección, la comprueba y la
 * deshace; los demás la mandan a revisión.
 */
final class AgentReplyController
{
    public function __construct(private readonly VisibleTurns $visible, private readonly CurrentWorkspace $current, private readonly AiGateway $ai) {}

    /**
     * GET agent/turns/{turn}/basis: «En qué se basó». Nunca devuelve lo que contestaron las herramientas ni una clave interna
     * (`ReplyBasis`); los enlaces a cada fuente, solo para quien administra el agente.
     */
    public function basis(Request $request, string $turn): JsonResponse
    {
        $t = $this->turn($request, $turn);
        $manage = Gate::allows('ws.manageInbox');

        return response()->json([
            'id' => $t->publicId(),
            'customer' => AgentReviewController::customerText($t),
            'reply' => AgentReviewController::replyText($t),
            'fixed' => ReplyBasis::fixed($t),
            'handoff_reason' => $t->status === 'handoff' ? $t->handoff_reason : null,
            ...ReplyBasis::shown($t, $manage),
            'can_manage' => $manage,
        ]);
    }

    /** GET agent/turns/{turn}/correction: la corrección de esa respuesta y cómo va su comprobación. */
    public function correction(Request $request, string $turn): JsonResponse
    {
        $t = $this->turn($request, $turn);
        $message = ReplyCorrection::of($t);

        return response()->json(['correction' => $message !== null && in_array($message->change_status, ['applied', 'sent'], true) ? $this->state($request, $message) : null]);
    }

    /** POST agent/turns/{turn}/correction {text, after?}: qué debió responder. La IA propone el cambio; nada cambia todavía. */
    public function propose(Request $request, string $turn, CorrectReply $correct): JsonResponse
    {
        $t = $this->turn($request, $turn);
        $data = $request->validate(['text' => ['required', 'string', 'max:'.TrainAgent::TEXT_MAX], 'after' => ['nullable', 'string', 'max:40']]);
        $after = is_string($data['after'] ?? null) ? $this->own($request, $t, $data['after']) : null;
        $workspace = $this->current->get();
        $message = $correct->propose($workspace, $t, InboxAccess::userId($request), (string) $data['text'], $after);
        $manage = Gate::allows('ws.manageInbox');

        return response()->json([
            'message' => AgentTrainingController::presentMessage($workspace, $message), 'can_manage' => $manage,
            'tests' => $manage ? ReplyCorrection::tests($workspace, ReplyCorrection::of($t), $this->ai) : null,
        ], 201);
    }

    /** POST agent/turns/{turn}/correction/{message}/apply {edits?, save_test?, check?}: aplicarla o mandarla a revisión. */
    public function apply(Request $request, string $turn, string $message, CorrectReply $correct): JsonResponse
    {
        $t = $this->turn($request, $turn);
        $m = $this->own($request, $t, $message);
        $data = $request->validate(AgentTrainingController::editRules() + ['save_test' => ['sometimes', 'boolean'], 'check' => ['sometimes', 'boolean']]);
        $problems = $correct->apply($this->current->get(), $t, $m, InboxAccess::userId($request), Gate::allows('ws.manageInbox'),
            AgentTrainingController::edits($data), (bool) ($data['save_test'] ?? false), (bool) ($data['check'] ?? false));

        return response()->json(['correction' => $this->state($request, $m->refresh()), 'problems' => (object) $problems]);
    }

    /** POST agent/turns/{turn}/correction/{message}/check: comprobar una corrección ya aplicada (gasta IA). */
    public function check(Request $request, string $turn, string $message, CorrectReply $correct): JsonResponse
    {
        Gate::authorize('ws.manageInbox');
        $m = $this->current($this->turn($request, $turn), $message);
        $correct->check($this->current->get(), $m, InboxAccess::userId($request));

        return response()->json(['correction' => $this->state($request, $m->refresh())], 202);
    }

    /** POST agent/turns/{turn}/correction/{message}/undo: todo vuelve a como estaba. `fix`: si a esa respuesta le queda una corrección de antes. */
    public function undo(Request $request, string $turn, string $message, CorrectReply $correct): JsonResponse
    {
        Gate::authorize('ws.manageInbox');
        $t = $this->turn($request, $turn);
        $m = $this->current($t, $message);
        $correct->undo($this->current->get(), $t, $m, InboxAccess::userId($request));

        return response()->json(['correction' => $this->state($request, $m->refresh()), 'fix' => ReplyCorrection::of($t->refresh())?->change_status]);
    }

    /** POST agent/turns/{turn}/correction/{message}/dismiss: cerró sin aplicar. */
    public function dismiss(Request $request, string $turn, string $message, TrainAgent $train): JsonResponse
    {
        $m = $this->own($request, $this->turn($request, $turn), $message);
        $train->dismiss($this->current->get(), $m, InboxAccess::userId($request));

        return response()->json(['dismissed' => true]);
    }

    /** @return array<string, mixed> */
    private function state(Request $request, AgentTrainingMessage $message): array
    {
        $workspace = $this->current->get();
        $userId = InboxAccess::userId($request);
        $state = ReplyCorrection::present($workspace, $message, $userId, Gate::allows('ws.manageInbox'));
        $running = ($state['check']['status'] ?? null) === 'running';
        if ($state['check'] !== null && ! $running && $message->test_run_id !== null) {
            ReplyCorrection::markSeen($workspace->id, $message->test_run_id, $userId);
        }

        // Cuántas pruebas correría «Comprobar», para decirlo antes. Mientras corre no se ofrece, y lo que aplicó otra pantalla no se comprueba aquí.
        return $state + ['tests' => $state['can_undo'] && ! $running ? ReplyCorrection::tests($workspace, $message, $this->ai) : null];
    }

    /** Una respuesta de un chat que esta persona ve. Las de «Pruébalo» no tienen chat. */
    private function turn(Request $request, string $publicId): AgentTurn
    {
        Gate::authorize('ws.useInbox');
        $turn = $this->visible->find($request, $publicId);
        abort_if($turn->conversation_id === null || $turn->is_test, 404);

        return $turn;
    }

    /** Una propuesta que esta misma persona está haciendo para esa respuesta. */
    private function own(Request $request, AgentTurn $turn, string $publicId): AgentTrainingMessage
    {
        $id = PrefixedId::decode(AgentTrainingMessage::ID_PREFIX, $publicId);
        $message = $id !== null ? AgentTrainingMessage::query()->where('workspace_id', $turn->workspace_id)->whereKey($id)->first() : null;
        $training = $message !== null ? AgentTraining::query()->where('workspace_id', $turn->workspace_id)->where('user_id', InboxAccess::userId($request))->whereKey($message->training_id)->first() : null;
        abort_if($message === null || $training === null || ! $training->inChat() || ($training->context['turn'] ?? null) !== $turn->publicId(), 404);

        return $message;
    }

    /** La corrección que tiene esa respuesta, de quien sea. */
    private function current(AgentTurn $turn, string $publicId): AgentTrainingMessage
    {
        $message = ReplyCorrection::of($turn);
        abort_if($message === null || $message->publicId() !== $publicId, 404);

        return $message;
    }
}
