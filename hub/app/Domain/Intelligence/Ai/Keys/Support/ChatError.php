<?php

declare(strict_types=1);

namespace App\Domain\Intelligence\Ai\Keys\Support;

use App\Domain\Intelligence\Ai\Support\AiProviderError;

/**
 * Lo que contestó OpenAI, Google Gemini u OpenRouter cuando una llamada con la clave del negocio falló (0.70.0), en las
 * mismas claves que `AiProviderError` (auth, billing, permission, model, schema, bad_request, rate_limit, overloaded,
 * timeout, network, other) y con el detalle corto y sin la clave.
 */
final class ChatError
{
    /** Palabras de un 400 que hablan de las herramientas, del esquema o del esfuerzo (se reintenta sin eso). */
    private const SCHEMA_HINTS = ['schema', 'strict', 'response_format', 'json_schema', 'tools', 'tool_choice', 'function', 'reasoning', 'additionalproperties', 'unsupported parameter', 'unrecognized request argument'];

    public static function code(int $status, string $body): string
    {
        $text = mb_strtolower($body);

        return match (true) {
            $status === 401 => 'auth',
            $status === 402, str_contains($text, 'insufficient_quota'), str_contains($text, 'billing'), str_contains($text, 'credits') && $status >= 400 && $status < 500 => 'billing',
            $status === 403 => 'permission',
            $status === 404 => 'model',
            $status === 400 && self::mentions($text, self::SCHEMA_HINTS) => 'schema',
            $status === 400 && str_contains($text, 'model') => 'model',
            $status === 400, $status === 422 => 'bad_request',
            $status === 429 => 'rate_limit',
            $status === 408 => 'timeout',
            $status >= 500 => 'overloaded',
            default => 'other',
        };
    }

    /** «400 · invalid_request_error · …», sin la clave, correos ni teléfonos. */
    public static function detail(int $status, string $body, string $key): string
    {
        $decoded = json_decode($body, true);
        $error = is_array($decoded) ? ($decoded['error'] ?? $decoded) : null;
        $message = is_array($error) ? (string) ($error['message'] ?? '') : (is_string($error) ? $error : mb_substr($body, 0, 300));
        $type = is_array($error) ? (string) ($error['type'] ?? $error['status'] ?? $error['code'] ?? '') : '';
        $text = implode(' · ', array_filter([(string) $status, $type, $message], fn (string $p) => trim($p) !== ''));
        if (strlen($key) >= 8) {
            $text = str_replace($key, '***', $text);
        }

        return AiProviderError::scrub($text);
    }

    /** @param list<string> $words */
    private static function mentions(string $text, array $words): bool
    {
        foreach ($words as $word) {
            if (str_contains($text, $word)) {
                return true;
            }
        }

        return false;
    }
}
