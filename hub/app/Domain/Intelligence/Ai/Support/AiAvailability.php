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
 * - `own_key` (0.70.0): la plataforma no incluye IA (o le falta su clave, 0.81.0) y el negocio no conectó la suya (se
 *   arregla en Ajustes → IA).
 * - `own_models` (0.70.0): conectó una clave, pero falta elegir qué modelo usa esa función (Ajustes → IA).
 * - `own_error` (0.77.0): la clave del negocio dejó de servir (sin saldo, revocada, sin permiso o sin el modelo que usa el
 *   agente; Ajustes → IA). No impide intentarlo: es como se sabe que volvió (`blocked`).
 * - `own_budget` (0.78.0): se llegó al tope mensual que el propio negocio le puso a su clave (Ajustes → IA).
 * - `plan`: el plan no incluye IA (tope del mes en 0, o sin el módulo).
 * - `budget`: ya se usó el cupo de IA del mes (solo lo que paga la plataforma).
 *
 * `null` = disponible. La misma regla de `AiGateway::available` y de `AiRouter`.
 */
final class AiAvailability
{
    public const REASONS = ['disabled', 'own_key', 'own_models', 'own_error', 'own_budget', 'plan', 'budget'];

    /** Lo que guarda `RequestMemo` en una petición de lectura; `AiMeter::record` lo olvida al gastar. */
    public const MEMO_BUCKET = 'ai.availability';

    public function __construct(
        private readonly AiGateway $ai,
        private readonly AiMeter $meter,
        private readonly AiRouter $router,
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

    /** Sin con qué llamar a la IA: con la clave del negocio en problemas se intenta igual, por si ya se arregló (0.77.0). */
    public function blocked(string $workspaceId): bool
    {
        return ! in_array($this->reason($workspaceId), [null, 'own_error'], true);
    }

    private function live(string $workspaceId): ?string
    {
        $available = $this->ai->available($workspaceId);
        $route = $this->router->route($workspaceId);
        if (! $available && $route === null) {
            return $this->router->missing($workspaceId);
        }
        if (! $this->meter->planAllows($workspaceId)) {
            return 'plan';
        }
        // Con la clave del negocio no hay cupo de la plataforma que revisar.
        if ($route !== null && $route->own) {
            return match (true) {
                ! $this->meter->withinOwnBudget($workspaceId) => 'own_budget',
                ! $available => 'disabled',
                $this->router->failing($workspaceId, $route) => 'own_error',
                default => null,
            };
        }
        // El tope se revisa aparte (como antes en el Inicio): el plan sin IA o el cupo del mes usado.
        if (! $this->meter->withinBudget($workspaceId)) {
            return $this->meter->budget($workspaceId) <= 0 ? 'plan' : 'budget';
        }

        return $available ? null : 'disabled';
    }
}
