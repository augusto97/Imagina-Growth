<?php

declare(strict_types=1);

namespace App\Domain\Intelligence\Ai\Support;

use App\Domain\Intelligence\Ai\Contracts\AiGateway;
use App\Support\Cache\RequestMemo;

/**
 * Por qué la IA no está disponible en un espacio de trabajo (0.26.1), para decirlo en palabras y con su acción en lugar
 * de mostrar al agente «Responde» sin poder responder:
 *
 * - `disabled`: la IA de la plataforma está apagada o sin la clave (se arregla en Plataforma → Ajustes → IA; al cliente
 *   se le dice que lo pida al administrador de la plataforma, nunca «falta la clave de Anthropic»).
 * - `plan`: el plan no incluye IA (tope del mes en 0).
 * - `budget`: ya se usó el cupo de IA del mes.
 *
 * `null` = disponible. La misma regla de `AiGateway::available`.
 */
final class AiAvailability
{
    public const REASONS = ['disabled', 'plan', 'budget'];

    /** Lo que guarda `RequestMemo` en una petición de lectura; `AiMeter::record` lo olvida al gastar. */
    public const MEMO_BUCKET = 'ai.availability';

    public function __construct(
        private readonly AiGateway $ai,
        private readonly AiMeter $meter,
    ) {}

    /**
     * Lee el estado en vivo (el cupo del mes cambia con cada llamada): dos lecturas seguidas pueden diferir. En una
     * petición de lectura se lee una vez por espacio de trabajo (el Inicio la pide desde varias partes); un gasto de IA
     * dentro de esa petición la olvida (`AiMeter::record`).
     *
     * @phpstan-impure
     */
    public function reason(string $workspaceId): ?string
    {
        return RequestMemo::current()->remember(self::MEMO_BUCKET, $workspaceId, fn (): ?string => $this->live($workspaceId), 8);
    }

    private function live(string $workspaceId): ?string
    {
        $available = $this->ai->available($workspaceId);
        if (! $available && (! (bool) config('igr-ai.enabled') || (string) config('igr-ai.api_key') === '')) {
            return 'disabled';
        }
        // El tope se revisa aparte (como antes en el Inicio): el plan sin IA o el cupo del mes usado.
        if (! $this->meter->withinBudget($workspaceId)) {
            return $this->meter->budget($workspaceId) <= 0 ? 'plan' : 'budget';
        }

        return $available ? null : 'disabled';
    }
}
