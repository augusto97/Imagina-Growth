<?php

declare(strict_types=1);

namespace App\Domain\Intelligence\Ai\Support;

use App\Domain\Intelligence\Ai\Keys\Support\AiKeyMessages;

/**
 * Por qué la IA no respondió, dicho a quien lo ve (lote 0.5.1): el chat de prueba del agente y «Pregúntale a la IA».
 * El administrador de la plataforma ve lo que contestó Anthropic y cómo arreglarlo (la clave, el saldo, el modelo) con
 * el detalle técnico; el equipo de un cliente ve que es de la plataforma y no de su configuración, sin detalles de la
 * cuenta de Anthropic.
 *
 * Con la clave propia del negocio (0.70.0) la cuenta es suya: ve lo que contestó su proveedor, con el detalle (sin la
 * clave), y se arregla en Ajustes → IA (`fix = own_ai`).
 */
final class AiFailureMessage
{
    /** Lo que es de la cuenta de Anthropic o de la plataforma: volver a intentar no lo arregla. */
    private const PLATFORM_SIDE = ['auth', 'billing', 'permission', 'model', 'schema', 'beta', 'bad_request'];

    /** Las claves que se arreglan en Plataforma → Ajustes → IA. */
    private const FIX_IN_SETTINGS = ['disabled', 'auth', 'billing', 'permission', 'model'];

    /**
     * @return array{reason: string, code: string|null, message: string, detail: string|null, fix: 'platform_ai'|'plan'|'own_ai'|null}
     */
    public static function for(string $reason, ?string $code, ?string $detail, string $feature, bool $platformAdmin, ?string $workspaceId = null): array
    {
        // A quien administra la plataforma, si lo que falta es la clave de la plataforma, se le lleva a ponerla (0.81.0).
        $platformFix = $platformAdmin && $reason === 'disabled' && AiAccess::platformMissingKey();
        $own = $workspaceId !== null && ! $platformFix ? self::own($reason, $code, $detail, $feature, $workspaceId) : null;
        if ($own !== null) {
            return $own;
        }
        $model = AiModels::resolve($feature)['model'];
        $message = match (true) {
            $reason === 'budget' => __('Este mes ya se usó todo el cupo de IA de tu plan. Vuelve el mes que viene o mejora tu plan.'),
            $reason === 'refusal' => __('El modelo no quiso responder ese mensaje por sus reglas de seguridad. Prueba con otro.'),
            $reason === 'invalid' => __('La IA respondió algo que no se pudo leer. Vuelve a intentarlo.'),
            $reason === 'busy' => PanelAi::busy(),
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

    /**
     * Lo que se le dice al negocio cuando la función va (o debería ir) por su propia clave.
     *
     * @return array{reason: string, code: string|null, message: string, detail: string|null, fix: 'own_ai'}|null
     */
    private static function own(string $reason, ?string $code, ?string $detail, string $feature, string $workspaceId): ?array
    {
        if ($reason === 'own_budget') {
            return ['reason' => $reason, 'code' => null, 'message' => (string) __('Se llegó al tope de este mes de tu clave de IA. Súbelo en Ajustes → IA o espera al 1 del mes.'),
                'detail' => null, 'fix' => 'own_ai'];
        }
        $router = app(AiRouter::class);
        if ($reason === 'disabled') {
            $missing = AiAccess::enabled() ? $router->missing($workspaceId, $feature) : 'disabled';
            $message = match ($missing) {
                'own_key' => __('La plataforma no incluye IA: conecta tu propia clave de IA en Ajustes → IA.'),
                'own_models' => __('Falta elegir qué modelo de tu clave usa la IA: hazlo en Ajustes → IA.'),
                default => null,
            };

            return is_string($message)
                ? ['reason' => $missing, 'code' => null, 'message' => $message, 'detail' => null, 'fix' => 'own_ai']
                : null;
        }
        $route = $router->route($workspaceId, $feature);
        if ($route === null || ! $route->own || $reason !== 'provider' || $code === null || $code === 'other') {
            return null;
        }

        return [
            'reason' => $reason, 'code' => $code, 'message' => AiKeyMessages::for($route->provider, $code, $route->model),
            'detail' => $detail !== null ? AiProviderError::scrub($detail) : null, 'fix' => 'own_ai',
        ];
    }
}
