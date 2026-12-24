<?php

declare(strict_types=1);

namespace App\Domain\Home\Brief\Fixes;

use App\Domain\Home\Brief\BriefPoint;
use App\Domain\Home\Brief\Sources\AgentSource;
use App\Domain\Home\Models\HomeBriefFix;
use App\Domain\Intelligence\Ai\Agent\Actions\AnswerAgentQuestion;
use App\Domain\Intelligence\Ai\Agent\Actions\RetireKnowledge;
use App\Domain\Intelligence\Ai\Agent\Http\AgentQuestionController;
use App\Domain\Intelligence\Ai\Agent\Models\AgentLesson;
use App\Domain\Intelligence\Ai\Agent\Models\AgentQuestion;
use App\Domain\Intelligence\Ai\Agent\Queries\AgentFrictions;
use App\Domain\Intelligence\Ai\Support\AiAvailability;
use App\Domain\Workspaces\Models\Workspace;
use Illuminate\Validation\ValidationException;

/**
 * Una pregunta del agente, contestada ahí mismo (`fix.kind: answer`, `payload.question: aqs_…`; 0.89.0). La respuesta queda donde la pregunta
 * lo pide (sus preguntas frecuentes, una regla o la ficha), igual que en «Por revisar» → «Te pregunta»; para guardarla en otro lugar, «Cambiar»
 * abre esa pantalla. «Que lo atienda mi equipo» no enseña una respuesta: cuando pregunten eso, pasa el chat. Si quedan más, se sigue ahí mismo;
 * si es lo que más lo frena, después se puede probar con lo que preguntaron esos chats (en «Cómo va», `features/agent/FrictionSheet.tsx`).
 */
final class AnswerFix implements FixHandler
{
    private const REVIEW = 'bandeja/agente?seccion=revisar&parte=preguntas';

    private const KNOWS = 'bandeja/agente?seccion=conocimiento';

    /** Lo más largo que puede ser una respuesta que no es una regla (`AnswerAgentQuestion`). */
    private const ANSWER_MAX = 5000;

    public function __construct(private readonly AnswerAgentQuestion $answers, private readonly RetireKnowledge $retire, private readonly AiAvailability $ai) {}

    public function handles(BriefPoint $point): bool
    {
        return $point->fix['kind'] === 'answer' && is_string($point->fix['payload']['question'] ?? null);
    }

    public function sheet(Workspace $workspace, BriefPoint $point, FixRequest $request): FixSheet
    {
        $question = self::question($point);
        if ($question === null || $question->status !== 'pending' || ! $request->can('manageInbox')) {
            return new FixSheet(title: __('brief.fix.answer.title'), blocked: ['text' => __('brief.fix.answer.gone'), 'action' => ['label' => __('brief.fix.see'), 'to' => self::REVIEW]]);
        }
        [$saveAs] = self::place($question);

        return new FixSheet(
            title: __('brief.fix.answer.title'),
            question: AgentQuestionController::present($question, self::isFriction($point) ? (int) $point->magnitude : 0) + ['save_as' => $saveAs, 'max' => $saveAs === 'lesson' ? AgentLesson::MAX_CHARS : self::ANSWER_MAX],
            notes: [__('brief.fix.answer.kept.'.$saveAs)],
            approve: ['label' => __('brief.fix.answer.teach')],
            edit: ['label' => __('brief.fix.answer.elsewhere'), 'to' => self::REVIEW],
            decline: ['label' => __('brief.fix.answer.handoff')],
            data: ['question' => $question],
        );
    }

    public function act(string $mode, Workspace $workspace, BriefPoint $point, FixRequest $request, FixSheet $sheet): FixResult
    {
        $request->authorize('manageInbox');
        /** @var AgentQuestion $question */
        $question = $sheet->data['question'];
        [$saveAs, $profileKey] = $mode === 'decline' ? ['handoff', null] : self::place($question);
        $answered = $this->answers->answer($workspace, $question, $mode === 'decline' ? '' : (string) $request->text('answer'), $saveAs, null, $profileKey, $request->user->id);
        // Lo que decía otra cosa y la persona eligió reemplazar (el mismo aviso de «Te pregunta»).
        $this->retire->handle($workspace, $request->list('replaces'), $request->user->id, [(string) AgentQuestionController::present($answered)['result_id']]);
        $rule = in_array($saveAs, ['lesson', 'handoff'], true);
        // Sin la IA no hay con qué probarla: la hoja tampoco lo ofrece.
        if (self::isFriction($point) && $saveAs !== 'handoff' && $this->ai->reason($workspace->id) === null) {
            return new FixResult(FixResult::DONE, __('brief.fix.answer.done.'.$saveAs), AgentFrictions::sheet($question), __('brief.fix.answer.try'));
        }

        return new FixResult(
            FixResult::DONE, __('brief.fix.answer.done.'.$saveAs), self::KNOWS.($rule ? '&parte=reglas' : ''), __('brief.fix.answer.see_'.($rule ? 'rules' : 'knows')),
            more: ! self::isFriction($point) && AgentQuestion::query()->where('status', 'pending')->exists() ? (string) __('brief.fix.answer.next') : null,
        );
    }

    public function undo(Workspace $workspace, HomeBriefFix $done, FixRequest $request): string
    {
        // Lo que aprendió se cambia o se borra en «Lo que sabe», con lo demás que ya sabe a la vista.
        throw ValidationException::withMessages(['key' => __('brief.fix.errors.nothing_to_undo')]);
    }

    /** Lo que más lo frena (0.89.0, §6): cada asunto tiene su punto, que se va al contestarlo. */
    private static function isFriction(BriefPoint $point): bool
    {
        return str_starts_with($point->key, AgentSource::FRICTION);
    }

    private static function question(BriefPoint $point): ?AgentQuestion
    {
        return AgentQuestion::findByPublicId((string) ($point->fix['payload']['question'] ?? ''));
    }

    /** @return array{0: string, 1: string|null} dónde queda la respuesta, según lo que pide la pregunta (como `defaultSaveAs` del panel) y qué parte de la ficha */
    private static function place(AgentQuestion $question): array
    {
        return match (true) {
            $question->target === 'lesson' => ['lesson', null],
            $question->profileKey() !== null => ['profile', $question->profileKey()],
            default => ['faq', null],
        };
    }
}
