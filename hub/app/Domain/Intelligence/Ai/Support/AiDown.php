<?php

declare(strict_types=1);

namespace App\Domain\Intelligence\Ai\Support;

use App\Domain\Intelligence\Ai\Copilot\Http\CopilotController;
use App\Domain\Intelligence\Ai\Exceptions\AiUnavailable;
use Illuminate\Http\JsonResponse;

/**
 * Lo que se responde cuando la IA no está para algo que pidió una persona (0.86.0): 503 con el motivo en palabras y su código
 * (`reason`), los mismos avisos del resto del panel. Antes los borradores de comentarios, reseñas y preguntas mostraban el
 * código tal cual («budget»).
 */
final class AiDown
{
    /** Falta encenderla o pagarla: esperar no lo arregla. */
    private const OFF = ['disabled', 'own_key', 'own_models', 'own_error', 'plan'];

    /** @param string $meanwhile qué se hace sin la IA («Escríbela a mano.») */
    public static function response(AiUnavailable $e, string $meanwhile): JsonResponse
    {
        $message = in_array($e->reason, self::OFF, true) ? __('La IA no está activa en este negocio.').' '.$meanwhile : CopilotController::unavailableMessage($e);

        return response()->json(['message' => $message, 'reason' => $e->reason], 503);
    }
}
