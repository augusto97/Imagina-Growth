<?php

declare(strict_types=1);

namespace App\Domain\Strategies\Support;

/**
 * Un requisito verificable de una estrategia (docs/diseno/rediseno-v2.md §3 «bloqueos que enseñan»): qué hace falta,
 * si ya está, si es obligatorio para activarla y adónde ir a resolverlo (ruta de la SPA relativa a /w/:ws).
 * Los textos salen de `lang/es/strategies.php` → `requirements.<key>`.
 */
final class Requirement
{
    /**
     * @param  array<string, string|int>  $params  marcadores de los textos
     * @param  string|null  $variant  el motivo, si cambia lo que hay que hacer (`ai_own_key`); lo que no diga sale de `$key`
     */
    public function __construct(
        public readonly string $key,
        public readonly bool $met,
        public readonly bool $required = true,
        public readonly ?string $to = null,
        public readonly array $params = [],
        public readonly ?string $variant = null,
    ) {}

    public function blocks(): bool
    {
        return $this->required && ! $this->met;
    }

    /** @return array{key: string, met: bool, required: bool, label: string, hint: string|null, action: string|null, to: string|null} */
    public function toArray(): array
    {
        return [
            'key' => $this->key,
            'met' => $this->met,
            'required' => $this->required,
            'label' => $this->line('label') ?? $this->key,
            'hint' => $this->met ? null : $this->line($this->required ? 'missing' : 'optional') ?? $this->line('missing'),
            'action' => $this->met ? null : $this->line('action'),
            'to' => $this->met ? null : $this->to,
        ];
    }

    private function line(string $part): ?string
    {
        $own = $this->variant !== null ? self::text("strategies.requirements.{$this->variant}.{$part}", $this->params) : null;

        return $own ?? self::text("strategies.requirements.{$this->key}.{$part}", $this->params);
    }

    /** @param array<string, string|int> $params */
    private static function text(string $key, array $params): ?string
    {
        $text = __($key, $params);

        return is_string($text) && $text !== $key ? $text : null;
    }
}
