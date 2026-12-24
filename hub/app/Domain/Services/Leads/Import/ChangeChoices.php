<?php

declare(strict_types=1);

namespace App\Domain\Services\Leads\Import;

use App\Domain\Services\Leads\Models\LeadImport;
use App\Domain\Services\Leads\Models\LeadPipeline;
use App\Domain\Services\Leads\Support\LeadTeam;
use App\Domain\Workspaces\Models\Workspace;
use Illuminate\Support\Collection;
use Illuminate\Validation\ValidationException;

/**
 * Cambia lo que se decidió de un embudo que se va a traer (0.92.0). Llega solo lo que cambió: lo demás se queda como estaba, y lo que la app
 * puede proponer se vuelve a proponer.
 *
 * @phpstan-import-type Pipe from Choices
 * @phpstan-import-type Stage from Choices
 * @phpstan-import-type Pair from Choices
 *
 * @phpstan-type Change array{columns?: list<string>, people?: list<string>, order?: string, currency?: string, country?: string, existing?: string, pipelines?: list<array{name: string|null, to: string}>,
 *     stages?: list<array{pipeline: string|null, name: string|null, to: string}>, statuses?: list<Pair>, owners?: list<Pair>, reasons?: list<Pair>}
 */
final class ChangeChoices
{
    public function __construct(private readonly PrepareImport $prepare) {}

    /** @param  Change  $data  ya validado; los responsables, con su ID público */
    public function handle(LeadImport $import, array $data, Workspace $workspace): void
    {
        $choices = Choices::from($import->choices);
        $deals = SheetFacts::from($import->facts['deals'] ?? null);
        $people = SheetFacts::from($import->facts['people'] ?? null);
        if ($choices === null || $deals === null) {
            return;
        }
        $scan = isset($data['columns']) && $data['columns'] !== $choices->columns;
        if (isset($data['columns'])) {
            self::once($data['columns'], $deals, 'columns');
            $choices->columns = $data['columns'];
        }
        if (isset($data['people']) && $people !== null) {
            self::once($data['people'], $people, 'people');
            $choices->people = $data['people'];
        }
        // Con otras columnas, el orden de las fechas que propuso la app se mira otra vez; el que alguien eligió se queda.
        if ($scan && $choices->order === (Findings::from($import->facts['found'] ?? null)?->order)) {
            $choices->order = null;
        }
        $choices->order = $data['order'] ?? $choices->order;
        $choices->currency = $data['currency'] ?? $choices->currency;
        $choices->country = $data['country'] ?? $choices->country;
        $choices->existing = $data['existing'] ?? $choices->existing;
        $here = Proposal::pipelines($workspace)->keyBy(fn (LeadPipeline $p) => $p->publicId());
        $this->places($data, $choices, $here);
        $choices->statuses = self::pairs($choices->statuses, $data['statuses'] ?? []);
        $choices->reasons = self::pairs($choices->reasons, $data['reasons'] ?? []);
        $choices->owners = self::pairs($choices->owners, array_map(fn (array $o) => ['name' => $o['name'], 'to' => $o['to'] === null ? null : LeadTeam::find($workspace, $o['to'], 'owners')->id], $data['owners'] ?? []));
        $this->prepare->match($import, $choices, $workspace, $scan);
        $import->save();
    }

    /**
     * A qué embudo y a qué etapa va cada uno del archivo.
     *
     * @param  Change  $data
     * @param  Collection<string, LeadPipeline>  $here
     */
    private function places(array $data, Choices $choices, Collection $here): void
    {
        foreach ($data['pipelines'] ?? [] as $given) {
            if ($given['to'] !== Choices::NEW && ! isset($here[$given['to']])) {
                throw ValidationException::withMessages(['pipelines' => __('Ese embudo ya no está. Vuelve a cargar la página.')]);
            }
            $name = (string) $given['name'];
            $choices->pipelines = [...array_values(array_filter($choices->pipelines, fn (array $p) => Words::group($p['name']) !== Words::group($name))), ['name' => $name, 'to' => $given['to']]];
        }
        foreach ($data['stages'] ?? [] as $given) {
            $stage = ['pipeline' => (string) $given['pipeline'], 'name' => (string) $given['name'], 'to' => $given['to']];
            $pipeline = $here[$choices->pipeline($stage['pipeline']) ?? ''] ?? null;
            // En un embudo nuevo solo están los dos finales: lo demás se crea.
            $exists = in_array($stage['to'], [Choices::CREATE, Choices::SKIP], true) || ($pipeline === null ? in_array($stage['to'], ['won', 'lost'], true) : $pipeline->stage($stage['to']) !== null);
            if (! $exists) {
                throw ValidationException::withMessages(['stages' => __('Esa etapa ya no está en el embudo. Vuelve a cargar la página.')]);
            }
            $same = fn (array $s): bool => Words::group($s['pipeline']) === Words::group($stage['pipeline']) && Words::group($s['name']) === Words::group($stage['name']);
            $choices->stages = [...array_values(array_filter($choices->stages, fn (array $s) => ! $same($s))), $stage];
        }
    }

    /**
     * La lista con esos cambios.
     *
     * @param  list<Pair>  $list
     * @param  list<Pair>  $changes
     * @return list<Pair>
     */
    private static function pairs(array $list, array $changes): array
    {
        $changed = array_map(fn (array $c) => Words::group($c['name']), $changes);

        return [...array_values(array_filter($list, fn (array $item) => ! in_array(Words::group($item['name']), $changed, true))), ...array_map(fn (array $c) => ['name' => $c['name'], 'to' => $c['to']], $changes)];
    }

    /**
     * Solo unas cosas pueden salir de varias columnas: dos «Etapa» no.
     *
     * @param  list<string>  $columns
     */
    private static function once(array $columns, SheetFacts $sheet, string $key): void
    {
        $seen = [];
        foreach ($columns as $i => $field) {
            if (in_array($field, Fields::MANY, true)) {
                continue;
            }
            if (isset($seen[$field])) {
                throw ValidationException::withMessages([$key => __('«:one» y «:other» dicen ser lo mismo: deja una de las dos.', ['one' => $sheet->columns[$seen[$field]]['name'], 'other' => $sheet->columns[$i]['name']])]);
            }
            $seen[$field] = $i;
        }
    }
}
