<?php

declare(strict_types=1);

namespace App\Domain\Intelligence\Ai\Support;

use Anthropic\Beta\BetaOrganizationNotEnrolledInBetaException;
use Anthropic\Core\Exceptions\APIConnectionException;
use Anthropic\Core\Exceptions\APIException;
use Anthropic\Core\Exceptions\APIStatusException;
use Anthropic\Core\Exceptions\APITimeoutException;
use Anthropic\Core\Exceptions\AuthenticationException;
use Anthropic\Core\Exceptions\BadRequestException;
use Anthropic\Core\Exceptions\InternalServerException;
use Anthropic\Core\Exceptions\NotFoundException;
use Anthropic\Core\Exceptions\OverloadedException;
use Anthropic\Core\Exceptions\PaymentRequiredException;
use Anthropic\Core\Exceptions\PermissionDeniedException;
use Anthropic\Core\Exceptions\RateLimitException;
use Anthropic\Core\Exceptions\ServiceUnavailableException;

/**
 * Lo que dijo Anthropic cuando una llamada falló, en una clave estable y en palabras (lote 0.5.1). Lo usan «Probar la
 * IA» (`AiConnectionTest`), el gateway (`AiUnavailable::$code` y `$detail`) y lo que se le muestra a la persona: el
 * chat de prueba del agente, «Pregúntale a la IA» y la revisión de la instalación.
 *
 * Claves: `auth` (la clave no sirve), `billing` (sin saldo), `permission`, `model` (el modelo no está para esa
 * cuenta), `schema` (el proveedor no aceptó las herramientas o el esquema de la respuesta), `beta` (la cuenta no
 * tiene una función beta que se pidió), `bad_request` (otra petición rechazada), `rate_limit`, `overloaded`,
 * `timeout`, `network` y `other`. El detalle técnico nunca lleva la clave ni datos de contactos: el código HTTP, el
 * código de error de Anthropic y su mensaje, recortado.
 */
final class AiProviderError
{
    public const CODES = ['auth', 'billing', 'permission', 'model', 'schema', 'beta', 'bad_request', 'rate_limit', 'overloaded', 'timeout', 'network', 'other'];

    /** Palabras de un 400 que hablan de las herramientas o del esquema (strict, salida estructurada). */
    private const SCHEMA_HINTS = ['schema', 'strict', 'grammar', 'too complex', 'input_schema', 'tools.', 'tool_choice', 'additionalproperties', 'output_config'];

    /**
     * El motivo en una palabra y lo que suele arreglarlo.
     *
     * @return array{0: string, 1: string}
     */
    public static function explain(APIException $e, string $model): array
    {
        $code = self::code($e);

        return [$code, self::message($code, $model, $e instanceof APIStatusException ? $e->status : null)];
    }

    public static function code(APIException $e): string
    {
        $body = mb_strtolower(self::apiMessage($e).' '.($e instanceof APIStatusException ? (string) $e->getErrorCode() : ''));

        return match (true) {
            $e instanceof AuthenticationException => 'auth',
            $e instanceof PaymentRequiredException,
            $e instanceof BadRequestException && (str_contains($body, 'credit balance') || str_contains($body, 'billing')) => 'billing',
            $e instanceof PermissionDeniedException => 'permission',
            $e instanceof BetaOrganizationNotEnrolledInBetaException,
            $e instanceof BadRequestException && str_contains($body, 'beta') => 'beta',
            $e instanceof BadRequestException && self::mentions($body, self::SCHEMA_HINTS) => 'schema',
            $e instanceof NotFoundException,
            $e instanceof BadRequestException && str_contains($body, 'model') => 'model',
            $e instanceof BadRequestException => 'bad_request',
            $e instanceof RateLimitException => 'rate_limit',
            $e instanceof OverloadedException, $e instanceof ServiceUnavailableException, $e instanceof InternalServerException => 'overloaded',
            $e instanceof APITimeoutException, self::timedOut($e) => 'timeout',
            $e instanceof APIConnectionException => 'network',
            default => 'other',
        };
    }

    /** Lo que pasó y qué hacer, para el administrador de la plataforma. */
    public static function message(string $code, string $model, ?int $status = null): string
    {
        return self::text(match ($code) {
            'auth' => __('Anthropic no reconoce la clave. Créala otra vez en console.anthropic.com → Settings → API keys, pégala y guarda.'),
            'billing' => __('La cuenta de Anthropic no tiene saldo. Compra créditos en console.anthropic.com → Settings → Billing y prueba otra vez.'),
            'permission' => __('La clave no tiene permiso para usar :model. Revisa el espacio de trabajo y los límites de la clave en console.anthropic.com.', ['model' => $model]),
            'model' => __('El modelo :model no está disponible para esta cuenta. Elige otro modelo o pide acceso en console.anthropic.com.', ['model' => $model]),
            'schema' => __('Anthropic no aceptó las herramientas o el formato de la respuesta (:model). La plataforma lo vuelve a intentar sin el modo estricto; si sigue, revisa el detalle técnico.', ['model' => $model]),
            'beta' => __('La cuenta de Anthropic no tiene una función beta que se pidió (el respaldo del servidor). La plataforma sigue sin ella.'),
            'bad_request' => __('Anthropic rechazó la petición (:model). Revisa el detalle técnico.', ['model' => $model]),
            'rate_limit' => __('Anthropic recibió demasiadas peticiones de esta cuenta o llegó a su límite de gasto. Espera un minuto o sube el límite en console.anthropic.com.'),
            'overloaded' => __('Anthropic está saturado o con fallas ahora. Prueba en unos minutos; mientras tanto, todo sigue con plantillas sin IA.'),
            'timeout' => __('Anthropic tardó demasiado en responder. Prueba otra vez en un momento.'),
            'network' => __('No se pudo conectar con Anthropic (api.anthropic.com). Revisa la red del servidor o el cortafuegos.'),
            default => $status !== null ? __('Anthropic rechazó la petición (código :status).', ['status' => (string) $status]) : __('No se pudo hablar con la IA.'),
        });
    }

    /**
     * El detalle técnico, corto y sin la clave: «400 · invalid_request_error · Schema is too complex…».
     */
    public static function detail(APIException $e): string
    {
        $parts = [];
        if ($e instanceof APIStatusException) {
            $parts[] = (string) $e->status;
            $parts[] = (string) ($e->getErrorCode() ?? $e->getType() ?? '');
        } else {
            $parts[] = class_basename($e);
        }
        $parts[] = self::apiMessage($e);
        $text = implode(' · ', array_filter(array_map('trim', $parts), fn (string $p) => $p !== ''));

        return self::scrub($text);
    }

    /**
     * Si vale la pena repetir la llamada sin lo opcional (herramientas `strict` y respaldo del servidor): solo un 400
     * que no es de la clave, del saldo ni del modelo.
     */
    public static function relaxable(string $code): bool
    {
        return in_array($code, ['schema', 'beta', 'bad_request'], true);
    }

    /** Quita la clave (si algún error la repite), correos y teléfonos, y recorta. */
    public static function scrub(string $text): string
    {
        $key = (string) config('igr-ai.api_key');
        if (strlen($key) >= 8) {
            $text = str_replace($key, '***', $text);
        }
        $text = (string) preg_replace('/sk-ant-[A-Za-z0-9_\-]+/', 'sk-ant-***', $text);
        // Las claves de los negocios (0.70.0): OpenAI y OpenRouter (sk-…) y Google (AIza…).
        $text = (string) preg_replace('/\bsk-(?!ant-\*)[A-Za-z0-9_\-]{12,}/', 'sk-***', $text);
        $text = (string) preg_replace('/\bAIza[0-9A-Za-z_\-]{20,}/', 'AIza***', $text);
        $text = (string) preg_replace('/[^\s@]+@[^\s@]+\.[a-z]{2,}/i', '[correo]', $text);
        $text = (string) preg_replace('/\+?\d[\d\s\-]{8,}\d/', '[número]', $text);

        return mb_substr(trim((string) preg_replace('/\s+/', ' ', $text)), 0, 400);
    }

    private static function apiMessage(APIException $e): string
    {
        if ($e instanceof APIStatusException) {
            return (string) ($e->getAPIMessage() ?? '');
        }

        return (string) strtok($e->getMessage(), "\n");
    }

    /** El SDK entrega el corte por tiempo del cliente HTTP como una falla de conexión: el motivo va en la excepción de adentro. */
    private static function timedOut(APIException $e): bool
    {
        $previous = $e instanceof APIConnectionException ? $e->getPrevious() : null;

        return $previous !== null && str_contains(mb_strtolower($previous->getMessage()), 'timed out');
    }

    /** @param list<string> $needles */
    private static function mentions(string $haystack, array $needles): bool
    {
        foreach ($needles as $needle) {
            if (str_contains($haystack, $needle)) {
                return true;
            }
        }

        return false;
    }

    private static function text(mixed $value): string
    {
        return is_string($value) ? $value : '';
    }
}
