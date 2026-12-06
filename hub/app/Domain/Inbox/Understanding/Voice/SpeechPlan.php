<?php

declare(strict_types=1);

namespace App\Domain\Inbox\Understanding\Voice;

/**
 * Qué se dice y qué se escribe de una respuesta (0.24.0, docs/diseno/voz.md §3.2), según `SpeechText`.
 *
 * - `spoken`: el texto para la voz (sin formato, emojis, enlaces ni códigos; dinero, horas y porcentajes en palabras).
 * - `writtenToo`: después del audio sale también el texto completo.
 * - `textOnly`: no hay voz: sale el texto como siempre.
 * - `reasons`: por qué (`links`, `codes`, `list`, `money`, `decimals`, `buttons`, `always`, `long`, `long_list`,
 *   `mostly_written`, `empty`, `written_needed`), para el registro del turno.
 */
final readonly class SpeechPlan
{
    /**
     * @param  list<string>  $reasons
     */
    public function __construct(
        public string $spoken,
        public bool $writtenToo,
        public bool $textOnly,
        public array $reasons = [],
    ) {}

    public static function textOnly(string $reason): self
    {
        return new self('', true, true, [$reason]);
    }

    public function voiceOnly(): bool
    {
        return ! $this->textOnly && ! $this->writtenToo;
    }
}
