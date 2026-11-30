<?php

declare(strict_types=1);

namespace App\Domain\Knowledge\Testing;

use App\Domain\Knowledge\Contracts\TextEmbedder;
use App\Domain\Knowledge\Support\KnowledgeText;

/**
 * Doble de `TextEmbedder` para las pruebas: cada grupo de sinónimos es una dimensión («envío», «domicilio» y
 * «despacho» quedan cerca) y las demás palabras caen en dimensiones por hash. Sin red ni modelo.
 *
 *     $fake = FakeTextEmbedder::install([['envio', 'domicilio', 'despacho'], ['pago', 'nequi', 'transferencia']]);
 *     $fake->down = true;   // como si el servicio no respondiera
 */
final class FakeTextEmbedder implements TextEmbedder
{
    public bool $down = false;

    public bool $on = true;

    /** @var list<array{texts: list<string>, kind: string}> */
    public array $calls = [];

    /** @param list<list<string>> $groups */
    public function __construct(private readonly array $groups = [], private readonly string $modelName = 'fake-embedder') {}

    /** @param list<list<string>> $groups */
    public static function install(array $groups = []): self
    {
        $fake = new self($groups);
        app()->instance(TextEmbedder::class, $fake);

        return $fake;
    }

    public function enabled(): bool
    {
        return $this->on;
    }

    public function model(): string
    {
        return $this->modelName;
    }

    public function embed(array $texts, string $kind = 'passage', ?float $timeout = null): ?array
    {
        if (! $this->on || $this->down) {
            return null;
        }
        $this->calls[] = ['texts' => array_values($texts), 'kind' => $kind];

        return array_values(array_map(fn (string $t) => $this->vector($t), $texts));
    }

    public function recentlyDown(): bool
    {
        return $this->down;
    }

    public function status(): array
    {
        return ['state' => ! $this->on ? 'off' : ($this->down ? 'down' : 'ready'), 'error' => null];
    }

    /** @return list<float> */
    private function vector(string $text): array
    {
        $dims = count($this->groups) + 16;
        $v = array_fill(0, $dims, 0.0);
        foreach (KnowledgeText::terms($text) as $term) {
            $term = (string) $term;
            $hit = false;
            foreach ($this->groups as $i => $group) {
                foreach ($group as $word) {
                    if (str_starts_with($term, KnowledgeText::normalize($word)) || str_starts_with(KnowledgeText::normalize($word), $term)) {
                        $v[$i] += 1.0;
                        $hit = true;
                        break 2;
                    }
                }
            }
            if (! $hit) {
                $v[count($this->groups) + abs(crc32($term) % 16)] += 0.3;
            }
        }
        $norm = sqrt(array_sum(array_map(fn (float $x) => $x * $x, $v)));

        return array_values($norm > 0 ? array_map(fn (float $x) => $x / $norm, $v) : $v);
    }
}
