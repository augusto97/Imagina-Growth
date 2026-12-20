<?php

declare(strict_types=1);

namespace App\Domain\Intelligence\Ai\Data;

use SensitiveParameter;

/**
 * Con qué se atiende una función de IA en un espacio de trabajo (0.70.0, `Support\AiRouter`): el proveedor, la clave,
 * el modelo y el esfuerzo. `own` = con la clave del negocio (ese consumo lo paga él y no cuenta para el tope del plan);
 * si no, con la clave y los modelos de la plataforma. La clave nunca se imprime (`__debugInfo`).
 */
final class AiRoute
{
    public const ANTHROPIC = 'anthropic';

    /**
     * @param  'anthropic'|'openai'|'gemini'|'openrouter'  $provider
     * @param  '1h'|null  $cacheTtl
     */
    public function __construct(
        public readonly string $provider,
        public readonly bool $own,
        #[SensitiveParameter] public readonly string $key,
        public readonly string $model,
        public readonly ?string $effort,
        public readonly int $maxTokens,
        public readonly string $tier,
        public readonly ?string $cacheTtl = null,
    ) {}

    public function anthropic(): bool
    {
        return $this->provider === self::ANTHROPIC;
    }

    /** `platform` u `own`: lo que se guarda en `ai_usage.source`. */
    public function source(): string
    {
        return $this->own ? 'own' : 'platform';
    }

    /** @return array<string, mixed> */
    public function __debugInfo(): array
    {
        return ['provider' => $this->provider, 'own' => $this->own, 'model' => $this->model, 'effort' => $this->effort, 'tier' => $this->tier];
    }
}
