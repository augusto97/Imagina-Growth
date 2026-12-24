<?php

declare(strict_types=1);

namespace App\Domain\Services\Leads\Import;

use App\Domain\Services\Leads\Models\LeadPipeline;
use App\Support\Ids\PrefixedId;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;

/**
 * Cómo queda el embudo de aquí con las etapas del archivo (0.92.0): a cuál de aquí va cada una, cuáles se crean y dónde. No guarda nada:
 * con esto se muestra «cómo queda», y al traer se crea lo mismo (`BringStages`).
 *
 * @phpstan-type Stage array{key: string, label: string, kind: string}
 * @phpstan-type Target array{id: string|null, name: string, stages: list<Stage>, created: list<string>}
 */
final class StagePlan
{
    /** Las etapas que puede tener un embudo (`LeadSettingsController`). */
    public const MAX_STAGES = 12;

    /**
     * @param  array<string, Target>  $targets  cada embudo de aquí que recibe algo, con sus etapas ya completas
     * @param  array<string, string>  $pipes  embudo del archivo → su embudo de aquí
     * @param  array<string, string>  $stages  etapa del archivo → su clave aquí, o `skip`
     * @param  list<string>  $full  los embudos en los que no caben tantas etapas
     */
    private function __construct(public readonly array $targets, private readonly array $pipes, private readonly array $stages, public readonly array $full) {}

    /** @param  Collection<int, LeadPipeline>  $existing */
    public static function build(Choices $choices, Collection $existing): self
    {
        $targets = [];
        $pipes = [];
        $here = $existing->keyBy(fn (LeadPipeline $p) => $p->publicId());
        $main = $existing->firstWhere('is_default', true) ?? $existing->first();
        foreach ($choices->pipelines as $i => $pipe) {
            $found = $pipe['to'] === Choices::NEW ? null : ($here[$pipe['to']] ?? $main);
            $target = $found === null ? 'new:'.$i : $found->id;
            $targets[$target] ??= $found === null
                ? ['id' => null, 'name' => mb_substr($pipe['name'] !== '' ? $pipe['name'] : (string) __('Embudo traído'), 0, 120), 'stages' => self::blank(), 'created' => []]
                : ['id' => $found->id, 'name' => $found->name, 'stages' => $found->stages, 'created' => []];
            $pipes[Words::group($pipe['name'])] = $target;
        }
        $stages = [];
        foreach ($choices->stages as $stage) {
            $target = $pipes[Words::group($stage['pipeline'])] ?? null;
            if ($target === null) {
                continue;
            }
            $to = $stage['to'];
            if ($to === Choices::CREATE) {
                [$targets[$target], $to] = self::with($targets[$target], $stage['name']);
            } elseif ($to !== Choices::SKIP && ! in_array($to, array_column($targets[$target]['stages'], 'key'), true)) {
                continue; // esa etapa ya no está: queda sin emparejar
            }
            $stages[self::key($stage['pipeline'], $stage['name'])] = $to;
        }
        // Un embudo nuevo sin ninguna etapa propia necesita al menos una abierta.
        foreach ($targets as $key => $target) {
            if (array_filter($target['stages'], fn (array $s) => $s['kind'] === 'open') === []) {
                [$targets[$key]] = self::with($target, (string) __('Nuevo'));
            }
        }

        return new self($targets, $pipes, $stages, array_values(array_map(fn (array $t) => $t['name'], array_filter($targets, fn (array $t) => $t['created'] !== [] && count($t['stages']) > self::MAX_STAGES))));
    }

    /** A qué embudo de aquí va una venta del archivo. */
    public function pipeline(string $name): ?string
    {
        return $this->pipes[Words::group($name)] ?? null;
    }

    /** A qué etapa, `skip` si no se trae o null si nadie la emparejó. */
    public function stage(string $pipeline, string $name): ?string
    {
        return $this->stages[self::key($pipeline, $name)] ?? null;
    }

    public function kind(string $target, string $stage): string
    {
        foreach ($this->targets[$target]['stages'] ?? [] as $candidate) {
            if ($candidate['key'] === $stage) {
                return $candidate['kind'];
            }
        }

        return 'open';
    }

    /** La primera etapa de ese tipo. */
    public function first(string $target, string $kind): string
    {
        foreach ($this->targets[$target]['stages'] ?? [] as $candidate) {
            if ($candidate['kind'] === $kind) {
                return $candidate['key'];
            }
        }

        return $kind === 'open' ? 'new' : $kind;
    }

    public function label(string $target, string $stage): string
    {
        foreach ($this->targets[$target]['stages'] ?? [] as $candidate) {
            if ($candidate['key'] === $stage) {
                return $candidate['label'];
            }
        }

        return $stage;
    }

    /**
     * El mismo plan con los embudos ya creados: cambia la clave provisional por el ID.
     *
     * @param  array<string, string>  $ids
     */
    public function created(array $ids): self
    {
        $targets = [];
        foreach ($this->targets as $key => $target) {
            $targets[$ids[$key] ?? $key] = ['id' => $ids[$key] ?? $target['id']] + $target;
        }

        return new self($targets, array_map(fn (string $key) => $ids[$key] ?? $key, $this->pipes), $this->stages, $this->full);
    }

    /** @return list<array{id: string|null, name: string, stages: list<array{key: string, label: string, kind: string, new: bool}>}> para la pantalla */
    public function present(): array
    {
        return array_values(array_map(fn (array $t) => ['id' => $t['id'] !== null ? PrefixedId::encode(LeadPipeline::ID_PREFIX, $t['id']) : null, 'name' => $t['name'],
            'stages' => array_map(fn (array $s) => $s + ['new' => $t['id'] === null || in_array($s['key'], $t['created'], true)], $t['stages'])], $this->targets));
    }

    /** @return list<Stage> un embudo nuevo solo trae los dos finales */
    private static function blank(): array
    {
        return [['key' => 'won', 'label' => (string) __('Ganado'), 'kind' => 'won'], ['key' => 'lost', 'label' => (string) __('Perdido'), 'kind' => 'lost']];
    }

    /**
     * El embudo con esa etapa agregada, en el lugar que le toca por su nombre (`StageNames`), y su clave. Si ya hay una abierta que se
     * llama igual, es esa.
     *
     * @param  Target  $target
     * @return array{Target, string}
     */
    private static function with(array $target, string $name): array
    {
        $label = mb_substr(trim($name) !== '' ? trim($name) : (string) __('Sin etapa'), 0, 60);
        foreach ($target['stages'] as $stage) {
            if ($stage['kind'] === 'open' && Words::group($stage['label']) === Words::group($label)) {
                return [$target, $stage['key']];
            }
        }
        $key = self::slug($label, array_column($target['stages'], 'key'));
        $moment = StageNames::moment($label);
        $at = null;
        $lastOpen = -1;
        foreach ($target['stages'] as $i => $stage) {
            if ($stage['kind'] !== 'open') {
                continue;
            }
            $lastOpen = $i;
            $other = StageNames::moment($stage['label']);
            if ($at === null && $moment !== null && $other !== null && $other > $moment) {
                $at = $i;
            }
        }
        // Sin otra más avanzada, al final de las abiertas; en uno sin abiertas, antes de ganado y perdido.
        $first = array_key_first(array_filter($target['stages'], fn (array $s) => $s['kind'] !== 'open')) ?? count($target['stages']);
        $at ??= $lastOpen >= 0 ? $lastOpen + 1 : $first;
        array_splice($target['stages'], $at, 0, [['key' => $key, 'label' => $label, 'kind' => 'open']]);
        $target['stages'] = array_values($target['stages']);
        $target['created'][] = $key;

        return [$target, $key];
    }

    /** @param  list<string>  $taken */
    private static function slug(string $label, array $taken): string
    {
        $base = substr(trim((string) preg_replace('/[^a-z0-9]+/', '_', Str::lower(Str::ascii($label))), '_'), 0, 28);
        $base = preg_match('/^[a-z]/', $base) === 1 ? $base : 'e_'.$base;
        $base = rtrim($base, '_') === 'e' ? 'etapa' : $base;
        $key = $base;
        for ($n = 2; in_array($key, [...$taken, Choices::NEW, Choices::CREATE, Choices::SKIP], true); $n++) {
            $key = $base.'_'.$n;
        }

        return $key;
    }

    private static function key(string $pipeline, string $name): string
    {
        return Words::group($pipeline)."\0".Words::group($name);
    }
}
