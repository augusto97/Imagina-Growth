<?php

declare(strict_types=1);

namespace App\Domain\Intelligence\Ai\Agent\Http;

use App\Domain\Inbox\Premium\InboxAccess;
use App\Domain\Intelligence\Ai\Agent\Actions\CheckFriction;
use App\Domain\Intelligence\Ai\Agent\Data\FrictionRow;
use App\Domain\Intelligence\Ai\Agent\Models\AgentQuestion;
use App\Domain\Intelligence\Ai\Agent\Queries\AgentFrictions;
use App\Domain\Intelligence\Ai\Agent\Support\TaughtAnswers;
use App\Domain\Intelligence\Ai\Agent\Support\VisibleTurns;
use App\Support\Tenancy\CurrentWorkspace;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;

/**
 * «Lo que más te frena» en «Cómo va» (0.89.0, docs/diseno/se-mantiene-solo.md §6): los asuntos en los que el agente se quedó sin respuesta, sus
 * chats, la prueba de la respuesta con esos chats y si sirvió. Se contesta en `agent/questions/{question}/answer`: es la misma lista. Ver:
 * `ws.useInbox`; contestar y probar: `ws.manageInbox`.
 */
final class AgentFrictionController
{
    public function __construct(private readonly CurrentWorkspace $current, private readonly AgentFrictions $frictions) {}

    /** GET agent/frictions */
    public function index(): JsonResponse
    {
        Gate::authorize('ws.useInbox');
        $ws = $this->current->get();
        $manages = Gate::allows('ws.manageInbox');

        return response()->json([
            'days' => AgentFrictions::DAYS,
            'data' => array_map(fn (FrictionRow $row): array => self::present($row, $manages), array_slice($this->frictions->rows($ws->id), 0, AgentFrictions::ROWS)),
            'results' => $manages ? array_map(fn (array $told): array => [
                'id' => $told['question']->publicId(), 'theme' => $told['question']->theme, 'label' => FrictionRow::label($told['question']), 'state' => $told['state'],
                'days' => $told['days'], 'before' => $told['before'], 'after' => $told['after'], 'answered_at' => $told['question']->answered_at?->toIso8601String(),
            ], $this->frictions->results($ws->id)) : [],
        ]);
    }

    /** GET agent/frictions/{friction}/chats?page= : los mismos chats que se contaron; quien solo ve los suyos, los suyos. */
    public function chats(Request $request, string $friction, VisibleTurns $visible): JsonResponse
    {
        Gate::authorize('ws.useInbox');
        $page = (int) ($request->validate(['page' => ['nullable', 'integer', 'min:1', 'max:200']])['page'] ?? 1);
        $list = $this->frictions->chats($this->current->get()->id, $friction, InboxAccess::seesAll() ? null : $visible->chats($request), $page) ?? abort(404);

        return response()->json($list + ['page' => $page, 'more' => $list['visible'] > $page * AgentFrictions::PER_PAGE]);
    }

    /** POST agent/frictions/{question}/check: lo que contestaría ahora en unos de esos chats, sin escribirle a nadie. */
    public function check(Request $request, string $question, CheckFriction $check): JsonResponse
    {
        Gate::authorize('ws.manageInbox');
        $q = AgentQuestion::findByPublicId($question) ?? abort(404);

        return response()->json(['check' => $check->start($this->current->get(), $q, InboxAccess::userId($request))], 202);
    }

    /** GET agent/frictions/{question}/check: la pregunta (con su respuesta, si ya la tiene), con cuántos chats se prueba y cómo va o cómo salió la última prueba. */
    public function checked(string $question, CheckFriction $check): JsonResponse
    {
        Gate::authorize('ws.manageInbox');
        $q = AgentQuestion::findByPublicId($question) ?? abort(404);
        // Con la respuesta como está hoy en lo que sabe; si la borraron, se contesta otra vez.
        $there = TaughtAnswers::locate($q);

        return response()->json([
            'question' => AgentQuestionController::present($q, $this->frictions->chatsByQuestion($q->workspace_id)[$q->id] ?? 0), 'gone' => ! $there,
            'to' => AgentFrictions::whereItIs($q), 'chats' => $check->chats($q), 'check' => $there ? $check->last($q) : null,
        ]);
    }

    /** @return array<string, mixed> */
    private static function present(FrictionRow $row, bool $manages): array
    {
        return [
            'id' => $row->id, 'kind' => $row->kind, 'theme' => $row->question?->theme, 'label' => $row->question !== null ? FrictionRow::label($row->question) : null, 'name' => $row->name,
            'count' => $row->count, 'all_passed' => $row->allPassed, 'since' => $row->since,
            // Quien no administra la bandeja lo ve sin el botón.
            'to' => $manages ? $row->to : null,
            'question' => $manages && $row->question !== null ? AgentQuestionController::present($row->question, $row->count) : null,
        ];
    }
}
