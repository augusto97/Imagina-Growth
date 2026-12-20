<?php

declare(strict_types=1);

namespace App\Domain\Intelligence\Ai\Keys\Support;

use App\Domain\Intelligence\Ai\Support\AiModels;

/**
 * Qué modelo usa cada cosa en un negocio con su propia clave (0.70.0, Ajustes → IA): en `workspaces.settings.ai.models`,
 * el modelo del grupo «principal» y del «rápido» (`main`, `fast`) y, si quiere, el de una función concreta (`features`),
 * que manda sobre su grupo. Cada elección es `{provider, model, effort}`; `provider = platform` es «la incluida» (los
 * modelos que puso la plataforma). Sin elección, rige lo de la plataforma (`Support\AiRouter`).
 */
final class AiRouting
{
    public const PLATFORM = 'platform';

    public const SETTING = 'ai.models';

    public const MODEL_PATTERN = '/^[A-Za-z0-9._:\/@+\-]{1,120}$/';

    /**
     * Lo guardado, ya limpio.
     *
     * @param  array<string, mixed>|null  $settings  `workspaces.settings`
     * @return array{main: array{provider: string, model: string, effort: string|null}|null, fast: array{provider: string, model: string, effort: string|null}|null, features: array<string, array{provider: string, model: string, effort: string|null}>}
     */
    public static function read(?array $settings): array
    {
        $raw = data_get($settings ?? [], self::SETTING);
        $raw = is_array($raw) ? $raw : [];
        $features = [];
        $known = AiModels::features();
        foreach ((array) ($raw['features'] ?? []) as $feature => $choice) {
            $clean = self::clean($choice);
            if (is_string($feature) && isset($known[$feature]) && $clean !== null) {
                $features[$feature] = $clean;
            }
        }

        return ['main' => self::clean($raw['main'] ?? null), 'fast' => self::clean($raw['fast'] ?? null), 'features' => $features];
    }

    /**
     * La elección que rige para una función: la suya o la de su grupo; null = la de la plataforma.
     *
     * @param  array{main: array{provider: string, model: string, effort: string|null}|null, fast: array{provider: string, model: string, effort: string|null}|null, features: array<string, array{provider: string, model: string, effort: string|null}>}  $choices
     * @return array{provider: string, model: string, effort: string|null}|null
     */
    public static function choiceFor(array $choices, string $feature, string $tier): ?array
    {
        return $choices['features'][$feature] ?? ($tier === 'fast' ? $choices['fast'] : $choices['main']);
    }

    /**
     * Una elección limpia o null si no sirve.
     *
     * @return array{provider: string, model: string, effort: string|null}|null
     */
    public static function clean(mixed $choice): ?array
    {
        if (! is_array($choice)) {
            return null;
        }
        $provider = is_string($choice['provider'] ?? null) ? $choice['provider'] : '';
        if ($provider === self::PLATFORM) {
            return ['provider' => self::PLATFORM, 'model' => '', 'effort' => null];
        }
        $model = is_string($choice['model'] ?? null) ? trim($choice['model']) : '';
        if (! AiProviders::valid($provider) || preg_match(self::MODEL_PATTERN, $model) !== 1) {
            return null;
        }
        $effort = is_string($choice['effort'] ?? null) && in_array($choice['effort'], AiModels::EFFORTS, true) ? $choice['effort'] : null;
        if ($effort !== null && ! in_array($effort, AiProviders::efforts($provider, $model), true)) {
            $effort = null;
        }

        return ['provider' => $provider, 'model' => $model, 'effort' => $effort];
    }
}
