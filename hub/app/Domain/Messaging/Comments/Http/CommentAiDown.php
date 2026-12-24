<?php

declare(strict_types=1);

namespace App\Domain\Messaging\Comments\Http;

use App\Domain\Intelligence\Ai\Copilot\Http\CopilotController;
use App\Domain\Intelligence\Ai\Exceptions\AiUnavailable;
use Illuminate\Http\JsonResponse;

/**
 * Lo que se responde cuando la IA no está para un borrador o para «Pruébala» (0.86.0): 503 con el motivo en palabras y su
 * código (`reason`), los mismos avisos del resto del panel. Antes el borrador mostraba el código tal cual («budget»).
 */
final class CommentAiDown
{
    /** Falta encenderla o pagarla: esperar no lo arregla. */
    private const OFF = ['disabled', 'own_key', 'own_models', 'own_error', 'plan'];

    public static function response(AiUnavailable $e): JsonResponse
    {
        $message = in_array($e->reason, self::OFF, true) ? __('La IA no está activa en este negocio. Mientras tanto, responde tu equipo.') : CopilotController::unavailableMessage($e);

        return response()->json(['message' => $message, 'reason' => $e->reason], 503);
    }
}
