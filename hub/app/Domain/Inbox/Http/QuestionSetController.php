<?php

declare(strict_types=1);

namespace App\Domain\Inbox\Http;

use App\Domain\Inbox\Models\ChatQuestionSet;
use App\Domain\Inbox\Premium\InboxAccess;
use App\Domain\Inbox\Tasks\ChatActions;
use App\Domain\Inbox\Tasks\SaveQuestionSet;
use App\Support\Tenancy\CurrentWorkspace;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;

/** Las preguntas de «Pedir datos» (0.79.0): todos en la bandeja las usan; las administra `manageInbox`. */
final class QuestionSetController
{
    public function __construct(private readonly CurrentWorkspace $current, private readonly SaveQuestionSet $save) {}

    public function index(): JsonResponse
    {
        Gate::authorize('ws.useInbox');

        return response()->json(['data' => ChatQuestionSet::query()->orderBy('name')->get()->map(fn (ChatQuestionSet $s) => ChatActions::present($s))->all()]);
    }

    public function store(Request $request): JsonResponse
    {
        Gate::authorize('ws.manageInbox');
        $set = $this->save->save($this->current->get(), null, $this->validated($request), InboxAccess::userId($request));

        return response()->json(ChatActions::present($set), 201);
    }

    public function update(Request $request, string $set): JsonResponse
    {
        Gate::authorize('ws.manageInbox');
        $model = ChatQuestionSet::findByPublicId($set) ?? abort(404);

        return response()->json(ChatActions::present($this->save->save($this->current->get(), $model, $this->validated($request, $model), InboxAccess::userId($request))));
    }

    public function destroy(string $set): JsonResponse
    {
        Gate::authorize('ws.manageInbox');
        $this->save->delete($this->current->get(), ChatQuestionSet::findByPublicId($set) ?? abort(404));

        return response()->json(['ok' => true]);
    }

    /** @return array<string, mixed> al editar, solo lo que llegó */
    private function validated(Request $request, ?ChatQuestionSet $set = null): array
    {
        $need = $set === null ? 'required' : 'sometimes';

        return $request->validate([
            'name' => [$need, 'string', 'max:80'],
            'shortcut' => [$need, 'string', 'max:32', 'regex:/^[a-z0-9_-]+$/', Rule::notIn(SaveQuestionSet::RESERVED),
                Rule::unique('chat_question_sets', 'shortcut')->where('workspace_id', $this->current->id())->ignore($set?->id)],
            'intro' => ['sometimes', 'nullable', 'string', 'max:300'],
            'outro' => ['sometimes', 'nullable', 'string', 'max:300'],
            'active' => ['sometimes', 'boolean'],
            'questions' => [$need, 'array', 'min:1', 'max:'.SaveQuestionSet::QUESTIONS_MAX],
            'questions.*.id' => ['sometimes', 'nullable', 'string', 'max:40'],
            'questions.*.text' => ['required', 'string', 'max:200'],
            'questions.*.type' => ['required', Rule::in(ChatQuestionSet::QUESTION_TYPES)],
            'questions.*.options' => ['sometimes', 'nullable', 'array', 'max:'.SaveQuestionSet::OPTIONS_MAX],
            'questions.*.options.*' => ['nullable', 'string', 'max:'.SaveQuestionSet::OPTION_MAX],
            'questions.*.optional' => ['sometimes', 'boolean'],
            'questions.*.field' => ['sometimes', 'nullable', 'string', 'max:40'],
        ], ['shortcut.regex' => __('El atajo solo lleva minúsculas, números, guiones o guion bajo.'), 'shortcut.unique' => __('Ya hay unas preguntas con ese atajo.'),
            'shortcut.not_in' => __('Ese atajo ya abre una acción del chat. Usa otro.'),
            'questions.required' => __('Escribe al menos una pregunta.'), 'questions.min' => __('Escribe al menos una pregunta.'), 'questions.max' => __('Máximo :max preguntas: cuantas menos, más responden.'),
            'questions.*.text.required' => __('Escribe la pregunta.')]);
    }
}
