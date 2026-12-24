<?php

declare(strict_types=1);

namespace App\Domain\Intelligence\Ai\Agent\Support;

use App\Domain\Intelligence\Ai\Agent\Models\TeamQuestion;
use App\Domain\Workspaces\Models\User;
use RuntimeException;

/**
 * La pregunta del agente ya no espera respuesta (0.87.0): alguien contestó primero, venció el plazo, una persona tomó el chat o se
 * cerró. Con qué pasó en palabras, y la respuesta que ganó si la hay: quien llegó tarde no pierde lo que escribió. De lo que pidió
 * permiso para hacer (0.90.0) dice, sobre todo, si se hizo o no.
 */
final class TeamQuestionConflict extends RuntimeException
{
    public readonly ?string $answer;

    public function __construct(public readonly TeamQuestion $question)
    {
        $who = $question->answered_by !== null ? User::query()->whereKey($question->answered_by)->value('name') : null;
        $this->answer = $question->status === 'answered' ? $question->answer : null;
        parent::__construct($question->isApproval() ? self::decided($question, is_string($who) ? $who : null) : match (true) {
            $question->status === 'answered' && is_string($who) => __(':name ya contestó: «:answer».', ['name' => $who, 'answer' => (string) $question->answer]),
            $question->status === 'answered' => __('Alguien ya contestó: «:answer».', ['answer' => (string) $question->answer]),
            $question->status === 'expired' => __('Nadie contestó a tiempo y el chat pasó a una persona. Escríbele tú la respuesta.'),
            $question->status === 'taken' => __('Alguien del equipo ya se encargó del chat. Si falta decírselo, escríbeselo tú.'),
            default => __('La IA ya no espera esta respuesta: el chat se cerró o la apagaron ahí.'),
        });
    }

    private static function decided(TeamQuestion $q, ?string $who): string
    {
        $who ??= __('Alguien del equipo');
        $why = trim((string) ($q->proposal['why'] ?? ''));

        return match (true) {
            $q->status === 'answered' && $q->decision() === 'denied' => $why !== '' ? __(':name ya dijo que no: «:why».', ['name' => $who, 'why' => $why]) : __(':name ya dijo que no.', ['name' => $who]),
            $q->outcome === 'doing' => __(':name ya lo autorizó y se está haciendo.', ['name' => $who]),
            $q->status === 'answered' && ($q->proposal['unsure'] ?? false) === true => __(':name ya lo autorizó y no supimos si quedó hecho: hay que revisarlo antes de repetirlo.', ['name' => $who]),
            $q->status === 'answered' => __(':name ya lo autorizó y quedó hecho.', ['name' => $who]),
            $q->status === 'expired' => __('Nadie respondió a tiempo y el chat pasó a una persona. No se hizo nada.'),
            $q->status === 'taken' => __('Alguien del equipo ya se encargó del chat y no se hizo nada. Si hace falta, hazlo tú.'),
            default => __('Ya no hace falta: el chat se cerró, apagaron la IA ahí o el cliente cambió de idea. No se hizo nada.'),
        };
    }
}
