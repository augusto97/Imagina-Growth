<?php

declare(strict_types=1);

namespace App\Domain\Messaging\Email\Inbound;

/**
 * Las cabeceras de un correo o de una de sus partes (0.96.0), en el orden en que vienen. El nombre no distingue mayúsculas.
 */
final readonly class MailHeaders
{
    private const MAX_LINES = 1000;

    private const MAX_LENGTH = 65536;

    /** @param list<array{0: string, 1: string}> $lines el nombre en minúsculas y su valor, sin leer */
    public function __construct(private array $lines = []) {}

    public static function parse(string $block): self
    {
        $lines = [];
        foreach (preg_split('/\r?\n/', $block) ?: [] as $line) {
            if ($line !== '' && ($line[0] === ' ' || $line[0] === "\t")) {
                $last = array_pop($lines);
                if ($last !== null) {
                    $last[1] .= strlen($last[1]) < self::MAX_LENGTH ? "\n".$line : '';
                    $lines[] = $last;
                }
            } elseif (count($lines) < self::MAX_LINES && preg_match('/^([!-9;-~]+)[ \t]*:(.*)$/s', $line, $m) === 1) {
                $lines[] = [strtolower($m[1]), substr(trim($m[2]), 0, self::MAX_LENGTH)];
            }
        }

        return new self($lines);
    }

    public function has(string $name): bool
    {
        return $this->raw($name) !== null;
    }

    /** La primera con ese nombre, como venía. */
    public function raw(string $name): ?string
    {
        $name = strtolower($name);
        foreach ($this->lines as [$key, $value]) {
            if ($key === $name) {
                return $value;
            }
        }

        return null;
    }

    /** La primera con ese nombre, en una línea y con sus tildes. */
    public function get(string $name): ?string
    {
        $raw = $this->raw($name);

        return $raw !== null ? MimeWords::decode($raw) : null;
    }

    /** @return list<string> todas las que tienen ese nombre: la de arriba es la última que se agregó en el camino */
    public function all(string $name): array
    {
        $name = strtolower($name);

        return array_map(fn (array $l): string => MimeWords::decode($l[1]), array_values(array_filter($this->lines, fn (array $l): bool => $l[0] === $name)));
    }

    /**
     * Los identificadores de una cabecera como `References`, sin sus «<>».
     *
     * @return list<string>
     */
    public function ids(string $name): array
    {
        $raw = MimeWords::unfold((string) $this->raw($name));
        // Bien hecho viene entre «<>»; hay programas que lo mandan suelto.
        preg_match_all(str_contains($raw, '<') ? '/<([^<>\s]{1,900})>/' : '/([^\s,;]+@[^\s,;]+)/', $raw, $m);

        return array_values(array_unique($m[1]));
    }
}
