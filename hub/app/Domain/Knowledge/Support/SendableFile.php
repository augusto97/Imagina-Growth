<?php

declare(strict_types=1);

namespace App\Domain\Knowledge\Support;

/** Un archivo de la biblioteca que se le puede mandar a un cliente, tal como está ahora (`SendableFiles`). */
final class SendableFile
{
    /**
     * @param  string  $id  el ID público de la fuente
     * @param  string  $label  cómo se llama, sin extensión: «Lista de precios 2027»
     * @param  string  $name  con qué nombre le llega al cliente: «Lista de precios 2027.pdf»
     * @param  'document'|'image'  $kind
     * @param  string  $path  en el disco privado
     * @param  string  $version  cambia cuando lo reemplazan
     * @param  string|null  $when  cuándo mandarlo, en palabras del negocio
     * @param  string|null  $about  lo que trae, si es una foto
     */
    public function __construct(
        public readonly string $id,
        public readonly string $workspaceId,
        public readonly string $label,
        public readonly string $name,
        public readonly string $kind,
        public readonly string $mime,
        public readonly string $path,
        public readonly int $size,
        public readonly string $version,
        public readonly ?string $when,
        public readonly ?string $about,
    ) {}
}
