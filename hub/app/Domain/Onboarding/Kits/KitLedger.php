<?php

declare(strict_types=1);

namespace App\Domain\Onboarding\Kits;

use App\Domain\Onboarding\Models\BusinessKit;

/**
 * Lo que creó un oficio en un negocio (0.89.0): cada cosa con su parte, su clave en el archivo, de qué tipo es, su id y la
 * huella de cómo quedó (`KitText::hash`). Con ella se sabe si alguien la tocó, y eso decide todo: solo lo que nadie tocó se
 * pone al día o se deshace. Lo que había antes de un cambio (`before`) se guarda aparte y cifrado, porque puede ser texto del
 * negocio.
 *
 * @phpstan-type Entry array{part: string, item: string, type: string, id: string|null, hash: string}
 */
final class KitLedger
{
    /**
     * @param  list<Entry>  $entries
     * @param  array<string, mixed>  $before
     */
    private function __construct(private array $entries, private array $before) {}

    public static function of(?BusinessKit $row): self
    {
        /** @var list<Entry> $entries */
        $entries = $row->created ?? [];

        return new self($entries, $row?->before() ?? []);
    }

    /** @return list<Entry> */
    public function all(): array
    {
        return $this->entries;
    }

    /** @return array<string, mixed> */
    public function allBefore(): array
    {
        return $this->before;
    }

    /** @return Entry|null */
    public function find(string $part, string $item): ?array
    {
        foreach ($this->entries as $entry) {
            if ($entry['part'] === $part && $entry['item'] === $item) {
                return $entry;
            }
        }

        return null;
    }

    public function put(string $part, string $item, string $type, ?string $id, string $hash): void
    {
        $this->forget($part, $item, keepBefore: true);
        $this->entries[] = ['part' => $part, 'item' => $item, 'type' => $type, 'id' => $id, 'hash' => $hash];
    }

    public function forget(string $part, string $item, bool $keepBefore = false): void
    {
        $this->entries = array_values(array_filter($this->entries, fn (array $e): bool => $e['part'] !== $part || $e['item'] !== $item));
        if (! $keepBefore) {
            unset($this->before["{$part}.{$item}"]);
        }
    }

    public function remember(string $part, string $item, mixed $before): void
    {
        $this->before["{$part}.{$item}"] = $before;
    }

    public function before(string $part, string $item): mixed
    {
        return $this->before["{$part}.{$item}"] ?? null;
    }

    /** Para volver a como estaba si la parte falla: su transacción deshace lo creado y esto, lo anotado. */
    public function restore(self $copy): void
    {
        $this->entries = $copy->entries;
        $this->before = $copy->before;
    }
}
