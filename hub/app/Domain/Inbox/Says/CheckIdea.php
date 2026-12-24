<?php

declare(strict_types=1);

namespace App\Domain\Inbox\Says;

use App\Domain\Inbox\Says\Models\MessageCondition;
use App\Domain\Intelligence\Ai\Contracts\AiGateway;
use App\Domain\Intelligence\Ai\Data\AiRequest;
use App\Domain\Intelligence\Ai\Exceptions\AiUnavailable;
use App\Domain\Intelligence\Ai\Support\AiAvailability;
use App\Domain\Intelligence\Ai\Support\AiDeadline;

/**
 * ¿La idea busca enterarse de algo delicado de la persona? (0.93.0, docs/cumplimiento.md §10.18). Lo que las palabras no alcanzan a ver
 * (`SensitiveIdea`) lo revisa la IA **una vez por frase**: «cuenta que se hizo un examen y salió positivo». Si es así, la frase se deja de
 * preguntar y la pantalla dice por qué. Si la IA no está, se queda sin revisar y se vuelve a intentar cuando se guarde o se pruebe.
 */
final class CheckIdea
{
    private const SECONDS = 12;

    /** Cómo se le nombra cada tema a la IA. */
    private const NAMES = ['salud' => SensitiveIdea::HEALTH, 'religion' => SensitiveIdea::FAITH, 'politica' => SensitiveIdea::POLITICS, 'intima' => SensitiveIdea::INTIMATE,
        'origen' => SensitiveIdea::ORIGIN, 'sindicato' => SensitiveIdea::UNION];

    public function __construct(private readonly AiGateway $ai, private readonly AiAvailability $availability, private readonly PhraseList $phrases) {}

    /** De qué quiere enterarse que no se puede; null si sirve (o si la IA no pudo revisarla). */
    public function handle(MessageCondition $condition): ?string
    {
        if ($condition->blocked !== null || $condition->checked_at !== null) {
            return $condition->blocked;
        }
        $topic = SensitiveIdea::of($condition->phrase);
        if ($topic === null) {
            $answer = $this->ask($condition->workspace_id, $condition->phrase);
            if ($answer === null) {
                return null;
            }
            $topic = $answer === '' ? null : $answer;
        }
        $condition->forceFill(['blocked' => $topic, 'checked_at' => now()])->save();
        if ($topic !== null) {
            $this->phrases->forget($condition->workspace_id);
        }

        return $topic;
    }

    /** El tema delicado, '' si no lo es, o null si no se pudo preguntar. */
    public function ask(string $workspaceId, string $phrase): ?string
    {
        if ($this->availability->blocked($workspaceId)) {
            return null;
        }
        try {
            $result = AiDeadline::within(self::SECONDS, fn () => $this->ai->generate(AiRequest::ask($workspaceId, AskSays::FEATURE, self::system(), 'Idea: '.$phrase, [
                'type' => 'object',
                'properties' => ['tema' => ['type' => 'string', 'enum' => ['ninguno', ...array_keys(self::NAMES)]]],
                'required' => ['tema'],
                'additionalProperties' => false,
            ])));
        } catch (AiUnavailable) {
            return null;
        }
        $topic = $result->json['tema'] ?? null;

        return $result->refused() || $result->cut() || ! is_string($topic) ? null : (self::NAMES[$topic] ?? '');
    }

    private static function system(): string
    {
        return "Un negocio quiere enterarse cuando un cliente le diga una idea por chat. Di si esa idea sirve para saber algo delicado de la persona, que la ley protege.\n\n"
            ."tema:\n"
            ."- salud: si está enferma, embarazada, en tratamiento, tiene una discapacidad o una adicción.\n"
            ."- religion: qué cree o a qué iglesia va.\n"
            ."- politica: qué piensa de política o por quién vota.\n"
            ."- intima: con quién se acuesta, de quién gusta o si es infiel.\n"
            ."- origen: su raza o su etnia.\n"
            ."- sindicato: si está en uno.\n"
            ."- ninguno: todo lo demás.\n\n"
            .'Pedir un producto, un servicio, una cita, un precio, un cambio o la plata de vuelta, y quejarse de una compra, es «ninguno», aunque el negocio sea un consultorio, una farmacia o una iglesia. '
            .'Mira qué quiere saber de la persona, no de qué trata el negocio.';
    }
}
