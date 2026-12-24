<?php

declare(strict_types=1);

namespace App\Domain\Onboarding\Kits\Parts;

use App\Domain\Onboarding\Kits\KitItem;
use App\Domain\Onboarding\Kits\KitLedger;
use App\Domain\Onboarding\Kits\KitRun;
use App\Domain\Onboarding\Kits\KitText;
use Illuminate\Database\Eloquent\Model;

/**
 * Una parte que crea registros del negocio, uno por cada cosa que trae el oficio (situaciones, datos, respuestas rápidas,
 * servicios, pruebas, plantillas y automatizaciones). Lo que el negocio ya tiene se reconoce por su nombre o su clave.
 *
 * @template TModel of Model
 *
 * @phpstan-import-type Entry from KitLedger
 *
 * @phpstan-type Wanted array{item: string, title: string, names: list<string>, like?: list<string>, needs: list<string>, detail: list<array{label: string|null, text: string}>, skip?: string|null, data: array<string, mixed>}
 */
abstract class RecordsPart extends KitPart
{
    /** @return list<Wanted> lo que trae el oficio: `names`, con qué se reconoce; `like`, lo que sirve para lo mismo con otro nombre; `skip`, por qué no le sirve a este negocio */
    abstract protected function wanted(KitRun $run): array;

    /** @return list<TModel> lo que el negocio ya tiene de eso */
    abstract protected function existing(KitRun $run): array;

    /** @return TModel|null */
    abstract protected function find(string $id): ?Model;

    /**
     * @param  TModel  $model
     * @return list<string>
     */
    abstract protected function names(Model $model): array;

    /**
     * Con qué se reconoce que sirve para lo mismo aunque se llame distinto (`like`).
     *
     * @param  TModel  $model
     * @return list<string>
     */
    protected function alike(Model $model): array
    {
        return [];
    }

    /** @param  TModel  $model */
    abstract protected function title(Model $model): string;

    /**
     * Lo que se compara para saber si alguien lo tocó.
     *
     * @param  TModel  $model
     */
    abstract protected function content(Model $model): mixed;

    /**
     * @param  array<string, mixed>  $data
     * @return TModel
     */
    abstract protected function create(KitRun $run, array $data): Model;

    /**
     * Lo quita si nada más lo usa.
     *
     * @param  TModel  $model
     */
    abstract protected function remove(KitRun $run, Model $model): bool;

    /**
     * ¿Ya dice lo que diría con los datos de ahora? Solo importa en lo que lleva espacios.
     *
     * @param  TModel  $model
     * @param  array<string, mixed>  $data
     */
    protected function upToDate(KitRun $run, Model $model, array $data): bool
    {
        return true;
    }

    /**
     * @param  TModel  $model
     * @param  array<string, mixed>  $data
     */
    protected function update(KitRun $run, Model $model, array $data): void {}

    /** @return array{left: int, reason: string}|null cuántas caben todavía y qué se dice de las que no; null sin tope */
    protected function room(KitRun $run): ?array
    {
        return null;
    }

    final public function items(KitRun $run): array
    {
        return array_map(fn (array $row): KitItem => $row['item'], $this->plan($run));
    }

    public function apply(KitRun $run): array
    {
        $out = [];
        foreach ($this->plan($run) as ['item' => $item, 'wanted' => $wanted, 'mine' => $mine]) {
            if ($item->state === KitItem::NEW) {
                $this->note($run, $wanted['item'], $this->create($run, $wanted['data']));
            } elseif ($item->state === KitItem::UPDATE && $mine !== null) {
                $this->update($run, $mine, $wanted['data']);
                $this->note($run, $wanted['item'], $mine);
            } elseif ($item->state === KitItem::WAITING && $mine !== null && $this->remove($run, $mine)) {
                // Borraron el dato que llevaba: diría algo que ya no es cierto.
                $run->ledger->forget($this->key(), $wanted['item']);
            }
            $out[] = $item;
        }

        return $out;
    }

    public function undo(KitRun $run, array $entries): array
    {
        $kept = [];
        foreach ($entries as $entry) {
            $model = $this->find((string) $entry['id']);
            if ($model !== null && (KitText::hash($this->content($model)) !== $entry['hash'] || ! $this->remove($run, $model))) {
                $kept[] = $this->title($model);
            }
        }

        return $kept;
    }

    /** @param  TModel  $model */
    protected function note(KitRun $run, string $item, Model $model): void
    {
        $model->refresh();
        $run->ledger->put($this->key(), $item, $this->key(), (string) $model->getKey(), KitText::hash($this->content($model)));
    }

    /** @return list<array{item: KitItem, wanted: Wanted, mine: TModel|null}> */
    private function plan(KitRun $run): array
    {
        $byId = [];
        $byName = [];
        $twins = [];
        foreach ($this->existing($run) as $model) {
            $byId[(string) $model->getKey()] = $model;
            foreach ($this->names($model) as $name) {
                $byName[$name] ??= $model;
            }
            foreach ($this->alike($model) as $name) {
                $twins[$name] ??= $model;
            }
        }
        $room = $this->room($run);
        $left = $room['left'] ?? PHP_INT_MAX;
        $out = [];
        foreach ($this->wanted($run) as $wanted) {
            $entry = $run->ledger->find($this->key(), $wanted['item']);
            $mine = $entry !== null ? $byId[(string) $entry['id']] ?? null : null;
            $intact = $mine !== null && $wanted['needs'] !== [] && KitText::hash($this->content($mine)) === $entry['hash'];
            $has = array_intersect_key($byName, array_flip($wanted['names'])) !== [];
            $twin = ! $has && $entry === null ? array_values(array_intersect_key($twins, array_flip($wanted['like'] ?? [])))[0] ?? null : null;
            $missing = $run->missing($wanted['needs']) !== [];
            $state = match (true) {
                $entry !== null && $mine === null => KitItem::GONE,
                $mine !== null => match (true) {
                    ! $intact => KitItem::HAVE,
                    $missing => KitItem::WAITING,
                    default => $this->upToDate($run, $mine, $wanted['data']) ? KitItem::HAVE : KitItem::UPDATE,
                },
                $has || $twin !== null => KitItem::HAVE,
                ($wanted['skip'] ?? null) !== null => KitItem::SKIP,
                $missing => KitItem::WAITING,
                $left <= 0 => KitItem::FULL,
                default => KitItem::NEW,
            };
            $left -= $state === KitItem::NEW ? 1 : 0;
            $reason = match ($state) {
                KitItem::SKIP => $wanted['skip'] ?? null,
                KitItem::FULL => $room['reason'] ?? null,
                default => $twin !== null ? (string) __('kits.notices.same_as', ['name' => $this->title($twin)]) : null,
            };
            $out[] = ['item' => new KitItem($wanted['item'], $wanted['title'], $state, $wanted['detail'], $wanted['needs'], $reason), 'wanted' => $wanted, 'mine' => $intact ? $mine : null];
        }

        return $out;
    }

    /** La clave de una cosa que en el archivo solo tiene nombre. */
    protected static function slug(string $name): string
    {
        return substr(sha1(KitText::name($name)), 0, 12);
    }
}
