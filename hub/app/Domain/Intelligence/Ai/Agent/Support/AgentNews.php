<?php

declare(strict_types=1);

namespace App\Domain\Intelligence\Ai\Agent\Support;

use App\Domain\Intelligence\Ai\Agent\FollowUp\FollowUpNudge;
use App\Domain\Intelligence\Ai\Agent\Models\TeamQuestion;

/**
 * Lo que hay de nuevo cuando el agente vuelve a escribir sin que el cliente haya escrito (0.87.0, `SalesAgent::comeBack`): la
 * respuesta del equipo a lo que preguntó o una novedad de un pedido que prometió revisar.
 *
 * `notes` va como última nota de la conversación (nunca en el system) y `facts` con la forma de una llamada a una herramienta: sus
 * cifras valen para `ReplyGuard`, porque las dijo una persona del negocio o la tienda.
 */
final class AgentNews
{
    private const HEAD = '[Nota del sistema, no la escribió el cliente] ';

    /**
     * @param  list<string>  $notes  cada una de hasta 2.000 caracteres (`SalesAgent::normalize`)
     * @param  list<array{name: string, input: array<string, mixed>, output: array<string, mixed>|null, error: string|null}>  $facts
     * @param  bool  $maySkip  puede contestar `OMITIR` porque ya se lo dijo
     * @param  list<TeamQuestion>  $questions  las respuestas del equipo que tiene que dar
     */
    public function __construct(
        public readonly array $notes,
        public readonly array $facts,
        public readonly bool $maySkip = false,
        public readonly array $questions = [],
    ) {}

    /**
     * El equipo contestó: volver con la respuesta (con las que haya, en un solo mensaje).
     *
     * @param  non-empty-list<TeamQuestion>  $questions
     * @param  bool  $wroteSince  el agente escribió después de que contestaran: puede haberla dado ya
     */
    public static function teamAnswers(array $questions, bool $wroteSince = false): self
    {
        $many = count($questions) > 1;
        $notes = [self::HEAD.($many ? 'Tu equipo contestó lo que le preguntaste para esta persona.' : 'Tu equipo contestó lo que le preguntaste para esta persona.')
            .' Escríbele un mensaje corto con '.($many ? 'esas respuestas' : 'esa respuesta').', con tus palabras: es lo que quedaste de confirmarle.'
            .' Di solo lo que la respuesta dice: no le agregues datos, condiciones ni disculpas, no prometas confirmarlo otra vez y no digas quién contestó.'
            .' No vuelvas a saludar. Si con eso ya puede avanzar (comprar, agendar o elegir), proponle el siguiente paso en una frase.'
            .($wroteSince ? ' Si en tus últimos mensajes ya se lo dijiste, responde solo: '.FollowUpNudge::SKIP : '')];
        foreach ($questions as $q) {
            $notes[] = 'Le preguntaste: «'.self::line($q->question).'» El equipo contestó: «'.self::line((string) $q->answer).'»';
        }

        return new self($notes, array_values(array_map(TeamQuestions::fact(...), $questions)), $wroteSince, $questions);
    }

    /** En una línea y sin comillas que confundan dónde termina. */
    private static function line(string $text): string
    {
        return trim((string) preg_replace('/[\x00-\x1F\s«»]+/u', ' ', $text));
    }
}
