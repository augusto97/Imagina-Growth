<?php

declare(strict_types=1);

namespace App\Domain\Onboarding\Kits;

use App\Domain\Intelligence\Ai\Agent\Actions\AnswerAgentQuestion;
use App\Domain\Intelligence\Ai\Agent\Models\AgentQuestion;
use App\Domain\Intelligence\Ai\Agent\Support\AgentLessons;

/**
 * Lo que un oficio deja preguntado en «Por revisar» (0.89.0): los datos que quedaron vacíos, las preguntas que solo puede responder
 * el dueño y, con el agente ya atendiendo, las respuestas por aprobar. Una pregunta que ya se hizo, aunque la hayan descartado, no se
 * repite.
 */
final class KitQuestions
{
    public function __construct(private readonly AnswerAgentQuestion $answers) {}

    /**
     * La deja pendiente si no se había hecho.
     *
     * @param  string  $kind  `profile` (un dato), `unknown` (la responde el dueño) o `confirm` (una respuesta por aprobar)
     * @param  string  $target  `faq` o `profile:<parte de la ficha>`
     */
    public function ask(KitRun $run, string $part, string $item, string $text, string $kind, string $target, ?string $why, ?string $proposed = null): bool
    {
        $question = AgentQuestion::query()->firstOrCreate(['workspace_id' => $run->workspace->id, 'question_hash' => AgentLessons::hash($text)], [
            'question' => mb_substr($text, 0, AgentQuestion::MAX_CHARS), 'context' => $why !== null ? ['why' => $why] : null, 'kind' => $kind, 'target' => $target,
            'proposed_answer' => $proposed, 'status' => 'pending', 'origin' => 'setup', 'asks' => 1,
        ]);
        if (! $question->wasRecentlyCreated) {
            return false;
        }
        $run->ledger->put($part, $item, 'question', $question->id, '');

        return true;
    }

    /** El dato ya se escribió en otro lado: la pregunta queda respondida. */
    public function answered(KitRun $run, string $text, string $answer, string $savedAs): void
    {
        $question = AgentQuestion::query()->where('question_hash', AgentLessons::hash($text))->where('status', 'pending')->first();
        if ($question !== null) {
            $this->answers->markAnswered($run->workspace, $question, $answer, 'profile', $savedAs, (string) $run->userId);
        }
    }

    /** Quita la que sigue esperando. Una respondida o descartada ya es del negocio. */
    public function withdraw(string $id): bool
    {
        $question = AgentQuestion::query()->find($id);
        if ($question === null) {
            return true;
        }

        return $question->status === 'pending' && $question->delete() === true;
    }
}
