<?php

declare(strict_types=1);

namespace App\Domain\Inbox\Says;

/** Un lugar donde el negocio usa una frase (0.93.0). */
final class PhraseUse
{
    /** Empieza una automatización, la pregunta una condición o reparte los chats. */
    public const TRIGGER = 'trigger';

    public const CONDITION = 'condition';

    public const ROUTING = 'routing';

    public readonly string $key;

    /**
     * @param  string  $owner  quién la usa, sin repetirse (`flow:01…`, `routing`)
     * @param  string|null  $name  el nombre de la automatización
     * @param  string  $path  dónde se cambia (relativo a /w/:ws)
     */
    public function __construct(public readonly string $phrase, public readonly string $kind, public readonly string $owner, public readonly string $path, public readonly ?string $name = null)
    {
        $this->key = Phrase::key($phrase);
    }
}
