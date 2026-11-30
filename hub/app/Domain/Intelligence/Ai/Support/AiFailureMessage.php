<?php

declare(strict_types=1);

namespace App\Domain\Intelligence\Ai\Support;

/**
 * Por qué la IA no respondió, dicho a quien lo ve (lote 0.5.1): el chat de prueba del agente y «Pregúntale a la IA».
 * El administrador de la plataforma ve lo que contestó Anthropic y cómo arreglarlo (la clave, el saldo, el modelo) con
 * el detalle técnico; el equipo de un cliente ve que es de la plataforma y no de su configuración, sin detalles de la
 * cuenta de Anthropic.
 */
final class AiFailureMessage
{
    /** Lo que es de la cuenta de Anthropic o de la plataforma: volver a intentar no lo arregla. */
    private const PLATFORM_SIDE = ['auth', 'billing', 'permission', 'model', 'schema', 'beta', 'bad_request'];

    /** Las claves que se arreglan en Plataforma → Ajustes → IA. */
    private const FIX_IN_SETTINGS = ['disabled', 'auth', 'billing', 'permission', 'model'];

    /**
     * @return array{reason: string, code: string|null, message: string, detail: string|null, fix: 'platform_ai'|'plan'|null}
     */
    public static function for(string $reason, ?string $code, ?string $detail, string $feature, bool $platformAdmin): array
    {
        $model = AiModels::resolve($feature)['model'];
        $message = match (true) {
            $reason === 'budget' => __('Este mes ya se usó todo el cupo de IA de tu plan. Vuelve el mes que viene o mejora tu plan.'),
            $reason === 'refusal' => __('El modelo no quiso responder ese mensaje por sus reglas de seguridad. Prueba con otro.'),
            $reason === 'invalid' => __('La IA respondió algo que no se pudo leer. Vuelve a intentarlo.'),
            $reason === 'disabled' && $platformAdmin => __('La IA de la plataforma está apagada o no tiene la clave de Anthropic. Configúrala en Plataforma → Ajustes → IA.'),
            $reason === 'disabled' => __('La IA de la plataforma está apagada. Avísale al administrador de la plataforma.'),
            $platformAdmin && $code !== null && $code !== 'other' => AiProviderError::message($code, $model),
            in_array($code, self::PLATFORM_SIDE, true) => __('La IA no respondió por un problema de la plataforma, no de tu configuración. Ya quedó registrado; si sigue, avísale al administrador de la plataforma.'),
            // Ocupada, sin red o sin saber por qué: se puede volver a intentar.
            default => __('La IA no respondió esta vez (puede estar ocupada o sin conexión). Inténtalo de nuevo en un momento.'),
        };
        $fix = match (true) {
            $reason === 'budget' => 'plan',
            $platformAdmin && ($reason === 'disabled' || in_array($code, self::FIX_IN_SETTINGS, true)) => 'platform_ai',
            default => null,
        };

        return [
            'reason' => $reason, 'code' => $code, 'message' => is_string($message) ? $message : '',
            'detail' => $platformAdmin ? $detail : null, 'fix' => $fix,
        ];
    }
}
