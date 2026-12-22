<?php

declare(strict_types=1);

namespace App\Domain\Intelligence\Ai\Data;

final class AiResult
{
    /** Con qué cierra la última vuelta, cuando ya usó todas sus consultas (0.78.0). */
    public const LAST_STEP = 'Ya no puedes consultar nada más. Escribe ahora tu respuesta final con lo que ya encontraste, sin decir que vas a revisar algo; si te falta un dato, dilo.';

    /**
     * @param  array<string, mixed>|null  $json  la salida estructurada, si se pidió un esquema
     * @param  list<array{name: string, input: array<string, mixed>, output: array<string, mixed>|null, error: string|null}>  $toolCalls
     */
    public function __construct(
        public readonly string $text,
        public readonly ?array $json,
        public readonly string $model,
        public readonly ?string $stopReason,
        public readonly AiUsage $usage,
        public readonly array $toolCalls = [],
    ) {}

    /** El modelo (y su respaldo) se negó a responder por política. */
    public function refused(): bool
    {
        return $this->stopReason === 'refusal';
    }

    /** No terminó (0.78.0): llegó al largo máximo o al tope de consultas. Lo que alcanzó a escribir no es una respuesta. */
    public function cut(): bool
    {
        return in_array($this->stopReason, ['max_steps', 'max_tokens', 'model_context_window_exceeded'], true);
    }

    /**
     * Todo lo que devolvieron las herramientas: los hechos con que se valida la respuesta.
     *
     * @return list<array<string, mixed>>
     */
    public function toolFacts(): array
    {
        return array_values(array_filter(array_map(fn (array $c) => $c['output'], $this->toolCalls)));
    }
}
