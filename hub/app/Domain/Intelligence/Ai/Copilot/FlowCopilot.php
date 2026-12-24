<?php

declare(strict_types=1);

namespace App\Domain\Intelligence\Ai\Copilot;

use App\Domain\Flows\Actions\SaveFlow;
use App\Domain\Flows\Graph\Durations;
use App\Domain\Flows\Graph\Graph;
use App\Domain\Flows\Graph\GraphValidator;
use App\Domain\Flows\Graph\NodeTypes;
use App\Domain\Flows\Library\LibraryAdapter;
use App\Domain\Flows\Library\LibraryGraph;
use App\Domain\Flows\Models\Flow;
use App\Domain\Flows\Says\FlowPhrases;
use App\Domain\Flows\Support\FlowRules;
use App\Domain\Flows\Support\InvalidFlow;
use App\Domain\Flows\Support\TemplateRef;
use App\Domain\Flows\Watches\WatchedMoments;
use App\Domain\Flows\Watches\WatchRule;
use App\Domain\Flows\Watches\WatchWords;
use App\Domain\Inbox\Models\InboxTeam;
use App\Domain\Inbox\Outcomes\CloseOutcomes;
use App\Domain\Intelligence\Ai\Contracts\AiGateway;
use App\Domain\Intelligence\Ai\Copilot\Models\AiDraft;
use App\Domain\Intelligence\Ai\Copilot\Support\CopilotCatalog;
use App\Domain\Intelligence\Ai\Copilot\Support\CopilotFailed;
use App\Domain\Intelligence\Ai\Copilot\Support\CopilotPrompts;
use App\Domain\Intelligence\Ai\Data\AiRequest;
use App\Domain\Intelligence\Ai\Data\AiResult;
use App\Domain\Intelligence\Ai\Exceptions\AiUnavailable;
use App\Domain\Intelligence\Ai\Support\NarrativeWriter;
use App\Domain\Segments\Models\Segment;
use App\Domain\Templates\Library\TemplateLibrary;
use App\Domain\Workspaces\Models\User;
use App\Domain\Workspaces\Models\Workspace;
use App\Support\Tenancy\CurrentWorkspace;
use Carbon\CarbonImmutable;

/**
 * Copiloto de flujos (inteligencia.md §6.4): de «Un flujo para recuperar clientes
 * que no compran hace 60 días con WhatsApp y correo» a un grafo válido con
 * `GraphValidator` y un disparador válido con `FlowRules`. Aplicarlo crea un
 * **borrador** con `SaveFlow`: nunca publica ni activa.
 *
 * Las plantillas van por clave: las de correo de la biblioteca se instalan al
 * aplicar (como en la biblioteca de flujos) y las de WhatsApp que falten quedan
 * como pendientes en el borrador, para elegir la aprobada.
 *
 * Conoce los «Cuando algo no pasa» (0.93.0) que ese negocio puede usar, con sus canales, equipos, servicios y etapas, y lo que se le puede hacer
 * al chat. Los nombres del equipo no se le dan: si piden a alguien, lo elige la persona en el borrador.
 */
final class FlowCopilot
{
    public function __construct(
        private readonly AiGateway $ai,
        private readonly NarrativeWriter $writer,
        private readonly CopilotCatalog $catalog,
        private readonly FlowRules $rules,
        private readonly GraphValidator $validator,
        private readonly WatchedMoments $moments,
    ) {}

    /**
     * @throws AiUnavailable
     * @throws CopilotFailed
     */
    public function propose(Workspace $workspace, ?string $userId, string $prompt): AiDraft
    {
        $request = new AiRequest($workspace->id, 'copilot', CopilotPrompts::FLOW."\n\n".CopilotPrompts::SEGMENT_GUIDE,
            [['role' => 'user', 'content' => $this->context($workspace, $prompt)]], self::schema());
        $result = $this->call($request);
        [$proposal, $problems, $warnings] = $this->check($workspace, (array) $result->json);
        $attempts = [['problems' => $problems]];
        if ($problems !== []) {
            $result = $this->call($request->followUp((string) json_encode($result->json, JSON_UNESCAPED_UNICODE),
                "El flujo no es válido:\n- ".implode("\n- ", $problems)."\nCorrígelo y devuelve la propuesta completa otra vez."));
            [$proposal, $problems, $warnings] = $this->check($workspace, (array) $result->json, final: true);
            $attempts[] = ['problems' => $problems];
            if ($problems !== []) {
                throw new CopilotFailed(__('El copiloto no logró armar una automatización que funcione. Intenta con un pedido más concreto o ármala a mano.'), $problems);
            }
        }
        $proposal['warnings'] = $warnings;
        $proposal['steps'] = self::steps($proposal['graph']);
        $facts = ['pedido' => $prompt, 'flujo' => ['nombre' => $proposal['name'], 'disparador' => $proposal['trigger'], 'pasos' => $proposal['graph']['nodes']]];
        $summary = $this->writer->write(
            AiRequest::ask($workspace->id, 'copilot', CopilotPrompts::SUMMARY, 'Resume este flujo (a quién le llega, qué pasos y cuándo). Hechos: '.json_encode($facts, JSON_UNESCAPED_UNICODE)),
            $facts, fn () => implode(' ', array_map(fn (array $s) => $s['label'].'.', $proposal['steps'])));
        $proposal['summary'] = $summary->text;
        $proposal['summary_source'] = $summary->source;

        return AiDraft::query()->create([
            'workspace_id' => $workspace->id, 'user_id' => $userId, 'kind' => 'flow', 'prompt' => mb_substr($prompt, 0, 2000),
            'proposal' => $proposal, 'model' => $result->model, 'validation' => ['attempts' => $attempts, 'summary' => $summary->validation],
        ]);
    }

    /**
     * Crea el flujo en borrador (nunca lo publica ni lo activa) e instala las
     * plantillas de correo de la biblioteca que pide.
     *
     * @return array{flow: Flow, issues: array<string, list<string>>}
     */
    public function apply(Workspace $workspace, AiDraft $draft, User $user): array
    {
        if ($draft->kind !== 'flow' || $draft->status !== AiDraft::DRAFT) {
            throw new CopilotFailed(__('Esta propuesta ya se aplicó o se descartó.'));
        }
        $proposal = $draft->proposal;
        foreach ((array) ($proposal['graph']['nodes'] ?? []) as $node) {
            $key = $node['config']['template_key'] ?? null;
            $channel = NodeTypes::channelOf((string) ($node['type'] ?? '')) ?? (($node['type'] ?? '') === NodeTypes::NOTIFY_TEAM ? 'email' : null);
            if (is_string($key) && $channel !== null && LibraryAdapter::installable($key) && TemplateRef::resolve($workspace->id, $channel, null, $key) === null) {
                TemplateLibrary::install($workspace, $key, null, $user->id);
            }
        }
        try {
            $result = app(SaveFlow::class)->handle(null, [
                'name' => (string) $proposal['name'], 'description' => $proposal['description'] ?? null, 'trigger' => $proposal['trigger'],
                'goal' => $proposal['goal'], 'reentry_policy' => $proposal['reentry_policy'], 'graph' => $proposal['graph'],
            ], $user->id);
        } catch (InvalidFlow $e) {
            throw new CopilotFailed(__('La propuesta ya no es válida: :msg', ['msg' => $e->getMessage()]), array_map(fn ($v) => is_array($v) ? implode(' ', $v) : (string) $v, $e->errors));
        }
        $proposal['applied'] = [['id' => $result['flow']->publicId(), 'name' => $result['flow']->name, 'issues' => $result['issues']]];
        $draft->forceFill(['status' => AiDraft::APPLIED, 'applied_type' => 'flow', 'applied_id' => $result['flow']->id, 'proposal' => $proposal])->save();

        return $result;
    }

    private function call(AiRequest $request): AiResult
    {
        $result = $this->ai->generate($request);
        if ($result->refused()) {
            throw new AiUnavailable('refusal', __('El modelo no quiso hacer esta propuesta.'));
        }
        if (! is_array($result->json) || $result->json === []) {
            throw new CopilotFailed(__('El copiloto no devolvió una automatización. Intenta de nuevo con un pedido más concreto.'));
        }

        return $result;
    }

    private function context(Workspace $workspace, string $prompt): string
    {
        $email = array_values(array_unique([
            ...array_values(array_filter(array_map(fn (array $t) => $t['library_key'] ?? null, $this->catalog->templates($workspace, 'email')))),
            ...array_map(fn (array $l) => $l['key'], $this->catalog->emailLayouts()),
        ]));
        $whatsapp = array_values(array_filter(array_map(fn (array $t) => ($t['approved'] ?? false) === true ? ['template_id' => $t['id'], 'nombre' => $t['name'], 'texto' => $t['text'] ?? null] : null,
            $this->catalog->templates($workspace, 'whatsapp'))));

        return (string) json_encode([
            'pedido' => $prompt,
            'hoy' => CarbonImmutable::now($workspace->timezone ?: 'America/Bogota')->format('Y-m-d'),
            'canales_conectados' => $this->catalog->activeChannels($workspace),
            'plantillas_correo_por_clave' => $email,
            'plantillas_whatsapp_aprobadas' => $whatsapp,
            'segmentos' => array_map(fn (array $s) => array_intersect_key($s, array_flip(['id', 'name', 'members', 'system_key'])), $this->catalog->segments(40)),
            'momentos' => $this->watches($workspace),
            'equipos' => InboxTeam::query()->orderBy('name')->get(['id', 'name'])->map(fn (InboxTeam $t) => ['id' => $t->publicId(), 'nombre' => $t->name])->values()->all(),
            'resultados' => array_map(fn (array $o) => ['clave' => $o['key'], 'nombre' => $o['name']], CloseOutcomes::active($workspace)),
        ], JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT);
    }

    /** @return list<array<string, mixed>> lo que puede esperar una automatización de este negocio (0.93.0) */
    private function watches(Workspace $workspace): array
    {
        $out = [];
        foreach ($this->moments->all() as $moment) {
            if (! $moment->available($workspace)) {
                continue;
            }
            $span = $moment->span();
            $choices = array_filter($moment->choices($workspace));
            $out[] = ['clave' => $moment->key(), 'cuando' => $moment->words('…'), 'unidades' => $span['units'], 'minimo' => Durations::words(Durations::of($span['min'])), 'maximo' => Durations::words(Durations::of($span['max'])),
                'de_siempre' => Durations::words(['value' => $span['value'], 'unit' => $span['unit']]), 'solo_horario' => $moment->businessHours()]
                + ($moment->data() !== [] ? ['datos_para_los_mensajes' => $moment->data()] : [])
                + ($choices !== [] ? ['elegir' => array_map(fn (array $options) => array_map(fn (array $o) => ['id' => $o['value'], 'nombre' => $o['label']], $options), $choices)] : []);
        }

        return $out;
    }

    /** @return array<string, mixed> */
    public static function schema(): array
    {
        return ['type' => 'object', 'additionalProperties' => false,
            'required' => ['name', 'description', 'trigger_json', 'goal_event', 'reentry_mode', 'reentry_days', 'graph_json'], 'properties' => [
                'name' => ['type' => 'string'], 'description' => ['type' => ['string', 'null']],
                'trigger_json' => ['type' => 'string'], 'goal_event' => ['type' => ['string', 'null']],
                'reentry_mode' => ['type' => 'string', 'enum' => ['once', 'every_days', 'always']], 'reentry_days' => ['type' => ['integer', 'null']],
                'graph_json' => ['type' => 'string'],
            ]];
    }

    /**
     * @param  array<string, mixed>  $raw
     * @return array{0: array<string, mixed>, 1: array<string, string>, 2: list<string>}
     */
    private function check(Workspace $workspace, array $raw, bool $final = false): array
    {
        $problems = [];
        $warnings = [];
        $trigger = json_decode((string) ($raw['trigger_json'] ?? ''), true);
        $graphData = json_decode((string) ($raw['graph_json'] ?? ''), true);
        $settings = [];
        try {
            $settings = $this->rules->normalize([
                'trigger' => is_array($trigger) ? $trigger : [],
                'goal' => is_string($raw['goal_event'] ?? null) && $raw['goal_event'] !== '' ? ['event' => $raw['goal_event'], 'filters' => []] : null,
                'reentry_policy' => ['mode' => $raw['reentry_mode'] ?? 'once', 'days' => (int) ($raw['reentry_days'] ?? 0)],
            ]);
        } catch (InvalidFlow $e) {
            foreach ($e->errors as $field => $msg) {
                $problems[(string) $field] = is_array($msg) ? implode(' ', $msg) : (string) $msg;
            }
        }
        $watch = WatchRule::of($settings['trigger'] ?? null);
        if ($watch !== null) {
            if ($this->moments->get($watch->moment)?->available($workspace) !== true) {
                $problems['trigger.moment'] = __('Este negocio no puede usar ese momento: elige uno de `momentos`.');
            }
            // Cada vez que vuelva a pasar es otra vez: con «una sola vez», la segunda nadie se enteraría.
            $settings['reentry_policy'] = ($settings['reentry_policy']['mode'] ?? 'once') === 'every_days' ? $settings['reentry_policy'] : ['mode' => 'always'];
        }
        if (! is_array($graphData)) {
            $problems['graph'] = __('graph_json no es un JSON válido.');
            $graphData = [];
        }
        $graph = Graph::fromArray($graphData);
        $clean = $graph->toArray();
        $active = $this->catalog->activeChannels($workspace);
        $pendingWhatsapp = [];
        // Con el inicio, también lo que muestra cada mensaje y esta automatización no tiene (0.84.0): se pide corregirlo una vez; si sigue,
        // la persona lo ve como aviso y elige otro mensaje, en vez de quedarse sin propuesta.
        $shape = $this->validator->validate($graph, $workspace->id);
        foreach ($this->validator->validate($graph, $workspace->id, isset($settings['trigger']) ? (array) $settings['trigger'] : null) as $nodeId => $messages) {
            $node = $graph->nodes[$nodeId] ?? null;
            $type = (string) ($node['type'] ?? '');
            $key = $node['config']['template_key'] ?? null;
            $channel = NodeTypes::channelOf($type);
            foreach ($messages as $message) {
                if ($final && ! in_array($message, $shape[$nodeId] ?? [], true)) {
                    $warnings[] = $message;

                    continue;
                }
                // Correo de la biblioteca: se instala al aplicar. WhatsApp sin plantilla aprobada: queda pendiente en el borrador.
                if ($channel !== null && str_starts_with($message, (string) __('Elige una plantilla de'))) {
                    if ($channel === 'email' && is_string($key) && LibraryAdapter::installable($key)) {
                        continue;
                    }
                    if ($channel === 'whatsapp') {
                        $pendingWhatsapp[] = (string) $nodeId;

                        continue;
                    }
                }
                // Pidieron a alguien por su nombre: aquí no se conoce a nadie del equipo, así que lo elige la persona en el borrador.
                if ($type === NodeTypes::ASSIGN_AGENT && ($node['config']['mode'] ?? null) === 'user') {
                    $warnings[] = __('Elige a quién le pasa el chat antes de activar la automatización.');

                    continue;
                }
                $problems['graph.'.($nodeId === '' ? 'flujo' : $nodeId)] = isset($problems['graph.'.$nodeId]) ? $problems['graph.'.$nodeId].' '.$message : $message;
            }
        }
        foreach ($graph->nodes as $node) {
            $channel = NodeTypes::channelOf((string) $node['type']);
            // El aviso del navegador (0.57.0) no necesita un canal conectado: sin suscripción, sigue sin frenar el flujo.
            if ($channel !== null && $channel !== 'push' && $active !== [] && ! in_array($channel, $active, true)) {
                $warnings[] = __('La automatización envía por :channel, que no está conectado: conéctalo antes de activarla.', ['channel' => CampaignCopilot::channelLabel($channel)]);
            }
        }
        if ($pendingWhatsapp !== []) {
            $warnings[] = __('Falta elegir la plantilla aprobada de WhatsApp en :n paso(s) antes de activar la automatización.', ['n' => count($pendingWhatsapp)]);
        }
        $edges = array_map(fn (array $e) => array_filter(['from' => (string) $e['from'], 'to' => (string) $e['to'], 'branch' => isset($e['branch']) ? (string) $e['branch'] : null], fn ($v) => $v !== null), $clean['edges']);
        /** @var list<array{from: string, to: string, branch?: string}> $edges */
        $clean['nodes'] = LibraryGraph::layout($clean['nodes'], $edges);

        return [[
            'name' => mb_substr(trim((string) ($raw['name'] ?? '')) ?: __('Automatización del copiloto'), 0, 150),
            'description' => is_string($raw['description'] ?? null) ? mb_substr($raw['description'], 0, 480) : null,
            'trigger' => $settings['trigger'] ?? (is_array($trigger) ? $trigger : ['type' => null]),
            'trigger_segment' => isset($settings['trigger']['segment_id']) ? Segment::findByPublicId((string) $settings['trigger']['segment_id'])?->name : null,
            'trigger_text' => WatchWords::sentence($workspace, $settings['trigger'] ?? null),
            'goal' => $settings['goal'] ?? null,
            'reentry_policy' => $settings['reentry_policy'] ?? ['mode' => 'once'],
            'graph' => $clean,
            'pending_whatsapp' => $pendingWhatsapp,
        ], $problems, array_values(array_unique($warnings))];
    }

    private static function unit(string $unit, int $n): string
    {
        return match ($unit) {
            'minutes' => $n === 1 ? __('minuto') : __('minutos'),
            'hours' => $n === 1 ? __('hora') : __('horas'),
            default => $n === 1 ? __('día') : __('días'),
        };
    }

    /**
     * Pasos legibles en orden (para la revisión y el resumen sin IA).
     *
     * @param  array{nodes: list<array<string, mixed>>, edges: list<array<string, mixed>>}  $graph
     * @return list<array{id: string, type: string, label: string}>
     */
    public static function steps(array $graph): array
    {
        $out = [];
        foreach ($graph['nodes'] as $node) {
            $c = (array) ($node['config'] ?? []);
            $label = match ((string) $node['type']) {
                NodeTypes::TRIGGER => __('Entra a la automatización'),
                NodeTypes::WAIT => __('Espera :n :unit', ['n' => $c['duration']['value'] ?? '?', 'unit' => self::unit((string) ($c['duration']['unit'] ?? 'days'), (int) ($c['duration']['value'] ?? 0))]),
                NodeTypes::WAIT_EVENT => __('Espera el evento :event', ['event' => (string) ($c['event'] ?? '')]),
                NodeTypes::CONDITION => ($c['mode'] ?? null) === FlowPhrases::TYPE ? __('Mira lo que dice el cliente: «:phrase»', ['phrase' => (string) ($c['phrase'] ?? '')]) : __('Condición'),
                NodeTypes::CHANNEL_SPLIT => __('Elige canal en este orden: :list', ['list' => implode(', ', array_map(fn ($ch) => CampaignCopilot::channelLabel((string) $ch), (array) ($c['channels'] ?? [])))]),
                NodeTypes::AB_SPLIT => __('Prueba A/B'),
                NodeTypes::SEND_WHATSAPP => __('Envía WhatsApp (:t)', ['t' => (string) ($c['template_key'] ?? $c['template_id'] ?? '?')]),
                NodeTypes::SEND_EMAIL => __('Envía correo (:t)', ['t' => (string) ($c['template_key'] ?? $c['template_id'] ?? '?')]),
                NodeTypes::SEND_SMS => __('Envía SMS'),
                NodeTypes::SEND_PUSH => __('Envía un aviso del navegador'),
                NodeTypes::COUPON => __('Crea un cupón de :n:unit', ['n' => (string) ($c['amount'] ?? ''), 'unit' => ($c['kind'] ?? '') === 'percent' ? '%' : '']),
                NodeTypes::TAG => __('Etiqueta: :tags', ['tags' => implode(', ', (array) ($c['add'] ?? []))]),
                NodeTypes::GIVE_POINTS => (int) ($c['points'] ?? 0) === 1 ? __('Da 1 punto') : __('Da :n puntos', ['n' => (string) ($c['points'] ?? '')]),
                NodeTypes::NOTIFY_TEAM => __('Avisa al equipo'),
                NodeTypes::ASSIGN_AGENT, NodeTypes::CHAT_CLOSE, NodeTypes::CHAT_PENDING, NodeTypes::CHAT_LABEL, NodeTypes::CHAT_NOTE, NodeTypes::CHAT_AI => self::chatStep((string) $node['type'], $c),
                NodeTypes::EXIT => __('Sale de la automatización'),
                default => (string) $node['type'],
            };
            $out[] = ['id' => (string) $node['id'], 'type' => (string) $node['type'], 'label' => $label];
        }

        return $out;
    }

    /**
     * Lo que le hace al chat, en palabras (0.93.0).
     *
     * @param  array<string, mixed>  $c
     */
    private static function chatStep(string $type, array $c): string
    {
        $outcome = is_string($c['outcome'] ?? null) ? CloseOutcomes::map(app(CurrentWorkspace::class)->get())[$c['outcome']]['name'] ?? null : null;
        $labels = fn (string $field): string => implode(', ', array_filter((array) ($c[$field] ?? []), is_string(...)));

        return match ($type) {
            NodeTypes::ASSIGN_AGENT => match ($c['mode'] ?? 'auto') {
                'team' => __('Pasa el chat a :who', ['who' => InboxTeam::findByPublicId(is_string($c['team_id'] ?? null) ? $c['team_id'] : null)->name ?? __('un equipo')]),
                'user' => __('Pasa el chat a una persona de tu equipo'),
                'other' => __('Pasa el chat a otra persona disponible'),
                default => __('Pasa el chat a quien siga en turno'),
            },
            NodeTypes::CHAT_CLOSE => $outcome !== null ? __('Cierra el chat: :outcome', ['outcome' => $outcome]) : __('Cierra el chat'),
            NodeTypes::CHAT_PENDING => ($c['mode'] ?? 'for') === 'tomorrow' ? __('Deja el chat en espera hasta mañana') : __('Deja el chat en espera :time', ['time' => Durations::words($c['duration'] ?? null)]),
            NodeTypes::CHAT_LABEL => match (true) {
                $labels('remove') === '' => __('Le pone al chat la etiqueta :labels', ['labels' => $labels('add')]),
                $labels('add') === '' => __('Le quita al chat la etiqueta :labels', ['labels' => $labels('remove')]),
                default => __('Cambia las etiquetas del chat: pone :add y quita :remove', ['add' => $labels('add'), 'remove' => $labels('remove')]),
            },
            NodeTypes::CHAT_NOTE => __('Deja una nota en el chat para el equipo'),
            default => ($c['mode'] ?? 'auto') === 'off' ? __('Pausa la IA en ese chat') : __('Prende la IA en ese chat'),
        };
    }
}
