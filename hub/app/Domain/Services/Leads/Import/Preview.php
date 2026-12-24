<?php

declare(strict_types=1);

namespace App\Domain\Services\Leads\Import;

use App\Domain\Services\Leads\Models\LeadPipeline;
use App\Domain\Workspaces\Models\Workspace;
use App\Support\Ids\PrefixedId;

/** «Cómo queda» (0.92.0): el embudo con lo que va a entrar en cada etapa, cuántas personas son nuevas y las primeras ventas. */
final class Preview
{
    /** Ventas de muestra de cada estado: primero abiertas, que es lo que se va a ver en el tablero. */
    private const SAMPLE = ['open' => 6, 'won' => 2, 'lost' => 2];

    /** @var array<int, bool> persona → si ya estaba aquí */
    private array $people = [];

    /** @var array<string, array<string, array{int, float}>> embudo → etapa → cuántas y cuánto suman */
    private array $stages = [];

    /** @var array<string, list<array<string, mixed>>> */
    private array $sample = ['open' => [], 'won' => [], 'lost' => []];

    /** @var array<string, string> */
    private array $team = [];

    public function __construct(private readonly Workspace $workspace, private readonly SheetFacts $sheet, private readonly StagePlan $plan)
    {
        foreach (Proposal::team($workspace) as $user) {
            $this->team[$user->id] = $user->name;
        }
    }

    public function add(Step $step): void
    {
        if ($step->enters()) {
            $this->people[$step->who] = $step->contact !== null;
        }
        if ($step->outcome !== Step::CREATED) {
            return;
        }
        $row = $step->row;
        $cell = &$this->stages[$step->pipeline][$step->stage];
        $cell = [($cell[0] ?? 0) + 1, ($cell[1] ?? 0.0) + (float) $row->value];
        if (count($this->sample[$step->state]) >= self::SAMPLE[$step->state]) {
            return;
        }
        $this->sample[$step->state][] = [
            'row' => $this->sheet->place($row->line), 'name' => $row->person->name() !== '' ? $row->person->name() : null, 'title' => BroughtNote::need($row) ?? $row->service, 'state' => $step->state, 'stage' => $this->plan->label($step->pipeline, $step->stage),
            'value' => $row->value, 'owner' => $step->owner !== null ? ($this->team[$step->owner] ?? null) : null, 'known' => $step->contact !== null, 'phone' => $row->person->phones !== [],
            'created_at' => $step->createdAt->toIso8601String(), 'closed_at' => $step->closedAt?->toIso8601String(), 'next_step_at' => $step->nextAt?->toIso8601String(),
        ];
    }

    /**
     * @param  list<string>  $notices  lo que se dice del archivo entero
     * @return array<string, mixed>
     */
    public function toArray(Tally $tally, array $notices, int $unusedPeople): array
    {
        $known = count(array_filter($this->people));

        return [
            'totals' => ['new_people' => count($this->people) - $known, 'known_people' => $known] + $tally->totals,
            'issues' => $tally->issues,
            'notices' => $notices,
            'pipelines' => array_values(array_map(fn (array $target, string $key): array => [
                'id' => $target['id'] !== null ? PrefixedId::encode(LeadPipeline::ID_PREFIX, $target['id']) : null, 'name' => $target['name'],
                'stages' => array_map(fn (array $stage) => $stage + [
                    'new' => $target['id'] === null || in_array($stage['key'], $target['created'], true), 'count' => $this->stages[$key][$stage['key']][0] ?? 0, 'value' => number_format($this->stages[$key][$stage['key']][1] ?? 0, 2, '.', ''),
                ], $target['stages']),
            ], $this->plan->targets, array_map(strval(...), array_keys($this->plan->targets)))),
            'sample' => [...$this->sample['open'], ...$this->sample['won'], ...$this->sample['lost']],
            'unused_people' => $unusedPeople,
            'currency' => $this->workspace->currency,
        ];
    }
}
