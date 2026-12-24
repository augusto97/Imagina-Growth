<?php

declare(strict_types=1);

namespace App\Domain\Intelligence\Ai\Agent\Data;

use App\Domain\Intelligence\Ai\Agent\Models\AgentQuestion;

/**
 * Un renglón de «Lo que más te frena» (0.89.0, docs/diseno/se-mantiene-solo.md §6). Lo arma `AgentFrictions`; la cifra es la misma en «Cómo va»,
 * «Para hoy», «Te pregunta» y «Ver los chats».
 */
final readonly class FrictionRow
{
    /** Algo que no sabe: se contesta. */
    public const UNKNOWN = 'unknown';

    /** Ya se contestó y sigue pasando: se revisa la respuesta. */
    public const AGAIN = 'again';

    /** Pidieron cita y no había espacio: se abren horarios. */
    public const SLOTS = 'slots';

    /** Una acción del negocio que falla: se revisa ese sistema. */
    public const ACTION = 'action';

    /**
     * @param  string  $id  el público: `aqs_…`, `bs_…` (el servicio) o `aga_…` (la acción)
     * @param  int  $count  chats distintos (personas, si no había espacio)
     * @param  bool  $allPassed  todos pasaron a una persona; si no, en alguno la IA preguntó o dijo que no sabía
     * @param  string|null  $name  el servicio o la acción
     * @param  string|null  $to  dónde se arregla, dentro del negocio
     * @param  string|null  $since  desde cuándo se le enseñó o desde cuándo falla la acción
     */
    public function __construct(
        public string $id,
        public string $kind,
        public int $count,
        public bool $allPassed = false,
        public ?AgentQuestion $question = null,
        public ?string $name = null,
        public ?string $to = null,
        public ?string $since = null,
    ) {}

    /** Lo que preguntan, en palabras de un cliente. */
    public static function label(AgentQuestion $question): string
    {
        return $question->situation() ?: $question->question;
    }
}
