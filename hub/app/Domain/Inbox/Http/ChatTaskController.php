<?php

declare(strict_types=1);

namespace App\Domain\Inbox\Http;

use App\Domain\Billing\Http\RequirePlanModule;
use App\Domain\Inbox\Models\ChatTask;
use App\Domain\Inbox\Premium\InboxAccess;
use App\Domain\Inbox\Tasks\ChatActions;
use App\Domain\Inbox\Tasks\ChatTaskBlocked;
use App\Domain\Inbox\Tasks\ChatTasks;
use App\Domain\Inbox\Tasks\EndChatTask;
use App\Domain\Inbox\Tasks\StartChatTask;
use App\Domain\Workspaces\Models\User;
use App\Support\Tenancy\CurrentWorkspace;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/**
 * Las acciones de un chat (0.79.0, docs/diseno/acciones-chat-citas-pago.md §11): qué se puede, iniciar y detener. El chat
 * pasa por la puerta de siempre (`InboxAccess`: lo que esa persona no ve es 404).
 */
final class ChatTaskController
{
    public function __construct(private readonly CurrentWorkspace $current, private readonly InboxAccess $access) {}

    /** GET inbox/conversations/{id}/actions */
    public function actions(Request $request, string $conversation, ChatActions $actions): JsonResponse
    {
        return response()->json($actions->for($this->current->get(), $this->access->find($request, $conversation)));
    }

    /** POST inbox/conversations/{id}/tasks {kind, service?, date?, part?, question_set?, skip?, after} */
    public function store(Request $request, string $conversation, StartChatTask $start): JsonResponse
    {
        $chat = $this->access->find($request, $conversation);
        $data = $request->validate([
            'kind' => ['required', Rule::in(ChatTask::KINDS)],
            'service' => ['nullable', 'string', 'max:40'],
            'date' => ['nullable', 'string', 'regex:/^(?:soon|week|\d{4}-\d{2}-\d{2})$/'],
            'part' => ['nullable', Rule::in(['morning', 'afternoon', 'evening'])],
            'question_set' => ['required_if:kind,questions', 'nullable', 'string', 'max:40'],
            'skip' => ['sometimes', 'array', 'max:8'],
            'skip.*' => ['string', 'max:40'],
            'after' => ['required', Rule::in(['team', 'ai'])],
        ], ['date.regex' => __('Elige un día válido.'), 'question_set.required_if' => __('Elige las preguntas.')]);
        $date = $data['date'] ?? null;
        if (is_string($date) && ! in_array($date, ['soon', 'week'], true)) {
            $today = now()->setTimezone(ChatTasks::timezone($this->current->get()));
            $request->validate(['date' => ['date_format:Y-m-d', 'after_or_equal:'.$today->toDateString(),
                'before_or_equal:'.$today->addDays((int) config('igr-inbox.tasks.max_days_ahead', 180))->toDateString()]], ['date.*' => __('Elige un día de hoy en adelante.')]);
        }
        /** @var User $user */
        $user = $request->user();
        /** @var 'booking'|'questions' $kind */
        $kind = $data['kind'];
        try {
            $task = $start->handle($this->current->get(), $chat, $kind, $data, $user);
        } catch (ChatTaskBlocked $e) {
            return $e->reason === 'plan'
                ? response()->json(['error' => 'plan_required', 'module' => 'bookings', 'message' => RequirePlanModule::message('bookings')], 402)
                : response()->json(array_filter(['error' => $e->reason ?? 'chat_task', 'message' => $e->getMessage(), 'by' => $e->by], fn ($v) => $v !== null), $e->reason === 'running' ? 409 : 422);
        }

        return response()->json(ChatTasks::present($task), 201);
    }

    /** POST inbox/conversations/{id}/tasks/{ctk}/stop. Si ya terminó, no pasa nada. */
    public function stop(Request $request, string $conversation, string $task, EndChatTask $end): JsonResponse
    {
        $chat = $this->access->find($request, $conversation);
        $id = ChatTasks::id(ChatTask::ID_PREFIX, $task);
        $model = $id !== null ? ChatTask::query()->where('conversation_id', $chat->id)->find($id) : null;
        abort_if($model === null, 404);
        $end->handle($model, 'team_stopped', InboxAccess::userId($request), conversation: $chat);

        return response()->json(['ok' => true]);
    }
}
