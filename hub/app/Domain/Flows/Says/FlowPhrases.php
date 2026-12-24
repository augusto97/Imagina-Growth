<?php

declare(strict_types=1);

namespace App\Domain\Flows\Says;

use App\Domain\Flows\Graph\NodeTypes;
use App\Domain\Flows\Models\Flow;
use App\Domain\Flows\Models\FlowVersion;
use App\Domain\Flows\Support\InvalidFlow;
use App\Domain\Inbox\Says\Phrase;
use App\Domain\Inbox\Says\PhraseList;
use App\Domain\Inbox\Says\PhraseUse;
use App\Domain\Inbox\Says\PhraseUser;

/**
 * Las frases de «Si el cliente dice…» de las automatizaciones encendidas (0.93.0): la que las empieza y las de sus condiciones, de la versión
 * publicada. Una pausada o en borrador no cuenta.
 */
final class FlowPhrases implements PhraseUser
{
    /** El tipo de «Cuándo empieza» y el modo de la condición. */
    public const TYPE = 'says';

    public function phrases(string $workspaceId): array
    {
        $flows = Flow::query()->where('workspace_id', $workspaceId)->where('status', Flow::ACTIVE)->whereNotNull('current_version_id')->orderBy('id')->get(['id', 'name', 'trigger', 'current_version_id']);
        $graphs = FlowVersion::query()->whereIn('id', $flows->pluck('current_version_id'))->where('graph', 'like', '%"says"%')->get(['id', 'graph'])->keyBy('id');
        $out = [];
        foreach ($flows as $flow) {
            $path = 'flujos/'.$flow->publicId();
            foreach (self::of((array) $flow->trigger, []) as $phrase) {
                $out[] = new PhraseUse($phrase, PhraseUse::TRIGGER, self::owner($flow), $path, $flow->name);
            }
            foreach (self::of([], (array) $graphs->get($flow->current_version_id)?->graph) as $phrase) {
                $out[] = new PhraseUse($phrase, PhraseUse::CONDITION, self::owner($flow), $path, $flow->name);
            }
        }

        return $out;
    }

    /**
     * Las de un recorrido, sin repetir.
     *
     * @param  array<string, mixed>  $trigger
     * @param  array<string, mixed>  $graph
     * @return list<string>
     */
    public static function of(array $trigger, array $graph): array
    {
        $found = ($trigger['type'] ?? null) === self::TYPE ? [$trigger['phrase'] ?? null] : [];
        foreach ((array) ($graph['nodes'] ?? []) as $node) {
            if (is_array($node) && ($node['type'] ?? null) === NodeTypes::CONDITION && ($node['config']['mode'] ?? null) === self::TYPE) {
                $found[] = $node['config']['phrase'] ?? null;
            }
        }
        $out = [];
        foreach ($found as $phrase) {
            if (is_string($phrase) && Phrase::fold($phrase) !== '') {
                $out[Phrase::key($phrase)] ??= $phrase;
            }
        }

        return array_values($out);
    }

    /**
     * Antes de encenderla o de publicar lo que cambia: que sus frases quepan en las diez del negocio.
     *
     * @param  array<string, mixed>  $trigger
     * @param  array<string, mixed>  $graph
     *
     * @throws InvalidFlow
     */
    public static function mustFit(Flow $flow, array $trigger, array $graph): void
    {
        $problem = app(PhraseList::class)->full($flow->workspace_id, self::of($trigger, $graph), self::owner($flow));
        if ($problem !== null) {
            throw new InvalidFlow(['says' => $problem]);
        }
    }

    private static function owner(Flow $flow): string
    {
        return 'flow:'.$flow->id;
    }
}
