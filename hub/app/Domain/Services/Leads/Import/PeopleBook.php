<?php

declare(strict_types=1);

namespace App\Domain\Services\Leads\Import;

/**
 * Las personas del archivo de contactos (0.92.0): varios programas exportan los negocios sin el teléfono ni el correo de cada quien, y
 * ese dato viene aparte. Se reconocen por el identificador del contacto, por el correo o, si nadie más se llama igual, por el nombre
 * completo. Guarda solo las que tienen un negocio, así un archivo grande no se carga entero.
 */
final class PeopleBook
{
    /** Hay varias personas con ese nombre: no se adivina cuál es. */
    private const MANY = -1;

    /** @var list<string> cada persona, en JSON: cien mil objetos no caben en la memoria del proceso */
    private array $cards = [];

    /** @var array<string, int> por dónde se encuentra cada una */
    private array $index = [];

    /** Las del archivo que no tienen ningún negocio: no entran, y se dice cuántas. */
    public int $unused = 0;

    /**
     * @param  iterable<int, array<int, string>>  $deals
     * @param  iterable<int, array<int, string>>  $people
     */
    public function __construct(iterable $deals, RowReader $dealReader, iterable $people, RowReader $peopleReader)
    {
        $wanted = [];
        $nothing = [];
        foreach ($deals as $cells) {
            foreach (self::keys($dealReader->person($cells, $nothing, brief: true)) as $key) {
                $wanted[$key] = true;
            }
        }
        foreach ($people as $cells) {
            $keys = self::keys($peopleReader->person($cells, $nothing, brief: true));
            if (array_intersect_key($wanted, array_flip($keys)) === []) {
                $this->unused++;

                continue;
            }
            $person = $peopleReader->person($cells);
            $n = count($this->cards);
            $this->cards[] = (string) json_encode($person, JSON_INVALID_UTF8_SUBSTITUTE | JSON_UNESCAPED_UNICODE);
            foreach (array_filter($keys, fn (string $key) => isset($wanted[$key])) as $key) {
                $before = $this->index[$key] ?? null;
                // El mismo identificador o el mismo correo dos veces es la misma persona repetida; el mismo nombre, no siempre.
                $this->index[$key] = $before === null ? $n : ($key[0] === 'n' && $before !== self::MANY && ! $this->alike($before, $person) ? self::MANY : $before);
            }
        }
    }

    /** Completa a la persona de un negocio con lo que dice de ella el archivo de contactos; false si hay varias con ese nombre. */
    public function complete(Person $person): bool
    {
        foreach (self::keys($person) as $key) {
            // Quien ya trae con qué contactarla no se completa por parecerse el nombre.
            $n = $key[0] === 'n' && $person->reachable() ? null : ($this->index[$key] ?? null);
            if ($n === self::MANY) {
                return false;
            }
            if ($n !== null) {
                $person->complete($this->card($n));

                return true;
            }
        }

        return true;
    }

    private function card(int $n): Person
    {
        $person = new Person;
        foreach ((array) json_decode($this->cards[$n], true) as $field => $value) {
            $person->{$field} = $value;
        }

        return $person;
    }

    private function alike(int $n, Person $person): bool
    {
        $card = $this->card($n);

        return array_intersect([...$card->phones, ...$card->emails], [...$person->phones, ...$person->emails]) !== [];
    }

    /** @return list<string> por dónde se busca, de lo más seguro a lo menos */
    private static function keys(Person $person): array
    {
        $name = $person->fullName();

        return [...array_map(fn (string $id) => 'i'.$id, array_slice($person->ids, 0, 1)), ...array_map(fn (string $email) => 'e'.$email, $person->emails), ...($name !== null ? ['n'.$name] : [])];
    }
}
