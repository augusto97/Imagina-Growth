<?php

declare(strict_types=1);

namespace App\Domain\Flows\Suggestions;

use App\Domain\Flows\Graph\Graph;
use App\Domain\Flows\Graph\NodeTypes;
use App\Domain\Flows\Models\Flow;
use App\Domain\Flows\Models\FlowVersion;
use App\Domain\Flows\Support\TemplateRef;
use App\Domain\Templates\Models\Template;
use App\Domain\Templates\Support\TemplateNeeds;
use App\Domain\Workspaces\Models\Workspace;

/**
 * Una automatización activa vista por las reglas de mejora (0.89.0): la versión que está enviando, los mensajes que recibe una persona y en qué
 * orden, y sus cifras.
 */
final class FlowCase
{
    /** Con menos personas en un mes, una mejora no se nota. */
    public const MIN_PEOPLE = 20;

    /** Pasos que hacen algo y siguen: ni esperan, ni preguntan, ni le escriben a la persona. */
    private const STRAIGHT = [
        NodeTypes::TAG, NodeTypes::UPDATE_ATTRIBUTE, NodeTypes::NOTIFY_TEAM, NodeTypes::WEBHOOK, NodeTypes::GIVE_POINTS, NodeTypes::GIVE_WALLET, NodeTypes::ASSIGN_AGENT, NodeTypes::LEAD_STAGE, NodeTypes::CRM_TASK,
    ];

    public readonly Graph $graph;

    /** Los mensajes por turnos (`MessagePath`), o null si el recorrido da la vuelta. */
    public readonly ?MessagePath $path;

    /** @var array<string, Template|null> */
    private array $templates = [];

    /**
     * @param  bool  $whatsapp  hay un número conectado que puede mandar marketing
     * @param  bool  $email  hay un correo conectado
     */
    public function __construct(
        public readonly Workspace $workspace,
        public readonly Flow $flow,
        public readonly FlowVersion $version,
        public readonly FlowFigures $figures,
        public readonly bool $whatsapp,
        public readonly bool $email,
    ) {
        $this->graph = $version->parsed();
        $this->path = MessagePath::of($this->graph);
    }

    public function event(): string
    {
        return ($this->flow->trigger['type'] ?? null) === 'event' ? (string) $this->flow->triggerEvent() : '';
    }

    public function entered(): int
    {
        return $this->figures->entered($this->flow->id);
    }

    /**
     * Personas del último mes que recibieron alguno de esos mensajes, y las que no han logrado la meta ni comprado.
     *
     * @param  list<array{id: string, type: string, config: array<string, mixed>, position?: array{x: float, y: float}}>  $nodes
     * @return array{people: int, missed: int, countries: array<string, int>}
     */
    public function received(array $nodes): array
    {
        return $this->figures->received($this->flow->id, array_column($nodes, 'id'));
    }

    /**
     * @param  array{id: string, type: string, config: array<string, mixed>, position?: array{x: float, y: float}}  $node
     * @return array{sent: int, opened: int, clicked: int, replied: int, won: int}
     */
    public function message(array $node): array
    {
        return $this->figures->message($this->flow->id, $node['id']);
    }

    /** @param  array{id: string, type: string, config: array<string, mixed>, position?: array{x: float, y: float}}  $node */
    public function template(array $node): ?Template
    {
        if (! array_key_exists($node['id'], $this->templates)) {
            $channel = NodeTypes::channelOf($node['type']);
            $id = $channel === null ? null : TemplateRef::resolve($this->workspace->id, $channel, $node['config']['template_id'] ?? null, $node['config']['template_key'] ?? null);
            $this->templates[$node['id']] = $id === null ? null : Template::query()->find($id);
        }

        return $this->templates[$node['id']];
    }

    /**
     * ¿Ese mensaje habla del cupón?
     *
     * @param  array{id: string, type: string, config: array<string, mixed>, position?: array{x: float, y: float}}  $node
     */
    public function showsCoupon(array $node): bool
    {
        $template = $this->template($node);

        return $template !== null && in_array('cupon', TemplateNeeds::forWorkspace($this->workspace->id, [$template->id])[$template->id]['about'] ?? [], true);
    }

    /** @param  array{id: string, type: string, config: array<string, mixed>, position?: array{x: float, y: float}}  $node */
    public static function isMarketing(array $node): bool
    {
        return ($node['config']['kind'] ?? 'marketing') === 'marketing';
    }

    public function has(string ...$types): bool
    {
        return $this->graph->nodesOfType(...$types) !== [];
    }

    /**
     * Lo que sigue a un mensaje en línea recta, pasando por los pasos que no deciden ni escriben (etiquetas, puntos, avisos): el último paso
     * antes de una espera, y la espera; sin espera, ahí se acaba el camino. `[null, null]` si antes hay una pregunta u otro mensaje.
     *
     * @return array{0: string|null, 1: array{id: string, type: string, config: array<string, mixed>, position?: array{x: float, y: float}}|null}
     */
    public function waitAfter(string $id): array
    {
        for ($steps = 0; $steps < 100; $steps++) {
            $next = $this->graph->node((string) $this->graph->next($id));
            if ($next === null || $next['type'] === NodeTypes::EXIT) {
                return [$id, null];
            }
            if (in_array($next['type'], NodeTypes::WAITS, true)) {
                return [$id, $next];
            }
            if (! in_array($next['type'], self::STRAIGHT, true)) {
                return [null, null];
            }
            $id = $next['id'];
        }

        return [null, null];
    }
}
