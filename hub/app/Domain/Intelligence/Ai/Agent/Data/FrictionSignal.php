<?php

declare(strict_types=1);

namespace App\Domain\Intelligence\Ai\Agent\Data;

use App\Domain\Intelligence\Ai\Agent\Support\FrictionWords;

/**
 * Un turno en el que el agente se quedó sin respuesta (0.89.0, docs/diseno/se-mantiene-solo.md §6), sin nombres, correos ni teléfonos. Lo lee
 * `FrictionSignals`; solo vive mientras se agrupa.
 */
final readonly class FrictionSignal
{
    /**
     * @param  bool  $fresh  no se había mirado
     * @param  bool  $sure  pasó el chat, le preguntó al equipo o dijo que no lo sabe; si no, solo se cree
     * @param  string  $asks  lo que escribió el cliente
     * @param  list<string>  $queries  lo que le preguntó al equipo y lo que buscó sin encontrar
     * @param  string  $summary  por qué pasó el chat, en palabras de la IA
     * @param  string  $said  lo que le dijo la IA
     * @param  string  $team  lo que respondió el equipo, sin saludos
     * @param  string|null  $gap  la huella de la pregunta en «Preguntas sin responder»
     */
    public function __construct(
        public string $turn,
        public string $chat,
        public bool $fresh,
        public bool $sure,
        public string $asks,
        public array $queries = [],
        public string $summary = '',
        public string $said = '',
        public string $team = '',
        public ?string $gap = null,
    ) {}

    /**
     * Lo que se compara por palabras, de lo más preciso a lo menos.
     *
     * @return list<string>
     */
    public function texts(): array
    {
        return array_values(array_unique(array_filter([...$this->queries, $this->asks, $this->summary], FrictionWords::comparable(...))));
    }

    /** Un renglón para la IA. */
    public function line(string $code): string
    {
        $parts = array_filter([
            'Cliente' => self::cut($this->asks, 180),
            'Buscó' => self::cut(implode('; ', $this->queries), 120),
            'Por qué lo pasó' => self::cut($this->summary, 160),
            'Respondió la IA' => self::cut($this->said, 160),
            'Respondió el equipo' => self::cut($this->team, 200),
        ], fn (string $t): bool => $t !== '');

        return '['.$code.'] '.implode(' | ', array_map(fn (string $label, string $text): string => $label.': '.$text, array_keys($parts), $parts));
    }

    private static function cut(string $text, int $max): string
    {
        return mb_strlen($text) > $max ? rtrim(mb_substr($text, 0, $max - 1)).'…' : $text;
    }
}
