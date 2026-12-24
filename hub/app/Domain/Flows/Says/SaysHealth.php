<?php

declare(strict_types=1);

namespace App\Domain\Flows\Says;

use App\Domain\Flows\Graph\NodeTypes;
use App\Domain\Flows\Models\Flow;
use App\Domain\Inbox\Says\Models\MessageCondition;
use App\Domain\Inbox\Says\Phrase;
use App\Domain\Inbox\Says\SaysAi;
use App\Domain\Inbox\Says\SensitiveIdea;
use App\Domain\Workspaces\Models\Workspace;
use Illuminate\Support\Collection;

/**
 * Una automatización con «Si el cliente dice…» que la IA no puede leer (0.93.0), para su estado y «Para hoy»: si así empieza, no entra nadie; si es
 * una condición, sigue por «no». Sin ninguna que lo use no se consulta nada.
 */
final class SaysHealth
{
    public const CAUSE = 'says';

    public function __construct(private readonly SaysAi $ai) {}

    /**
     * @param  Collection<int, Flow>  $flows
     * @param  array<string, array<string, mixed>|null>  $graphs  el de la versión que está enviando cada una
     * @return array<string, array{stops: bool, message: string, label: string, path: string, shared: bool}> por automatización; `shared`: lo mismo
     *                                                                                                       les pasa a todas
     */
    public function of(Workspace $workspace, Collection $flows, array $graphs): array
    {
        $uses = [];
        foreach ($flows as $flow) {
            $id = (string) $flow->id;
            $start = FlowPhrases::of((array) $flow->trigger, []);
            if ($start !== [] || FlowPhrases::of([], (array) ($graphs[$id] ?? [])) !== []) {
                $uses[$id] = [$flow, $start !== []];
            }
        }
        if ($uses === []) {
            return [];
        }
        $blocked = MessageCondition::query()->whereNotNull('blocked')->pluck('blocked', 'phrase_key')->all();
        $problem = $this->ai->problem($workspace->id);
        $out = [];
        foreach ($uses as $id => [$flow, $starts]) {
            $bad = $blocked === [] ? null : self::badIdea($flow, (array) ($graphs[$id] ?? []), $blocked);
            if ($bad !== null) {
                $out[$id] = ['stops' => $bad['starts'], 'message' => SensitiveIdea::message($bad['topic']), 'label' => (string) __('Cambiar la idea'),
                    'path' => 'flujos/'.$flow->publicId().'?paso='.$bad['node'], 'shared' => false];
            } elseif ($problem !== null) {
                $what = match (true) {
                    ! $problem['stops'] => '',
                    $starts => __('No entra nadie: la IA no está leyendo lo que escriben tus clientes.'),
                    default => __('La IA no está leyendo lo que escriben tus clientes: su condición «Si el cliente dice…» sigue por «No».'),
                };
                $out[$id] = ['stops' => $starts && $problem['stops'], 'message' => trim($what.' '.$problem['message']), 'label' => $problem['action']['label'], 'path' => $problem['action']['path'], 'shared' => true];
            }
        }

        return $out;
    }

    /**
     * La idea que ya no se pregunta porque busca algo delicado de la persona, y en qué paso está.
     *
     * @param  array<string, mixed>  $graph
     * @param  array<string, string>  $blocked
     * @return array{topic: string, node: string, starts: bool}|null
     */
    private static function badIdea(Flow $flow, array $graph, array $blocked): ?array
    {
        $trigger = (array) $flow->trigger;
        foreach ((array) ($graph['nodes'] ?? []) as $node) {
            $type = is_array($node) ? ($node['type'] ?? null) : null;
            $config = match ($type) {
                NodeTypes::TRIGGER => ($trigger['type'] ?? null) === FlowPhrases::TYPE ? $trigger : [],
                NodeTypes::CONDITION => ($node['config']['mode'] ?? null) === FlowPhrases::TYPE ? (array) $node['config'] : [],
                default => [],
            };
            $topic = is_string($config['phrase'] ?? null) ? $blocked[Phrase::key($config['phrase'])] ?? null : null;
            if ($topic !== null) {
                return ['topic' => (string) $topic, 'node' => (string) ($node['id'] ?? ''), 'starts' => $type === NodeTypes::TRIGGER];
            }
        }

        return null;
    }
}
