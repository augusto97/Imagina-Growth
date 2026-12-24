<?php

declare(strict_types=1);

namespace App\Domain\Services\Leads\Import;

use App\Domain\Services\Leads\Close\LostReasons;
use App\Domain\Services\Leads\Close\LostWords;
use App\Domain\Services\Leads\Models\Lead;
use App\Domain\Services\Leads\Models\LeadPipeline;
use App\Domain\Services\Leads\Support\LeadTeam;
use App\Domain\Services\Leads\Support\Pipelines;
use App\Domain\Workspaces\Models\User;
use App\Domain\Workspaces\Models\Workspace;
use App\Support\Tenancy\CurrentWorkspace;
use Illuminate\Support\Collection;

/**
 * Lo que la app propone para traer un embudo (0.92.0): con qué etapa de aquí va cada una, quién de aquí es cada responsable y qué hacer
 * con lo demás. Lo que la persona ya eligió se queda; se propone solo lo que falta. Nadie tiene que llenar nada que la app pueda saber.
 */
final class Proposal
{
    /** @param  Choices  $choices  con las columnas ya elegidas y lo que se haya decidido antes */
    public function fill(Workspace $workspace, Findings $found, Choices $choices): Choices
    {
        $existing = self::pipelines($workspace);
        $choices->order ??= $found->order;
        $choices->pipelines = $this->pipes($found, $choices, $existing);
        $choices->stages = $this->stages($found, $choices, $existing);
        $statuses = Choices::index($choices->statuses);
        $choices->statuses = array_map(fn (array $s) => ['name' => $s['name'], 'to' => $statuses[Words::group($s['name'])]
            ?? (preg_match('/\b(deleted|eliminad[oa]|borrad[oa]|excluid[oa])\b/', Words::key($s['name'])) === 1 ? Choices::SKIP : (Outcomes::of($s['name']) ?? 'open'))], $found->statuses);
        $choices->owners = $this->people($workspace, $found, $choices);
        [$known, $list, $chosen] = [$this->reasonsHere(), LostReasons::for($workspace->id), Choices::index($choices->reasons)];
        $choices->reasons = array_map(fn (array $r) => ['name' => $r['name'], 'to' => array_key_exists(Words::group($r['name']), $chosen) ? $chosen[Words::group($r['name'])] : ($known[Words::group($r['name'])] ?? ($list->on ? $list->label(LostWords::guess($r['name'], $list)) : null))], $found->reasons);

        return $choices;
    }

    /** @return Collection<int, LeadPipeline> los embudos de aquí, primero el principal */
    public static function pipelines(Workspace $workspace): Collection
    {
        Pipelines::default($workspace->id); // si todavía no hay ninguno, nace el de fábrica

        return LeadPipeline::query()->orderByDesc('is_default')->orderBy('created_at')->orderBy('id')->get();
    }

    /** @return array<string, string> los motivos de la lista del negocio o, si no la usa, con los que ya se han perdido ventas aquí */
    public function reasonsHere(): array
    {
        $reasons = [];
        $list = LostReasons::for(app(CurrentWorkspace::class)->id());
        if ($list->on) {
            foreach ($list->live() as $label) {
                $reasons[Words::group($label)] ??= $label;
            }

            return $reasons;
        }
        foreach (Lead::query()->whereNotNull('lost_reason')->where('lost_reason', '!=', '')->selectRaw('lost_reason, count(*) as n')->groupBy('lost_reason')->orderByDesc('n')->limit(50)->pluck('lost_reason') as $reason) {
            $reasons[Words::group((string) $reason)] ??= (string) $reason;
        }

        return $reasons;
    }

    /**
     * @param  Collection<int, LeadPipeline>  $existing
     * @return list<array{name: string, to: string}>
     */
    private function pipes(Findings $found, Choices $choices, Collection $existing): array
    {
        $names = $found->pipelines();
        $main = $existing->first()?->publicId() ?? Choices::NEW;
        $ids = $existing->map(fn (LeadPipeline $p) => $p->publicId())->all();

        return array_map(function (string $name) use ($choices, $existing, $ids, $main, $names): array {
            $chosen = $choices->pipeline($name);
            if ($chosen !== null && ($chosen === Choices::NEW || in_array($chosen, $ids, true))) {
                return ['name' => $name, 'to' => $chosen];
            }
            $same = $name === '' ? null : $existing->first(fn (LeadPipeline $p) => Words::group($p->name) === Words::group($name));

            return ['name' => $name, 'to' => $same?->publicId() ?? (count($names) === 1 ? $main : Choices::NEW)];
        }, $names);
    }

    /**
     * @param  Collection<int, LeadPipeline>  $existing
     * @return list<array{pipeline: string, name: string, to: string}>
     */
    private function stages(Findings $found, Choices $choices, Collection $existing): array
    {
        $here = $existing->keyBy(fn (LeadPipeline $p) => $p->publicId());
        $room = $here->map(fn (LeadPipeline $p) => StagePlan::MAX_STAGES - count($p->stages))->all();
        $stages = [];
        foreach ($found->open() as $stage) {
            $target = $choices->pipeline($stage['pipeline']);
            $pipeline = $target !== null ? ($here[$target] ?? null) : null;
            $to = $choices->stage($stage['pipeline'], $stage['name']);
            // Lo que ya se eligió vale mientras exista en el embudo al que va.
            if ($to === null || (! in_array($to, [Choices::CREATE, Choices::SKIP], true) && ($pipeline === null ? ! in_array($to, ['won', 'lost'], true) : $pipeline->stage($to) === null))) {
                $to = self::match($stage['name'], $pipeline);
                if ($to === Choices::CREATE && $pipeline !== null && --$room[$target] < 0) {
                    $to = Pipelines::firstOpen($pipeline);
                }
            }
            $stages[] = ['pipeline' => $stage['pipeline'], 'name' => $stage['name'], 'to' => $to];
        }

        return $stages;
    }

    /** La etapa de aquí que se llama igual, la que dice lo mismo, o una nueva. */
    private static function match(string $name, ?LeadPipeline $pipeline): string
    {
        $kind = Outcomes::of($name);
        if ($pipeline === null) {
            return in_array($kind, ['won', 'lost'], true) ? $kind : Choices::CREATE;
        }
        foreach ($pipeline->stages as $stage) {
            if (Words::group($stage['label']) === Words::group($name)) {
                return $stage['key'];
            }
        }
        if (in_array($kind, ['won', 'lost'], true)) {
            return Pipelines::firstOfKind($pipeline, $kind) ?? Choices::CREATE;
        }
        if (trim($name) === '') {
            return Pipelines::firstOpen($pipeline);
        }
        $moment = StageNames::moment($name);
        $same = array_values(array_filter($pipeline->stages, fn (array $s) => $s['kind'] === 'open' && $moment !== null && StageNames::moment($s['label']) === $moment));

        return count($same) === 1 ? $same[0]['key'] : Choices::CREATE;
    }

    /**
     * Quién de aquí es cada responsable: por su correo, por su nombre completo o por el primero, si solo hay una persona que se llame así.
     *
     * @return list<array{name: string, to: string|null}>
     */
    private function people(Workspace $workspace, Findings $found, Choices $choices): array
    {
        $chosen = Choices::index($choices->owners);
        $team = self::team($workspace);
        $byName = [];
        $byFirst = [];
        foreach ($team as $user) {
            $byName[Words::group($user->email)] = $user->id;
            $byName[Words::group($user->name)] ??= $user->id;
            $byFirst[explode(' ', Words::group($user->name))[0]][] = $user->id;
        }
        $ids = array_map(fn (User $u) => $u->id, $team);

        return array_map(function (array $owner) use ($chosen, $byName, $byFirst, $ids): array {
            $group = Words::group($owner['name']);
            if (array_key_exists($group, $chosen) && ($chosen[$group] === null || in_array($chosen[$group], $ids, true))) {
                return ['name' => $owner['name'], 'to' => $chosen[$group]];
            }
            $first = str_contains($group, ' ') ? [] : ($byFirst[$group] ?? []);
            $similar = array_keys(array_filter($byName, fn (string $id, string $name) => str_contains($name, ' ') && str_contains($group, ' ') && Words::sameName($name, $group), ARRAY_FILTER_USE_BOTH));

            return ['name' => $owner['name'], 'to' => $byName[$group] ?? (count($first) === 1 ? $first[0] : (count($similar) === 1 ? $byName[$similar[0]] : null))];
        }, $found->owners);
    }

    /** @return list<User> quienes pueden atender un lead */
    public static function team(Workspace $workspace): array
    {
        return array_values($workspace->users()->whereIn('users.id', LeadTeam::ids($workspace->id))->orderBy('name')->get()->all());
    }
}
