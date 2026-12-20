<?php

declare(strict_types=1);

namespace App\Domain\Intelligence\Ai\Keys\Support;

use App\Domain\Intelligence\Ai\Support\AiModels;

/**
 * Los proveedores con los que un negocio puede conectar su clave (0.70.0). Anthropic (Claude) va con el SDK oficial y su
 * catálogo de modelos (`igr-ai.catalog`); OpenAI, Google Gemini y OpenRouter, por su API compatible con Chat Completions
 * (`Keys\Support\ChatCompletions`), con los modelos que la clave lista al conectarla.
 */
final class AiProviders
{
    public const ANTHROPIC = 'anthropic';

    public const OPENAI = 'openai';

    public const GEMINI = 'gemini';

    public const OPENROUTER = 'openrouter';

    public const ALL = [self::ANTHROPIC, self::OPENAI, self::GEMINI, self::OPENROUTER];

    /** Los que hablan Chat Completions. */
    public const CHAT = [self::OPENAI, self::GEMINI, self::OPENROUTER];

    /** Esfuerzos que se le pueden pedir a un modelo por Chat Completions (`reasoning_effort`). */
    public const CHAT_EFFORTS = ['low', 'medium', 'high'];

    /** Cuántos modelos de la lista del proveedor se guardan (OpenRouter tiene cientos). */
    public const MAX_MODELS = 400;

    public static function valid(string $provider): bool
    {
        return in_array($provider, self::ALL, true);
    }

    public static function chat(string $provider): bool
    {
        return in_array($provider, self::CHAT, true);
    }

    public static function baseUrl(string $provider): string
    {
        return rtrim((string) config("igr-ai.providers.{$provider}.base_url", ''), '/');
    }

    /** El nombre que ve la persona. */
    public static function label(string $provider): string
    {
        return match ($provider) {
            self::ANTHROPIC => 'Anthropic (Claude)',
            self::OPENAI => 'OpenAI',
            self::GEMINI => 'Google Gemini',
            self::OPENROUTER => 'OpenRouter',
            default => $provider,
        };
    }

    /**
     * Los esfuerzos que admite ese modelo con ese proveedor: los del catálogo en Claude (cualquiera si el modelo no está
     * en el catálogo), y bajo, medio y alto en los demás.
     *
     * @return list<string>
     */
    public static function efforts(string $provider, string $model): array
    {
        if ($provider !== self::ANTHROPIC) {
            return self::CHAT_EFFORTS;
        }

        return AiModels::catalog()[$model]['efforts'] ?? AiModels::EFFORTS;
    }

    /**
     * El modelo es uno que se puede pedir con esa clave (en Claude, cualquiera del catálogo; en los demás, el de su lista).
     *
     * @param  list<string>  $listed
     */
    public static function offers(string $provider, string $model, array $listed): bool
    {
        if ($provider === self::ANTHROPIC) {
            return in_array($model, AiModels::ids(), true) || in_array($model, $listed, true);
        }

        return in_array($model, $listed, true);
    }
}
