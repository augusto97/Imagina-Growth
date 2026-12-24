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

    /** El nombre que trae es el de la empresa: sirve para llamarla, no para saber quién es. */
    public bool $isCompany = false;

    public function name(): string
    {
        return trim(($this->first ?? '').' '.($this->last ?? ''));
    }

    public function reachable(): bool
    {
        return $this->phones !== [] || $this->emails !== [];
    }

    /** Su nombre para buscarla, si alcanza para reconocerla: con uno solo («Ana») no. */
    public function fullName(): ?string
    {
        $key = Words::key($this->name());

        return ! $this->isCompany && str_contains($key, ' ') ? $key : null;
    }

    /** Llena lo que falta con lo que dice de ella el archivo de contactos. Lo que ya traía se queda. */
    public function complete(self $other): void
    {
        if ($this->first === null || ($this->isCompany && ! $other->isCompany && $other->first !== null)) {
            [$this->first, $this->last, $this->isCompany] = [$other->first, $other->last, $other->isCompany];
        }
        $this->phones = array_values(array_unique([...$this->phones, ...$other->phones]));
        $this->emails = array_values(array_unique([...$this->emails, ...$other->emails]));
        $this->oddPhones = array_values(array_unique([...$this->oddPhones, ...$other->oddPhones]));
        $this->tags = array_values(array_unique([...$this->tags, ...$other->tags]));
        $this->company ??= $other->company;
        $this->city ??= $other->city;
        $this->country ??= $other->country;
    }

    /**
     * Con el mismo teléfono o el mismo correo, ¿son la misma persona? Casi siempre. No, si los nombres no concuerdan y cada una trae lo
     * suyo en el otro dato: es la línea de una oficina, o el «info@» de una empresa.
     *
     * @param  list<string>  $mine  sus correos, si comparten el teléfono; sus teléfonos, si comparten el correo
     * @param  list<string>  $theirs
     */
    public static function same(string $name, array $mine, string $other, array $theirs): bool
    {
        return $mine === [] || $theirs === [] || array_intersect($mine, $theirs) !== [] || Words::sameName($name, $other);
    }
}
