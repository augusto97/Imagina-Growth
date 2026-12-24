<?php

declare(strict_types=1);

namespace App\Domain\Intelligence\Ai\Agent\Tools;

use App\Domain\Intelligence\Ai\Agent\Models\TeamQuestion;
use App\Domain\Intelligence\Ai\Agent\Support\AgentRun;
use App\Domain\Intelligence\Ai\Agent\Support\TeamQuestions;
use App\Domain\Intelligence\Ai\Data\AiTool;
use App\Domain\Intelligence\Ai\Support\PiiScrubber;

/**
 * `ask_team(question, about, options, reusable)` (0.87.0, docs/diseno/agente-pregunta-equipo.md §2): el agente le pregunta al equipo
 * lo que no sabe y sigue atendiendo. Aquí solo queda el borrador en `AgentRun::$teamAsks`: la pregunta sale con la respuesta del
 * turno (`AskTeam`), así una respuesta que no se llega a enviar no deja una pregunta suelta. Sin a quién preguntarle, con dos sin
 * contestar o cinco en el día, el chat pasa a una persona.
 *
 * Solo está con «Le pregunta a tu equipo y sigue atendiendo». En una sugerencia y en «Pruébalo» no se le pregunta a nadie.
 */
final class TeamQuestionTools
{
    public const NAME = 'ask_team';

    /** @return list<AiTool> */
    public function for(AgentRun $run): array
    {
        if ($run->asksTeam === null) {
            return [];
        }

        return [new AiTool(self::NAME,
            'Le pregunta al equipo del negocio un dato que no está en la ficha, la biblioteca, el catálogo ni tus demás herramientas, sin soltar el chat: tú sigues atendiendo y, cuando contesten, vuelves con la respuesta. '
            .'Úsala solo después de buscar. Una pregunta por dato, escrita para que se conteste en una línea.',
            ['type' => 'object', 'properties' => (object) [
                'question' => ['type' => 'string', 'description' => 'La pregunta para el equipo, completa y en una línea, como se la harías a un compañero que no ha leído el chat (p. ej. «¿Se puede pagar la mitad hoy y la mitad al recibir?»). Sin nombre, teléfono, correo ni dirección de la persona.'],
                'about' => ['type' => ['string', 'null'], 'description' => 'Qué necesita la persona, en una frase, si ayuda a contestar. Sin sus datos personales. null si la pregunta se entiende sola.'],
                'options' => ['type' => ['array', 'null'], 'items' => ['type' => 'string'], 'description' => 'Hasta tres respuestas cortas posibles, para que contesten con un toque (p. ej. «Sí», «No por ahora»). null si no se pueden adivinar.'],
                'reusable' => ['type' => 'boolean', 'description' => 'true si la respuesta le sirve a otro cliente otro día (una política, un servicio, una forma de pago); false si solo vale para esta persona o por hoy (si queda algo, un pedido, un turno).'],
            ], 'required' => ['question', 'about', 'options', 'reusable'], 'additionalProperties' => false],
            fn (array $in): array => self::ask($run, $in))];
    }

    /**
     * @param  array<string, mixed>  $in
     * @return array<string, mixed>
     */
    private static function ask(AgentRun $run, array $in): array
    {
        $question = self::line($in['question'] ?? null, TeamQuestion::QUESTION_MAX);
        if ($question === '') {
            return ['asked' => false, 'note' => 'Falta la pregunta: escríbela completa, en una línea.'];
        }
        foreach ($run->teamQuestions as $q) {
            if (! TeamQuestions::same($q->question, $question)) {
                continue;
            }
            if ($q->status === 'pending') {
                return ['asked' => true, 'already' => true] + self::next($run, 'Eso ya se lo preguntaste al equipo y todavía no contestan. Dile a la persona que sigues esperando la respuesta');
            }
            if (TeamQuestions::fresh($q)) {
                return ['asked' => false, 'answered' => true, 'answer' => (string) $q->answer, 'next' => 'El equipo ya contestó eso: díselo a la persona con tus palabras, sin agregarle nada ni decir que lo vas a confirmar.'];
            }
        }
        foreach ($run->teamAsks as $ask) {
            if (TeamQuestions::same($ask['question'], $question)) {
                return ['asked' => true, 'already' => true] + self::next($run);
            }
        }
        if ($run->handoffReason !== null) {
            return ['asked' => false, 'note' => 'La conversación ya pasa a una persona del equipo: ella le contesta eso.'];
        }
        $options = array_values(array_unique(array_filter(array_map(fn (mixed $o) => self::line($o, TeamQuestion::OPTION_MAX), is_array($in['options'] ?? null) ? $in['options'] : []), fn (string $o) => $o !== '')));
        $about = self::line($in['about'] ?? null, TeamQuestion::CONTEXT_MAX);
        $ask = ['question' => $question, 'context' => $about !== '' ? $about : null, 'options' => array_slice($options, 0, TeamQuestion::OPTIONS_MAX), 'reusable' => ($in['reusable'] ?? false) === true];
        if ($run->asksTeam === 'live' && ($why = TeamQuestions::blocked($run)) !== null) {
            // Queda en el resumen de quien siga con el chat (`TeamQuestions::forTheTeam`).
            $run->teamAsks[] = $ask;
            [$run->handoffReason, $run->handoffSummary] = ['needs_person', $ask['context']];

            return ['asked' => false, 'handoff' => true, 'next' => ($why === 'nobody' ? 'No hay a quién preguntarle' : 'Ya esperas otras respuestas en este chat').': la conversación pasa a una persona del equipo. '
                .'Dile en una frase que alguien del equipo sigue con eso, sin prometer un tiempo, y no des ese dato.'];
        }
        $run->teamAsks[] = $ask;

        return ['asked' => true] + self::next($run);
    }

    /** @return array<string, string> lo que le dice al cliente mientras espera; la hora la pone el código */
    private static function next(AgentRun $run, string $say = 'Dile a la persona en una frase que lo confirmas con el equipo'): array
    {
        $rest = ' No des ese dato ni lo supongas. Contesta también lo demás que sepas.';
        if ($run->teamBack === null) {
            return ['next' => $say.' y que le cuentas por aquí, sin decir en cuánto tiempo.'.$rest];
        }

        return ['when' => $run->teamBack, 'next' => 'El negocio está cerrado. '.$say.' y que se lo cuentas '.$run->teamBack.', con esa hora tal cual.'.$rest];
    }

    /** En una línea, sin correos ni teléfonos. */
    private static function line(mixed $text, int $max): string
    {
        $text = is_string($text) ? trim((string) preg_replace('/[\x00-\x1F\s]+/u', ' ', (string) PiiScrubber::scrub($text))) : '';

        return mb_strlen($text) > $max ? rtrim(mb_substr($text, 0, $max - 1)).'…' : $text;
    }
}
