<?php

declare(strict_types=1);

namespace App\Domain\Services\Leads\Close;

use App\Domain\Services\Leads\Models\Lead;
use App\Domain\Services\Leads\Models\LeadPipeline;
use App\Domain\Workspaces\Models\Workspace;
use Illuminate\Support\Collection;

/**
 * Varios leads a la misma etapa (0.92.0, docs/diseno/venta-en-el-chat.md §3): qué dato obligatorio le falta a cada uno, con las mismas consultas
 * para cincuenta que para uno. Lo que leyó la IA cuenta como sabido (sigue marcado como leído): confirmarlo uno por uno es para cuando se
 * mueve uno solo.
 */
final class StageBatch
{
    /** Los que se listan por su nombre. */
    public const SHOWN = 100;

    /** @param  array<string, array{name: string|null, missing: list<string>}>  $gaps */
    private function __construct(private readonly array $gaps) {}

    /**
     * @param  Collection<int, Lead>  $leads
     * @param  array{key: string, label: string, kind: string}  $stage
     */
    public static function check(Workspace $workspace, Collection $leads, LeadPipeline $pipeline, array $stage): self
    {
        $asks = StageAsks::for($pipeline, $stage['key']);
        $entering = $asks === [] ? collect() : $leads->filter(fn (Lead $l) => $l->stage !== $stage['key'] && StageGate::enters($l, $pipeline, $stage, false));
        if ($entering->isEmpty()) {
            return new self([]);
        }
        $data = AskedData::for($workspace, $entering);
        $gaps = [];
        foreach ($entering as $lead) {
            $missing = array_map(fn (array $f) => $f['label'], $data->gaps($lead, $asks, true));
            if ($missing !== []) {
                $name = $data->contact($lead)?->displayName() ?? '';
                $gaps[$lead->id] = ['name' => $name !== '' ? $name : null, 'missing' => $missing];
            }
        }

        return new self($gaps);
    }

    /** @return list<string> */
    public function missing(Lead $lead): array
    {
        return $this->gaps[$lead->id]['missing'] ?? [];
    }

    /** @return list<array{id: string, name: string|null, missing: list<string>}> */
    public function left(): array
    {
        $out = [];
        foreach (array_slice($this->gaps, 0, self::SHOWN, true) as $id => $gap) {
            $out[] = ['id' => Lead::ID_PREFIX.'_'.$id] + $gap;
        }

        return $out;
    }
}
