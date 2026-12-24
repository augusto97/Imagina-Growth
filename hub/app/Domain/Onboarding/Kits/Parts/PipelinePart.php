<?php

declare(strict_types=1);

namespace App\Domain\Onboarding\Kits\Parts;

use App\Domain\Onboarding\Kits\Kit;
use App\Domain\Onboarding\Kits\KitItem;
use App\Domain\Onboarding\Kits\KitRun;
use App\Domain\Onboarding\Kits\KitText;
use App\Domain\Services\Leads\Models\Lead;
use App\Domain\Services\Leads\Models\LeadPipeline;
use App\Domain\Services\Verticals\ApplyVerticalDefaults;
use App\Domain\Services\Verticals\VerticalCatalog;

/**
 * Las etapas del embudo (0.89.0), con la regla del tipo de negocio (`ApplyVerticalDefaults`): se ponen si no hay embudo o si el que
 * hay es uno de fábrica que nadie cambió, y nunca si dejaría a alguien en una etapa que ya no existe. Es la única parte que se nota
 * de una vez en el panel (un embudo no tiene borrador ni le escribe a nadie): por eso, si ya hay personas adentro, no viene elegida.
 */
final class PipelinePart extends KitPart
{
    private const ITEM = 'stages';

    public function __construct(private readonly ApplyVerticalDefaults $defaults) {}

    public function key(): string
    {
        return 'pipeline';
    }

    public function module(): string
    {
        return 'services';
    }

    public function optional(KitRun $run): bool
    {
        $current = ApplyVerticalDefaults::main();

        return $current !== null && ($this->items($run)[0]->state ?? null) === KitItem::NEW && self::used($current) !== [];
    }

    public function notice(KitRun $run): ?string
    {
        return $this->optional($run) ? (string) __('kits.notices.pipeline_people') : null;
    }

    public function items(KitRun $run): array
    {
        $pipeline = self::wanted($run->kit);
        if ($pipeline === null) {
            return [];
        }
        $current = ApplyVerticalDefaults::main();
        $outcome = ApplyVerticalDefaults::outcome($current, $pipeline['stages']);
        $mine = $run->ledger->find($this->key(), self::ITEM);
        $state = match (true) {
            $outcome === 'unchanged' => KitItem::HAVE,
            // La puso el oficio y alguien la cambió: queda como la dejó.
            $mine !== null => KitItem::HAVE,
            in_array($outcome, ['created', 'updated'], true) => KitItem::NEW,
            default => KitItem::HAVE,
        };

        return [new KitItem(self::ITEM, $pipeline['name'], $state, self::detail([
            __('kits.detail.stages') => self::stagesText($pipeline['stages']),
            __('kits.detail.replaces') => $state === KitItem::NEW && $current !== null ? self::stagesText($current->stages) : null,
        ]), [], $state === KitItem::HAVE && $mine === null ? match ($outcome) {
            'kept_custom' => (string) __('kits.notices.pipeline_custom'),
            'kept_in_use' => (string) __('kits.notices.pipeline_in_use'),
            default => null,
        } : null)];
    }

    public function apply(KitRun $run): array
    {
        $items = $this->items($run);
        $pipeline = self::wanted($run->kit);
        if ($pipeline === null || ($items[0]->state ?? null) !== KitItem::NEW) {
            return $items;
        }
        $current = ApplyVerticalDefaults::main();
        $before = $current !== null ? ['name' => $current->name, 'stages' => $current->stages] : null;
        [$outcome, $id] = $this->defaults->setPipeline($run->workspace, $pipeline['name'], $pipeline['stages']);
        if ($id !== null && in_array($outcome, ['created', 'updated'], true)) {
            $saved = LeadPipeline::findByPublicId($id);
            $run->ledger->put($this->key(), self::ITEM, $this->key(), $saved?->id, KitText::hash(self::content($saved)));
            $run->ledger->remember($this->key(), self::ITEM, $before);
        }

        return $items;
    }

    /** Vuelve al embudo de fábrica que había; si era el primero y nadie lo usa, lo quita. */
    public function undo(KitRun $run, array $entries): array
    {
        $kept = [];
        foreach ($entries as $entry) {
            $pipeline = LeadPipeline::query()->lockForUpdate()->find($entry['id']);
            if ($pipeline === null) {
                continue;
            }
            $before = $run->ledger->before($this->key(), self::ITEM);
            $used = self::used($pipeline);
            $stages = is_array($before) ? (array) ($before['stages'] ?? []) : [];
            if (KitText::hash(self::content($pipeline)) !== $entry['hash'] || array_diff($used, array_column($stages, 'key')) !== []) {
                $kept[] = $pipeline->name;
            } elseif ($stages === []) {
                $pipeline->delete();
            } else {
                $pipeline->forceFill(['name' => (string) ($before['name'] ?? $pipeline->name), 'stages' => array_values($stages)])->save();
            }
        }

        return $kept;
    }

    /** @return array{name: string, stages: list<array{key: string, label: string, kind: string}>}|null el del oficio o, si no trae, el de su tipo de negocio */
    private static function wanted(Kit $kit): ?array
    {
        $stages = VerticalCatalog::stages($kit->vertical);

        return $kit->pipeline ?? ($stages !== null ? ['name' => (string) VerticalCatalog::pipelineName($kit->vertical), 'stages' => $stages] : null);
    }

    /** @return list<string> las etapas donde hay alguien (los leads sin embudo son del principal) */
    private static function used(LeadPipeline $pipeline): array
    {
        return array_values(Lead::query()->where(fn ($q) => $q->where('pipeline_id', $pipeline->id)->orWhereNull('pipeline_id'))->distinct()->pluck('stage')->map(fn ($v): string => (string) $v)->all());
    }

    /** @return array<string, mixed> lo que se compara para saber si alguien lo tocó */
    private static function content(?LeadPipeline $pipeline): array
    {
        return $pipeline?->only(['name', 'stages', 'is_default', 'stage_rules', 'intake']) ?? [];
    }

    /** @param  list<array{key: string, label: string, kind: string}>  $stages */
    private static function stagesText(array $stages): string
    {
        return implode(' → ', array_column($stages, 'label'));
    }
}
