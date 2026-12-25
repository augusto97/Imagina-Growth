<?php

declare(strict_types=1);

namespace App\Domain\Commerce\Feed\Source;

/** Lo que se leyó de un archivo de productos (0.95.0): sus productos, uno por renglón, en un archivo temporal que se borra con esto. */
final class FeedReading
{
    private function __construct(
        /** El servidor dijo que no cambió desde la última vez: no hay nada más. */
        public readonly bool $unchanged,
        public readonly string $path = '',
        public readonly string $format = '',
        public readonly int $items = 0,
        /** La huella de sus productos: igual a la de antes, no cambió nada. */
        public readonly string $hash = '',
        public readonly ?string $etag = null,
        public readonly ?string $lastModified = null,
        /** Todavía faltan páginas: la que sigue. */
        public readonly ?int $nextPage = null,
    ) {}

    public static function unchanged(): self
    {
        return new self(true);
    }

    public static function of(string $path, string $format, int $items, string $hash, ?string $etag, ?string $lastModified, ?int $nextPage = null): self
    {
        return new self(false, $path, $format, $items, $hash, $etag, $lastModified, $nextPage);
    }

    public function __destruct()
    {
        if ($this->path !== '') {
            @unlink($this->path);
        }
    }
}
