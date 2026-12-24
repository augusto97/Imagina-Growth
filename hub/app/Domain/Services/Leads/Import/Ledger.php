<?php

declare(strict_types=1);

namespace App\Domain\Services\Leads\Import;

/**
 * El archivo entero en pocas palabras (0.92.0): qué filas son de la misma persona, cuáles repiten una venta y, si alguien tiene varias
 * abiertas, con cuál sigue. Se arma en una primera vuelta, antes de decidir nada, porque lo que le pasa a una fila depende de las demás.
 * De cada una guarda solo lo necesario: con cien mil cabe en la memoria del proceso.
 */
final class Ledger
{
    /** @var array<string, int> teléfono, correo o identificador → persona */
    private array $owners = [];

    /** @var array<int, int> con qué persona se unió cada una */
    private array $parent = [];

    /** @var array<int, array{string, list<string>, list<string>}> nombre, teléfonos y correos de cada persona */
    private array $people = [];

    /** @var array<int, int> fila → persona */
    private array $who = [];

    /** @var array<int, string> las filas que solo traen un nombre completo */
    private array $named = [];

    /** @var array<int, int> fila abierta → lo último que se sabe de ella */
    private array $open = [];

    /** @var array<int, int> persona → la fila de la venta con la que sigue */
    private array $main = [];

    /** @var array<string, int> huella → la primera fila que la trae */
    private array $first = [];

    /** @var array<int, int> fila → la que repite */
    private array $repeats = [];

    /** @param  string  $mark  la huella de la venta (`DealRow::mark`) */
    public function add(DealRow $row, bool $open, string $mark): void
    {
        $mark = md5($mark, true);
        if (isset($this->first[$mark])) {
            $this->repeats[$row->line] = $this->first[$mark];

            return;
        }
        $this->first[$mark] = $row->line;
        $this->who[$row->line] = $this->person($row->person);
        if (! $row->person->reachable() && ($name = $row->person->fullName()) !== null) {
            $this->named[$row->line] = $name;
        }
        if ($open) {
            $this->open[$row->line] = $row->latest();
        }
    }

    /** Se leyó todo: ya se puede saber de quién son las filas que solo traen un nombre y con cuál abierta sigue cada persona. */
    public function close(): void
    {
        $names = [];
        foreach ($this->named === [] ? [] : $this->people as $i => [$name, $phones, $emails]) {
            if ($this->parent[$i] === $i && ($phones !== [] || $emails !== []) && str_contains($name, ' ')) {
                $names[$name] = isset($names[$name]) ? -1 : $i;
            }
        }
        foreach ($this->named as $line => $name) {
            $root = $this->root($this->who[$line]);
            if ($this->people[$root][1] === [] && $this->people[$root][2] === [] && ($names[$name] ?? -1) !== -1) {
                $this->parent[$root] = $names[$name]; // la única del archivo que se llama así
            }
        }
        foreach ($this->open as $line => $latest) {
            $who = $this->root($this->who[$line]);
            if (! isset($this->main[$who]) || $latest > $this->open[$this->main[$who]]) {
                $this->main[$who] = $line;
            }
        }
        $this->owners = $this->first = $this->named = [];
    }

    /** La persona de esa fila; null si la fila repite otra. */
    public function who(int $line): ?int
    {
        return isset($this->who[$line]) ? $this->root($this->who[$line]) : null;
    }

    /** La fila con la misma venta que ya se tuvo en cuenta. */
    public function repeats(int $line): ?int
    {
        return $this->repeats[$line] ?? null;
    }

    /** ¿Es otra venta abierta de alguien que ya sigue con una más reciente? Se anota en ella, así que va después. */
    public function second(int $line): bool
    {
        return isset($this->open[$line]) && $this->main[$this->root($this->who[$line])] !== $line;
    }

    public function hasSeconds(): bool
    {
        return count($this->open) > count($this->main);
    }

    /** @return array{string, list<string>, list<string>} el nombre, los teléfonos y los correos de esa persona en todo el archivo */
    public function reach(int $who): array
    {
        return $this->people[$who];
    }

    private function person(Person $person): int
    {
        $name = $person->isCompany ? '' : Words::key($person->name());
        $found = null;
        foreach ($person->phones as $phone) {
            $who = $this->owner('p'.$phone);
            if ($who !== null && Person::same($name, $person->emails, $this->people[$who][0], $this->people[$who][2])) {
                $found = $this->join($found, $who);
            }
        }
        foreach (array_slice($person->ids, 0, 1) as $id) {
            $who = $this->owner('i'.$id);
            $found = $who !== null ? $this->join($found, $who) : $found;
        }
        foreach ($person->emails as $email) {
            $who = $this->owner('e'.$email);
            if ($who !== null && Person::same($name, $person->phones, $this->people[$who][0], $this->people[$who][1])) {
                $found = $this->join($found, $who);
            }
        }
        if ($found === null) {
            $found = count($this->people);
            $this->people[] = ['', [], []];
            $this->parent[] = $found;
        }
        [$known, $phones, $emails] = $this->people[$found];
        foreach ($person->phones as $phone) {
            if ($this->owner('p'.$phone) === null) {
                $this->owners['p'.$phone] = $found;
                $phones[] = $phone;
            }
        }
        foreach ($person->emails as $email) {
            if ($this->owner('e'.$email) === null) {
                $this->owners['e'.$email] = $found;
                $emails[] = $email;
            }
        }
        foreach (array_slice($person->ids, 0, 1) as $id) {
            $this->owners['i'.$id] ??= $found;
        }
        $this->people[$found] = [$known !== '' ? $known : $name, $phones, $emails];

        return $found;
    }

    /** Dos que resultaron ser la misma: queda la primera, con lo de las dos. */
    private function join(?int $one, int $other): int
    {
        if ($one === null || $one === $other) {
            return $other;
        }
        [$keep, $gone] = [min($one, $other), max($one, $other)];
        $this->parent[$gone] = $keep;
        $this->people[$keep] = [$this->people[$keep][0] ?: $this->people[$gone][0], [...$this->people[$keep][1], ...$this->people[$gone][1]], [...$this->people[$keep][2], ...$this->people[$gone][2]]];
        $this->people[$gone] = ['', [], []];

        return $keep;
    }

    private function owner(string $key): ?int
    {
        return isset($this->owners[$key]) ? $this->root($this->owners[$key]) : null;
    }

    private function root(int $who): int
    {
        while ($this->parent[$who] !== $who) {
            $who = $this->parent[$who];
        }

        return $who;
    }
}
