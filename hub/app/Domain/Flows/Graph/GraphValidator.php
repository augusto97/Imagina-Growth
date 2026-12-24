<?php

declare(strict_types=1);

namespace App\Domain\Flows\Graph;

use App\Domain\Bookings\Models\BookingService;
use App\Domain\Commerce\Coupons\NeedRule;
use App\Domain\Flows\Engine\Handlers\ChatReplyHandler;
use App\Domain\Flows\Engine\Handlers\SendPushHandler;
use App\Domain\Flows\Says\FlowPhrases;
use App\Domain\Flows\Support\FlowDates;
use App\Domain\Flows\Support\FlowGone;
use App\Domain\Flows\Support\TemplateRef;
use App\Domain\Flows\Support\TriggerData;
use App\Domain\Flows\Watches\WatchRule;
use App\Domain\Inbox\Says\Phrase;
use App\Domain\Inbox\Says\PhraseList;
use App\Domain\Inbox\Support\QuickReplyContent;
use App\Domain\Messaging\Push\PushPayload;
use App\Domain\Quotes\Models\QuoteCalculator;
use App\Domain\Segments\Definition\DefinitionValidator;
use App\Domain\Segments\Definition\InvalidDefinition;
use App\Domain\Services\Leads\Close\LostReasons;
use App\Domain\Services\Leads\Models\LeadQualificationSet;
use App\Domain\Services\Leads\Support\LeadDefaults;
use App\Domain\Templates\Liquid\LiquidSandbox;
use App\Domain\Templates\Models\Template;
use App\Domain\Templates\Support\TemplateChecks;
use App\Domain\Templates\Support\TemplateNeeds;
use App\Domain\Workspaces\Models\User;
use App\Domain\Workspaces\Models\Workspace;
use App\Ingest\Schema\SchemaRegistry;
use App\Support\Ids\PrefixedId;
use App\Support\Net\SafeUrl;
use App\Support\Text\PendingMarks;
use Illuminate\Support\Facades\DB;

/**
 * Valida el grafo antes de publicar (hub/CLAUDE.md §7): un solo disparador,
 * todo conectado, sin ciclos sin espera, ramas válidas para cada tipo, nodos
 * de envío con plantilla y configuración correcta en cada nodo. Devuelve los
 * errores por ID de nodo ('' = el flujo completo); vacío = publicable.
 */
final class GraphValidator
{
    public const MAX_NODES = 100;

    private const ID = '/^[A-Za-z0-9_-]{1,32}$/';

    /** @var array<string, list<string>> */
    private array $errors = [];

    /** @var array<string, string> la plantilla de cada paso de envío que tiene una */
    private array $templates = [];

    public function __construct(
        private readonly SchemaRegistry $schemas,
        private readonly DefinitionValidator $definitions,
        private readonly PhraseList $phrases,
    ) {}

    /**
     * @param  array<string, mixed>|null  $trigger  cómo empieza (0.84.0): con él se revisa que cada mensaje tenga los datos que muestra
     * @return array<string, list<string>>
     */
    public function validate(Graph $graph, string $workspaceId, ?array $trigger = null): array
    {
        $this->errors = [];
        $this->templates = [];
        if (count($graph->nodes) > self::MAX_NODES) {
            $this->add('', __('Una automatización puede tener hasta :max pasos.', ['max' => self::MAX_NODES]));
        }
        $triggers = $graph->nodesOfType(NodeTypes::TRIGGER);
        if (count($triggers) !== 1) {
            $this->add('', __('Una automatización tiene un solo comienzo.'));
        }
        if (count($graph->nodes) <= 1) {
            $this->add('', __('Agrega al menos un paso.'));
        }

        foreach ($graph->nodes as $id => $node) {
            if (preg_match(self::ID, $id) !== 1) {
                $this->add($id, __('Este paso no se reconoce: quítalo y agrégalo otra vez.'));
            }
            if (! NodeTypes::exists($node['type'])) {
                $this->add($id, __('Este paso ya no existe: quítalo.'));

                continue;
            }
            $this->config($id, $node['type'], $node['config'], $workspaceId);
            if (($missing = PendingMarks::message($node['config'])) !== null) {
                $this->add($id, $missing); // llegó de otro negocio y falta lo de este (0.94.0)
            }
        }

        $this->edges($graph);
        $this->reachability($graph);
        $this->cycles($graph);
        foreach (NoCouponPath::blocked($graph, $workspaceId, $this->templates) as $node) {
            $this->add($node, __('«:name» muestra el cupón y a quien compra sin descuento no se le da. Conecta la salida «Si compra sin descuento» del paso «Cupón» con otro mensaje de WhatsApp, sin cupón.',
                ['name' => (string) DB::table('templates')->where('workspace_id', $workspaceId)->where('id', $this->templates[$node])->value('name')]));
        }
        if ($trigger !== null) {
            if (($trigger['type'] ?? null) === null) {
                $this->add((string) ($triggers[0]['id'] ?? ''), __('Elige cuándo empieza.'));
            }
            // «Cuando algo no pasa» (0.93.0) con un equipo, un servicio o una etapa que borraron después: no entraría nadie.
            $workspace = ($trigger['type'] ?? null) === WatchRule::TYPE ? Workspace::query()->find($workspaceId) : null;
            $gone = $workspace !== null ? FlowGone::problem($workspace, $trigger) : null;
            if ($gone !== null) {
                $this->add((string) ($triggers[0]['id'] ?? ''), $gone);
            }
            $this->messageData($graph, $workspaceId, $trigger);
        }

        return $this->errors;
    }

    /**
     * Un mensaje que muestra un carrito, un pedido o un cupón en una automatización que no los tiene (0.84.0): WhatsApp no acepta
     * datos vacíos y un correo salía con huecos. Antes decía «Listo para publicar» y no le llegaba a nadie.
     *
     * @param  array<string, mixed>  $trigger
     */
    private function messageData(Graph $graph, string $workspaceId, array $trigger): void
    {
        $needs = $this->templates === [] ? [] : TemplateNeeds::forWorkspace($workspaceId, array_values(array_unique($this->templates)));
        foreach ($this->templates as $node => $template) {
            $missing = TriggerData::missing($needs[$template]['needs'] ?? [], $trigger, $graph, (string) $node);
            if ($missing === []) {
                continue;
            }
            $name = (string) DB::table('templates')->where('workspace_id', $workspaceId)->where('id', $template)->value('name');
            $this->add((string) $node, $missing === ['cupon']
                ? __('«:name» muestra un cupón y antes de este paso no se crea ninguno. Agrega un paso «Cupón» antes o elige otro mensaje.', ['name' => $name])
                : __('«:name» necesita :data, y esta automatización no lo tiene por cómo empieza. Elige otro mensaje o cambia «Cuándo empieza».', ['name' => $name, 'data' => TemplateNeeds::words($missing)]));
        }
    }

    private function add(string $node, string $message): void
    {
        if (! in_array($message, $this->errors[$node] ?? [], true)) {
            $this->errors[$node][] = $message;
        }
    }

    private function edges(Graph $graph): void
    {
        $seen = [];
        foreach ($graph->edges as $edge) {
            $from = $graph->node($edge['from']);
            $to = $graph->node($edge['to']);
            if ($from === null || $to === null) {
                $this->add($edge['from'], __('Una conexión apunta a un paso que no existe.'));

                continue;
            }
            if ($to['type'] === NodeTypes::TRIGGER) {
                $this->add($edge['to'], __('Ningún paso puede volver al comienzo.'));
            }
            if ($edge['from'] === $edge['to']) {
                $this->add($edge['from'], __('Un paso no puede conectarse consigo mismo.'));
            }
            if (! NodeTypes::exists($from['type'])) {
                continue;
            }
            $valid = NodeTypes::branches($from['type'], $from['config']);
            if ($valid === []) {
                $this->add($edge['from'], __('«Terminar» es el final: no puede tener pasos después.'));
            } elseif (! in_array($edge['branch'], $valid, true)) {
                $this->add($edge['from'], __('Este paso no tiene la salida «:b»: vuelve a conectarlo.', ['b' => $edge['branch'] ?? __('siguiente')]));
            }
            $key = $edge['from'].'|'.($edge['branch'] ?? '');
            if (isset($seen[$key])) {
                $this->add($edge['from'], __('Cada salida de un paso puede ir a un solo paso.'));
            }
            $seen[$key] = true;
        }
        $trigger = $graph->triggerId();
        if ($trigger !== null && count($graph->nodes) > 1 && $graph->next($trigger) === null) {
            $this->add($trigger, __('Conecta «Cuándo empieza» con el primer paso.'));
        }
    }

    private function reachability(Graph $graph): void
    {
        $start = $graph->triggerId();
        if ($start === null) {
            return;
        }
        $seen = [$start => true];
        $queue = [$start];
        while ($queue !== []) {
            $id = array_shift($queue);
            foreach ($graph->outgoing($id) as $edge) {
                if (! isset($seen[$edge['to']]) && $graph->node($edge['to']) !== null) {
                    $seen[$edge['to']] = true;
                    $queue[] = $edge['to'];
                }
            }
        }
        foreach (array_keys($graph->nodes) as $id) {
            if (! isset($seen[$id])) {
                $this->add($id, __('Este paso está suelto: conéctalo o quítalo.'));
            }
        }
    }

    /** Un ciclo solo se permite si pasa por una espera (si no, giraría sin parar). */
    private function cycles(Graph $graph): void
    {
        $state = [];
        $stack = [];
        $visit = function (string $id) use (&$visit, &$state, &$stack, $graph): void {
            $state[$id] = 1;
            $stack[] = $id;
            foreach ($graph->outgoing($id) as $edge) {
                $to = $edge['to'];
                if ($graph->node($to) === null) {
                    continue;
                }
                if (($state[$to] ?? 0) === 1) {
                    $cycle = array_slice($stack, (int) array_search($to, $stack, true));
                    $hasWait = false;
                    foreach ($cycle as $n) {
                        if (in_array($graph->node($n)['type'] ?? '', NodeTypes::WAITS, true)) {
                            $hasWait = true;
                        }
                    }
                    if (! $hasWait) {
                        $this->add($to, __('Este recorrido se repite sin ninguna espera: agrega una antes de volver.'));
                    }
                } elseif (($state[$to] ?? 0) === 0) {
                    $visit($to);
                }
            }
            array_pop($stack);
            $state[$id] = 2;
        };
        foreach (array_keys($graph->nodes) as $id) {
            if (($state[$id] ?? 0) === 0) {
                $visit($id);
            }
        }
    }

    /** @param array<string, mixed> $c */
    private function config(string $id, string $type, array $c, string $workspaceId): void
    {
        match ($type) {
            NodeTypes::WAIT => $this->waitConfig($id, $c),
            NodeTypes::WAIT_EVENT => $this->waitEventConfig($id, $c),
            NodeTypes::CONDITION => $this->conditionConfig($id, $c, $workspaceId),
            NodeTypes::AB_SPLIT => $this->abConfig($id, $c),
            NodeTypes::CHANNEL_SPLIT => $this->channelSplitConfig($id, $c),
            NodeTypes::SEND_WHATSAPP, NodeTypes::SEND_EMAIL, NodeTypes::SEND_SMS => $this->sendConfig($id, (string) NodeTypes::channelOf($type), $c, $workspaceId),
            NodeTypes::COUPON => $this->couponConfig($id, $c),
            NodeTypes::TAG => $this->tagConfig($id, $c),
            NodeTypes::UPDATE_ATTRIBUTE => $this->attributeConfig($id, $c),
            NodeTypes::NOTIFY_TEAM => $this->notifyConfig($id, $c, $workspaceId),
            NodeTypes::WEBHOOK => $this->webhookConfig($id, $c),
            NodeTypes::GIVE_POINTS => $this->givePointsConfig($id, $c),
            NodeTypes::GIVE_WALLET => $this->giveWalletConfig($id, $c),
            NodeTypes::CRM_TASK => $this->crmTaskConfig($id, $c, $workspaceId),
            NodeTypes::ASSIGN_AGENT => $this->assignConfig($id, $c, $workspaceId),
            NodeTypes::LEAD_STAGE => $this->leadStageConfig($id, $c, $workspaceId),
            NodeTypes::LEAD_FOLLOWUP => $this->followUpConfig($id, $c, $workspaceId),
            NodeTypes::AI_REACTIVATE => $this->reactivateConfig($id, $c, $workspaceId),
            NodeTypes::CHAT_REPLY => $this->chatReplyConfig($id, $c),
            NodeTypes::CHAT_FORM => $this->chatFormConfig($id, $c, $workspaceId),
            NodeTypes::SEND_PUSH => $this->pushConfig($id, $c),
            NodeTypes::CHAT_CLOSE, NodeTypes::CHAT_PENDING, NodeTypes::CHAT_LABEL, NodeTypes::CHAT_NOTE, NodeTypes::CHAT_AI => $this->chatStepConfig($id, $type, $c, $workspaceId),
            default => null,
        };
    }

    /**
     * «Responder en el chat» (0.53.0): un texto de hasta `ChatReplyHandler::TEXT_MAX` con las variables de una respuesta rápida.
     *
     * @param  array<string, mixed>  $c
     */
    private function chatReplyConfig(string $id, array $c): void
    {
        $text = trim((string) ($c['text'] ?? ''));
        if ($text === '' || mb_strlen($text) > ChatReplyHandler::TEXT_MAX) {
            $this->add($id, __('Escribe la respuesta (máximo :max caracteres).', ['max' => ChatReplyHandler::TEXT_MAX]));

            return;
        }
        $unknown = QuickReplyContent::unknown($text);
        if ($unknown !== []) {
            $this->add($id, __('La respuesta usa datos que no existen aquí: :vars.', ['vars' => implode(', ', $unknown)]));
        }
    }

    /** @param array<string, mixed> $c */
    private function chatStepConfig(string $id, string $type, array $c, string $workspaceId): void
    {
        $problem = ChatStepRules::problem($type, $c, $workspaceId);
        if ($problem !== null) {
            $this->add($id, $problem);
        }
    }

    /**
     * «Enviar un formulario» (0.81.0): el tipo y un servicio, cotizador o juego de preguntas activo de este negocio.
     *
     * @param  array<string, mixed>  $c
     */
    private function chatFormConfig(string $id, array $c, string $workspaceId): void
    {
        [$model, $active] = match ($c['form'] ?? null) {
            'booking' => [BookingService::class, ['active' => true]],
            'quote' => [QuoteCalculator::class, ['status' => 'active']],
            'qualify' => [LeadQualificationSet::class, ['active' => true]],
            default => [null, []],
        };
        $source = $model !== null && is_string($c['source_id'] ?? null) ? PrefixedId::decode($model::ID_PREFIX, $c['source_id']) : null;
        if ($model === null || $source === null) {
            $this->add($id, __('Elige el formulario.'));
        } elseif (! $model::query()->withoutGlobalScopes()->where('workspace_id', $workspaceId)->where($active)->whereKey($source)->exists()) {
            $this->add($id, __('Ese formulario ya no está disponible. Elige otro.'));
        }
    }

    /**
     * «Aviso del navegador» (0.57.0): título (hasta 60) y texto (hasta 140) con las variables del aviso y a dónde lleva;
     * con `link = url`, una https pública.
     *
     * @param  array<string, mixed>  $c
     */
    private function pushConfig(string $id, array $c): void
    {
        $title = trim((string) ($c['title'] ?? ''));
        $body = trim((string) ($c['body'] ?? ''));
        if ($title === '' || mb_strlen($title) > PushPayload::TITLE_MAX) {
            $this->add($id, __('Escribe el título del aviso (máximo :max caracteres).', ['max' => PushPayload::TITLE_MAX]));
        }
        if ($body === '' || mb_strlen($body) > PushPayload::BODY_MAX) {
            $this->add($id, __('Escribe el texto del aviso (máximo :max caracteres).', ['max' => PushPayload::BODY_MAX]));
        }
        $unknown = SendPushHandler::unknown($title.' '.$body);
        if ($unknown !== []) {
            $this->add($id, __('El aviso usa datos que no existen aquí: :vars.', ['vars' => implode(', ', $unknown)]));
        }
        foreach ([$title, $body] as $text) {
            $error = $text !== '' ? app(LiquidSandbox::class)->syntaxError($text) : null;
            if ($error !== null) {
                $this->add($id, $error);

                break;
            }
        }
        $link = $c['link'] ?? null;
        if (! in_array($link, SendPushHandler::LINKS, true)) {
            $this->add($id, __('Elige a dónde lleva el aviso: el carrito, el producto, la tienda o una dirección.'));
        } elseif ($link === 'url') {
            $url = trim((string) ($c['url'] ?? ''));
            if (filter_var($url, FILTER_VALIDATE_URL) === false || ! str_starts_with(strtolower($url), 'https://')) {
                $this->add($id, __('Escribe la dirección completa, con https://.'));
            } elseif (($problem = SafeUrl::problem($url)) !== null) {
                $this->add($id, $problem);
            }
        }
    }

    /** @param array<string, mixed> $c */
    private function crmTaskConfig(string $id, array $c, string $workspaceId): void
    {
        $title = trim((string) ($c['title'] ?? ''));
        if ($title === '' || mb_strlen($title) > 160) {
            $this->add($id, __('Escribe la tarea (máximo 160 caracteres).'));
        }
        if (! in_array($c['kind'] ?? 'task', ['task', 'call'], true)) {
            $this->add($id, __('La tarea es una tarea o una llamada.'));
        }
        $due = $c['due_in'] ?? null;
        if ($due !== null && ((Durations::seconds($due) ?? PHP_INT_MAX) > 90 * 86400)) {
            $this->add($id, __('La tarea debe vencer entre 1 minuto y 90 días después.'));
        }
        $this->assigneeConfig($id, (string) ($c['assign'] ?? 'lead_owner'), ['lead_owner', 'user'], $c['user_id'] ?? null, $workspaceId);
    }

    /** @param array<string, mixed> $c */
    private function assignConfig(string $id, array $c, string $workspaceId): void
    {
        // «team» y «other» (0.93.0): a un equipo de la bandeja y a otra persona disponible.
        $this->assigneeConfig($id, (string) ($c['mode'] ?? 'auto'), ['auto', 'user', 'team', 'other'], $c['user_id'] ?? null, $workspaceId);
        if (($c['mode'] ?? 'auto') === 'team' && ChatStepRules::team($c['team_id'] ?? null, $workspaceId) === null) {
            $this->add($id, __('Elige un equipo de tu bandeja.'));
        }
    }

    /** @param list<string> $modes */
    private function assigneeConfig(string $id, string $mode, array $modes, mixed $userId, string $workspaceId): void
    {
        if (! in_array($mode, $modes, true)) {
            $this->add($id, __('Elige a quién se asigna.'));

            return;
        }
        if ($mode !== 'user') {
            return;
        }
        $user = PrefixedId::decode(User::ID_PREFIX, is_string($userId) ? $userId : null);
        if ($user === null || ! DB::table('workspace_user')->where('workspace_id', $workspaceId)->where('user_id', $user)->exists()) {
            $this->add($id, __('Elige una persona del equipo.'));
        }
    }

    /** @param array<string, mixed> $c */
    private function leadStageConfig(string $id, array $c, string $workspaceId): void
    {
        $stage = $c['stage'] ?? null;
        $exists = false;
        if (is_string($stage) && $stage !== '') {
            foreach (DB::table('lead_pipelines')->where('workspace_id', $workspaceId)->pluck('stages') as $raw) {
                foreach ((array) json_decode((string) $raw, true) as $s) {
                    $exists = $exists || (is_array($s) && ($s['key'] ?? null) === $stage);
                }
            }
            // Sin pipelines todavía, vale una etapa del pipeline simple (se crea con el primer lead).
            $exists = $exists || in_array($stage, array_column(LeadDefaults::STAGES, 'key'), true);
        }
        if (! $exists) {
            $this->add($id, __('Elige una etapa de tus embudos.'));
        }
        if (mb_strlen((string) ($c['lost_reason'] ?? '')) > 120) {
            $this->add($id, __('El motivo de pérdida tiene máximo 120 caracteres.'));
        }
        // Un motivo que se quitó de la lista sigue valiendo (el lead queda con él); uno que nunca existió, no.
        $key = $c['lost_reason_key'] ?? null;
        if ($key !== null && $key !== '' && (! is_string($key) || ! LostReasons::for($workspaceId)->has($key))) {
            $this->add($id, __('Ese motivo ya no está en tu lista: elige otro.'));
        }
    }

    /** @param array<string, mixed> $c */
    private function followUpConfig(string $id, array $c, string $workspaceId): void
    {
        $channels = (array) ($c['channels'] ?? ['whatsapp', 'email']);
        if ($channels === [] || array_diff($channels, ['whatsapp', 'email']) !== [] || count(array_unique($channels)) !== count($channels)) {
            $this->add($id, __('Elige por qué canales sale el seguimiento: WhatsApp, correo o los dos.'));
        }
        $template = $c['template_id'] ?? null;
        if (is_string($template) && $template !== '') {
            $issue = TemplateRef::whatsappIssue($workspaceId, $template, null);
            if (TemplateRef::resolve($workspaceId, 'whatsapp', $template, null) === null) {
                $this->add($id, __('Esa plantilla de WhatsApp no existe.'));
            } elseif ($issue !== null) {
                $this->add($id, $issue);
            }
        }
        $step = $c['step'] ?? 1;
        if (! is_int($step) || $step < 1 || $step > 10) {
            $this->add($id, __('Indica qué número de seguimiento es (1 a 10).'));
        }
    }

    /** @param array<string, mixed> $c */
    private function reactivateConfig(string $id, array $c, string $workspaceId): void
    {
        $channels = (array) ($c['channels'] ?? ['whatsapp', 'email']);
        if ($channels === [] || array_diff($channels, ['whatsapp', 'email']) !== [] || count(array_unique($channels)) !== count($channels)) {
            $this->add($id, __('Elige por qué canales sale el mensaje: WhatsApp, correo o los dos.'));
        }
        $template = $c['template_id'] ?? null;
        if (is_string($template) && $template !== '') {
            $found = TemplateRef::resolve($workspaceId, 'whatsapp', $template, null);
            // Fuera de la ventana de 24 h el mensaje es una plantilla de marketing: no se disfraza de utilidad.
            if ($found === null || DB::table('templates')->where('workspace_id', $workspaceId)->where('id', $found)->value('category') !== 'marketing') {
                $this->add($id, __('Elige una plantilla de WhatsApp de marketing aprobada.'));
            } elseif (($issue = TemplateRef::whatsappIssue($workspaceId, $template, null)) !== null) {
                // «Aprobada» de verdad: la de Meta enlazada, no solo que exista (revisión E4).
                $this->add($id, $issue);
            }
        }
        if (mb_strlen(trim((string) ($c['offer'] ?? ''))) > 200) {
            $this->add($id, __('La oferta tiene máximo 200 caracteres.'));
        }
        $days = $c['lookback_days'] ?? 365;
        if (! is_int($days) || $days < 7 || $days > 730) {
            $this->add($id, __('La última conversación se busca entre 7 y 730 días atrás.'));
        }
    }

    /** @param array<string, mixed> $c */
    private function givePointsConfig(string $id, array $c): void
    {
        $points = $c['points'] ?? null;
        if (! is_numeric($points) || (int) $points != $points || (int) $points < 1 || (int) $points > 100000) {
            $this->add($id, __('Indica cuántos puntos dar (entre 1 y 100.000).'));
        }
    }

    /** @param array<string, mixed> $c */
    private function giveWalletConfig(string $id, array $c): void
    {
        $amount = $c['amount'] ?? null;
        if (! is_numeric($amount) || (float) $amount <= 0 || (float) $amount > 100000000) {
            $this->add($id, __('Indica el monto de saldo a favor que se da.'));
        }
    }

    /** @param array<string, mixed> $c */
    private function waitConfig(string $id, array $c): void
    {
        if (($c['mode'] ?? 'duration') === 'until_date') {
            $problem = FlowDates::invalid($c);
            if ($problem !== null) {
                $this->add($id, $problem);
            } elseif (! in_array($c['if_past'] ?? 'continue', ['continue', 'exit'], true)) {
                $this->add($id, __('Elige qué pasa si la fecha ya pasó: seguir o salir.'));
            }

            return;
        }
        if (($c['mode'] ?? 'duration') === 'until_time') {
            $hour = $c['hour'] ?? null;
            $days = (array) ($c['weekdays'] ?? [1, 2, 3, 4, 5, 6, 7]);
            if (! is_int($hour) || $hour < 0 || $hour > 23 || $days === [] || array_diff($days, [1, 2, 3, 4, 5, 6, 7]) !== []) {
                $this->add($id, __('Elige una hora (0 a 23) y al menos un día de la semana.'));
            }

            return;
        }
        if (Durations::seconds($c['duration'] ?? null) === null) {
            $this->add($id, __('La espera debe durar entre 1 minuto y 365 días.'));
        }
    }

    /** @param array<string, mixed> $c */
    private function waitEventConfig(string $id, array $c): void
    {
        $event = $c['event'] ?? null;
        if (! is_string($event) || ! $this->schemas->isKnownEvent($event)) {
            $this->add($id, __('Elige el evento que se espera.'));
        }
        $timeout = Durations::seconds($c['timeout'] ?? null);
        if ($timeout === null || $timeout > 90 * 86400) {
            $this->add($id, __('El tiempo máximo de espera debe estar entre 1 minuto y 90 días.'));
        }
        if (! Filters::valid((array) ($c['filters'] ?? []))) {
            $this->add($id, __('Los filtros del evento no son válidos.'));
        }
    }

    /** @param array<string, mixed> $c */
    private function conditionConfig(string $id, array $c, string $workspaceId): void
    {
        if (($c['mode'] ?? 'segment') === FlowPhrases::TYPE) {
            $problem = $this->phrases->problem($workspaceId, Phrase::clean($c['phrase'] ?? null));
            if ($problem !== null) {
                $this->add($id, $problem);
            }

            return;
        }
        if (($c['mode'] ?? 'segment') === 'date') {
            $problem = FlowDates::invalid($c + ['direction' => 'before']);
            if ($problem !== null) {
                $this->add($id, $problem);
            } elseif (Durations::seconds($c['offset'] ?? null) === null) {
                $this->add($id, __('Indica cuánto debe faltar (entre 1 minuto y 365 días).'));
            }

            return;
        }
        if (($c['mode'] ?? 'segment') === 'context') {
            if (! Filters::valid([['prop' => $c['path'] ?? '', 'operator' => $c['operator'] ?? '', 'value' => $c['value'] ?? null]])) {
                $this->add($id, __('Completa la pregunta: qué dato se mira y con qué se compara.'));
            }

            return;
        }
        try {
            $this->definitions->validate((array) ($c['definition'] ?? []));
        } catch (InvalidDefinition $e) {
            $this->add($id, $e->getMessage());
        }
    }

    /** @param array<string, mixed> $c */
    private function abConfig(string $id, array $c): void
    {
        $variants = (array) ($c['variants'] ?? []);
        $keys = array_map(fn ($v) => is_array($v) ? ($v['key'] ?? null) : null, $variants);
        $sum = array_sum(array_map(fn ($v) => is_array($v) ? (int) ($v['weight'] ?? 0) : 0, $variants));
        if (count($variants) < 2 || count($variants) > 4 || array_diff($keys, NodeTypes::AB_KEYS) !== [] || count(array_unique($keys)) !== count($keys) || $sum !== 100) {
            $this->add($id, __('La prueba A/B necesita de 2 a 4 versiones que sumen 100 %.'));
        }
    }

    /** @param array<string, mixed> $c */
    private function channelSplitConfig(string $id, array $c): void
    {
        $channels = (array) ($c['channels'] ?? []);
        if ($channels === [] || array_diff($channels, NodeTypes::CHANNELS) !== [] || count(array_unique($channels)) !== count($channels)) {
            $this->add($id, __('Elige los canales en el orden en que se intentan.'));
        }
    }

    /** @param array<string, mixed> $c */
    private function sendConfig(string $id, string $channel, array $c, string $workspaceId): void
    {
        $template = TemplateRef::resolve($workspaceId, $channel, $c['template_id'] ?? null, $c['template_key'] ?? null);
        if ($template !== null) {
            $this->templates[$id] = $template;
        }
        $issue = $channel === 'whatsapp' ? TemplateRef::whatsappIssue($workspaceId, $c['template_id'] ?? null, $c['template_key'] ?? null, $c['channel_account_id'] ?? null) : null;
        if ($issue !== null) {
            // Pendiente, rechazada o pausada en Meta: activo, cada envío quedaba `template_error` (revisión E4).
            $this->add($id, $issue);
        } elseif ($template === null) {
            $this->add($id, __('Elige una plantilla de :channel para este envío.', ['channel' => match ($channel) {
                'whatsapp' => 'WhatsApp', 'sms' => 'SMS', default => __('correo'),
            }]));
        } else {
            // Un correo sin asunto o vacío, o un SMS sin cómo darse de baja, se publicaba y salía así (0.78.0).
            $model = Template::query()->find($template);
            $workspace = Workspace::query()->find($workspaceId);
            if ($model !== null && $workspace !== null) {
                foreach (TemplateChecks::blockers($model, $workspace) as $check) {
                    $this->add($id, __('«:name»: :problem', ['name' => $model->name, 'problem' => $check['message']]));
                }
            }
        }
        $kind = $c['kind'] ?? 'marketing';
        if (! in_array($kind, ['marketing', 'utility', 'transactional'], true)) {
            $this->add($id, __('Tipo de mensaje no válido.'));
        } elseif ($kind !== 'marketing' && mb_strlen(trim((string) ($c['reclassify_reason'] ?? ''))) < 10) {
            // cumplimiento.md §4.1: lo ambiguo es marketing; reclasificarlo exige una justificación.
            $this->add($id, __('Explica por qué este mensaje no es de marketing (mínimo 10 caracteres).'));
        }
    }

    /** @param array<string, mixed> $c */
    private function couponConfig(string $id, array $c): void
    {
        $kind = $c['kind'] ?? null;
        $amount = (float) ($c['amount'] ?? 0);
        $days = (int) ($c['expires_in_days'] ?? 0);
        if (! in_array($kind, ['percent', 'fixed_cart', 'free_shipping'], true)) {
            $this->add($id, __('Elige el tipo de cupón.'));
        } elseif ($kind !== 'free_shipping' && ($amount <= 0 || ($kind === 'percent' && $amount > 100))) {
            $this->add($id, __('El descuento debe ser mayor que 0 (y un porcentaje, como máximo 100).'));
        }
        if ($days < 1 || $days > 90) {
            $this->add($id, __('El cupón debe vencer entre 1 y 90 días después.'));
        }
        // «Solo para quien lo necesita» (0.94.0).
        if (isset($c['need']) && ! NeedRule::valid($c['need'])) {
            $this->add($id, __('Elige otra vez quién compra sin descuento.'));
        }
    }

    /** @param array<string, mixed> $c */
    private function tagConfig(string $id, array $c): void
    {
        $tags = [...(array) ($c['add'] ?? []), ...(array) ($c['remove'] ?? [])];
        if ($tags === [] || array_filter($tags, fn ($t) => ! is_string($t) || trim($t) === '' || mb_strlen($t) > 40) !== []) {
            $this->add($id, __('Escribe al menos una etiqueta (máximo 40 caracteres cada una).'));
        }
    }

    /** @param array<string, mixed> $c */
    private function attributeConfig(string $id, array $c): void
    {
        if (preg_match('/^[a-z][a-z0-9_]{0,39}$/', (string) ($c['key'] ?? '')) !== 1 || ! (is_scalar($c['value'] ?? null) || ($c['value'] ?? null) === null)) {
            $this->add($id, __('Elige qué dato se guarda y su valor.'));
        }
    }

    /** @param array<string, mixed> $c */
    private function notifyConfig(string $id, array $c, string $workspaceId): void
    {
        $channel = $c['channel'] ?? 'email';
        if (! in_array($channel, ['email', 'whatsapp'], true)) {
            $this->add($id, __('El aviso al equipo va por correo o WhatsApp.'));

            return;
        }
        $recipients = (array) ($c['recipients'] ?? []);
        if ($recipients === [] && ($c['to_owners'] ?? true) !== true) {
            $this->add($id, __('Elige a quién avisar.'));
        }
        if ($channel === 'whatsapp' && $recipients === []) {
            $this->add($id, __('Para avisar por WhatsApp escribe los números del equipo.'));
        }
        $text = trim((string) ($c['message'] ?? ''));
        if ($text === '' || mb_strlen($text) > 500) {
            $this->add($id, __('Escribe el aviso (máximo 500 caracteres).'));
        }
        $issue = $channel === 'whatsapp' ? TemplateRef::whatsappIssue($workspaceId, $c['template_id'] ?? null, $c['template_key'] ?? TemplateRef::TEAM_ALERT) : null;
        if ($issue !== null) {
            $this->add($id, $issue);
        } elseif (TemplateRef::resolve($workspaceId, (string) $channel, $c['template_id'] ?? null, $c['template_key'] ?? TemplateRef::TEAM_ALERT) === null) {
            $this->add($id, __('Falta el correo de aviso al equipo de la biblioteca: vuelve a crear la automatización desde la biblioteca o elige otra plantilla.'));
        }
    }

    /** @param array<string, mixed> $c */
    private function webhookConfig(string $id, array $c): void
    {
        $url = (string) ($c['url'] ?? '');
        $secureOnly = ! app()->environment('local', 'testing');
        if (filter_var($url, FILTER_VALIDATE_URL) === false || ($secureOnly && ! str_starts_with($url, 'https://'))) {
            $this->add($id, __('Escribe la dirección completa, con https://.'));
        } elseif (($problem = SafeUrl::problem($url)) !== null) {
            $this->add($id, $problem);
        }
    }
}
