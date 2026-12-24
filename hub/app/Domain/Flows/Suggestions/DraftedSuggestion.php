<?php

declare(strict_types=1);

namespace App\Domain\Flows\Suggestions;

use App\Domain\Flows\Graph\Graph;
use App\Domain\Flows\Models\Flow;
use App\Domain\Flows\Models\FlowSuggestion;
use App\Domain\Flows\Models\FlowVersion;
use App\Domain\Workspaces\Actions\RecordAuditLog;

/**
 * «Ver y ajustar» (0.89.0): la mejora quedó en el borrador y alguien publicó esa automatización (`PublishFlow`). Si el cambio sigue ahí, aunque lo
 * hayan ajustado, cuenta como aplicada y se compara desde ese momento; si lo quitaron, ya no hay nada que medir.
 */
final class DraftedSuggestion
{
    public function __construct(private readonly RecordAuditLog $audit) {}

    public function published(Flow $flow, FlowVersion $version, ?string $userId): void
    {
        $suggestion = FlowSuggestion::query()->where('flow_id', $flow->id)->where('status', FlowSuggestion::DRAFTED)->first();
        if ($suggestion === null) {
            return;
        }
        if (! self::stillThere($suggestion, $version->parsed())) {
            $suggestion->fill(['status' => FlowSuggestion::EXPIRED])->save();

            return;
        }
        $suggestion->fill(['status' => FlowSuggestion::APPLIED, 'applied_version_id' => $version->id, 'applied_at' => now(), 'decided_at' => now(), 'decided_by' => $userId ?? $suggestion->decided_by])->save();
        $this->audit->handle('flow.suggestion_applied', $flow, ['suggestion' => SuggestionText::title($suggestion->rule)], workspaceId: $flow->workspace_id, userId: $userId);
    }

    /** Están los pasos nuevos, no volvieron los que se quitaron y los que cambiaron ya no son los de antes. */
    private static function stillThere(FlowSuggestion $suggestion, Graph $graph): bool
    {
        $marks = $suggestion->change['marks'];
        $base = FlowVersion::query()->find($suggestion->base_version_id)?->parsed();
        if ($base === null || array_diff($marks['added'], array_keys($graph->nodes)) !== [] || array_intersect($marks['removed'], array_keys($graph->nodes)) !== []) {
            return false;
        }

        return [...$marks['added'], ...$marks['removed']] !== [] || self::shape($graph) != self::shape($base);
    }

    /** @return array<string, mixed> el recorrido sin el lugar de cada paso en el dibujo */
    private static function shape(Graph $graph): array
    {
        $edges = array_map(fn (array $e): string => $e['from'].'|'.$e['branch'].'|'.$e['to'], $graph->edges);
        sort($edges);

        return ['nodes' => array_map(fn (array $n): array => ['type' => $n['type'], 'config' => $n['config']], $graph->nodes), 'edges' => $edges];
    }
}
