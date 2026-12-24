<?php

declare(strict_types=1);

namespace App\Domain\Intelligence\Ai\Agent\Support;

use App\Domain\Intelligence\Ai\Agent\Models\TeamQuestion;
use App\Domain\Workspaces\Models\User;
use RuntimeException;

/**
 * La pregunta del agente ya no espera respuesta (0.87.0): alguien contestó primero, venció el plazo, una persona tomó el chat o se
 * cerró. Con qué pasó en palabras, y la respuesta que ganó si la hay: quien llegó tarde no pierde lo que escribió.
 */
final class TeamQuestionConflict extends RuntimeException
{
    public readonly ?string $answer;

    public function __construct(public readonly TeamQuestion $question)
    {
        $who = $question->answered_by !== null ? User::query()->whereKey($question->answered_by)->value('name') : null;
        $this->answer = $question->status === 'answered' ? $question->answer : null;
        parent::__construct(match (true) {
            $question->status === 'answered' && is_string($who) => __(':name ya contestó: «:answer».', ['name' => $who, 'answer' => (string) $question->answer]),
            $question->status === 'answered' => __('Alguien ya contestó: «:answer».', ['answer' => (string) $question->answer]),
            $question->status === 'expired' => __('Nadie contestó a tiempo y el chat pasó a una persona. Escríbele tú la respuesta.'),
            $question->status === 'taken' => __('Alguien del equipo ya se encargó del chat. Si falta decírselo, escríbeselo tú.'),
            default => __('La IA ya no espera esta respuesta: el chat se cerró o la apagaron ahí.'),
        });
    }
}
