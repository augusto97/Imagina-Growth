<?php

declare(strict_types=1);

namespace App\Domain\Services\Leads\Import;

/** Quién es la persona de una fila, tal como la nombra el archivo. Lo que no trae queda vacío. */
final class Person
{
    /** @var list<string> cómo la identifica el otro programa */
    public array $ids = [];

    public ?string $first = null;

    public ?string $last = null;

    /** @var list<string> en E.164: primero el que sirve para escribirle */
    public array $phones = [];

    /** @var list<string> los que no se entendieron, como venían */
    public array $oddPhones = [];

    /** @var list<string> */
    public array $emails = [];

    public ?string $company = null;

    public ?string $city = null;

    public ?string $country = null;

    /** @var list<string> */
    public array $tags = [];

    /** @var list<string> las otras personas del mismo negocio: van a la nota */
    public array $others = [];

    public function name(): string
    {
        return trim(($this->first ?? '').' '.($this->last ?? ''));
    }

    public function reachable(): bool
    {
        return $this->phones !== [] || $this->emails !== [];
    }

    /** Llena lo que falta con lo que dice de ella el archivo de contactos. Lo que ya traía se queda. */
    public function complete(self $other): void
    {
        if ($this->first === null) {
            [$this->first, $this->last] = [$other->first, $other->last];
        }
        $this->phones = array_values(array_unique([...$this->phones, ...$other->phones]));
        $this->emails = array_values(array_unique([...$this->emails, ...$other->emails]));
        $this->oddPhones = array_values(array_unique([...$this->oddPhones, ...$other->oddPhones]));
        $this->tags = array_values(array_unique([...$this->tags, ...$other->tags]));
        $this->company ??= $other->company;
        $this->city ??= $other->city;
        $this->country ??= $other->country;
    }
}
