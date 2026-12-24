<?php

declare(strict_types=1);

namespace App\Domain\Intelligence\Ai\Agent\Support;

use App\Domain\Intelligence\Ai\Agent\Models\AgentProcedure;

/**
 * Los espacios sin llenar («[precio de la valoración]») de lo que el negocio escribió o recibió de una plantilla (0.89.0,
 * inteligencia.md §6): son datos que nadie ha dicho todavía. Dos barreras para que nunca le lleguen a un cliente:
 *
 * 1. `RULE` va en lo que lee la IA solo cuando algo de eso trae un espacio (`PromptBuilder`, `search_knowledge` y
 *    `open_procedure`). Si el dato está en la conversación, como el nombre de la persona, lo escribe: así «Saluda con: Hola,
 *    [nombre]» sigue funcionando. Si no está, hace lo de cualquier dato que no tiene: preguntárselo al equipo (0.87.0) o decirlo.
 * 2. Una respuesta que trae uno no sale (`ReplyGuard`, `CommentCheck`): se corrige y, si insiste, el chat pasa a una persona.
 */
final class UnfilledBlanks
{
    public const RULE = 'Lo que va entre [corchetes] es un espacio por llenar. Si ese dato está en la conversación (por ejemplo, el nombre de la persona), escríbelo. Si no, el negocio no lo ha escrito todavía: '
        .'es un dato que no tienes. No lo inventes ni copies los corchetes.';

    /**
     * Los espacios de un texto, sin repetir. No cuentan un enlace de Markdown («[carta](https://…)») ni una marca sin palabras
     * («[1]», «[x]»).
     *
     * @return list<string>
     */
    public static function in(string $text): array
    {
        preg_match_all(rtrim(AgentProcedure::PLACEHOLDER, '/u').'(?!\()/u', $text, $m);

        return array_values(array_unique(array_filter($m[0], fn (string $blank): bool => preg_match('/\pL{2}/u', $blank) === 1)));
    }

    /** Lo que se le agrega a un texto para la IA: la regla si alguno de `$texts` trae un espacio, o nada. */
    public static function note(string ...$texts): string
    {
        return self::in(implode("\n", $texts)) !== [] ? ' '.self::RULE : '';
    }
}
