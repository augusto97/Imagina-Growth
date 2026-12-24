<?php

declare(strict_types=1);

namespace App\Domain\Cases\Events;

use Illuminate\Foundation\Events\Dispatchable;

/**
 * Algo pasó en un caso (0.91.0): lo lanza `CaseDesk` cuando ya quedó guardado, y un oyente que falla no deshace nada. Es para los avisos al
 * equipo, la franja del chat y la lista abierta. No es el evento del contrato (`CaseEvents`).
 */
final class CaseMoved
{
    use Dispatchable;

    /**
     * @param  string  $caseId  ULID de `support_cases`
     * @param  string  $kind  uno de `SupportCaseEvent::KINDS`; `soon`, `tomorrow` o `late`: el aviso del plazo (`CaseDeadline::STAGES`); `check`: llegó el
     *                        día de volver a mirarlo; `seen`: alguien vio lo que agregó el cliente; `joined`: se unió a un chat
     * @param  string  $actor  team | customer | agent | app
     * @param  string|null  $userId  quien lo hizo, para no avisarle de lo suyo
     * @param  string|null  $eventId  el paso de la historia, si dejó uno
     */
    public function __construct(
        public readonly string $workspaceId,
        public readonly string $caseId,
        public readonly string $kind,
        public readonly string $actor = 'team',
        public readonly ?string $userId = null,
        public readonly ?string $eventId = null,
    ) {}
}
