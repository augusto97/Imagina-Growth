<?php

declare(strict_types=1);

namespace App\Domain\Home\Queries;

use App\Analytics\Semantic\HistoryStart;
use App\Analytics\Semantic\MetricQueryRunner;
use App\Domain\Agency\Queries\MoneyGenerated;
use App\Domain\Contacts\Models\Contact;
use App\Domain\Home\Support\NightShift;
use App\Domain\Home\Support\TimeSaved;
use App\Domain\Inbox\Queries\InboxQuery;
use App\Domain\Inbox\Support\WaitingChats;
use App\Domain\Intelligence\Ai\Agent\Models\AgentLesson;
use App\Domain\Intelligence\Ai\Agent\Models\AgentProfile;
use App\Domain\Intelligence\Ai\Agent\Models\AgentProposal;
use App\Domain\Intelligence\Ai\Agent\Models\AgentQuestion;
use App\Domain\Intelligence\Ai\Agent\Models\AgentSettings;
use App\Domain\Intelligence\Ai\Agent\Models\AgentTurn;
use App\Domain\Intelligence\Ai\Agent\Queries\AgentPerformance;
use App\Domain\Intelligence\Ai\Agent\Support\ActionHealth;
use App\Domain\Intelligence\Ai\Agent\Support\AgentConfig;
use App\Domain\Intelligence\Ai\Support\AiAvailability;
use App\Domain\Knowledge\Models\KnowledgeGap;
use App\Domain\Messaging\Models\Conversation;
use App\Domain\Messaging\Queries\LastInbound;
use App\Domain\Strategies\Support\StrategyContext;
use App\Domain\Workspaces\Models\User;
use App\Domain\Workspaces\Models\Workspace;
use App\Domain\Workspaces\Support\BusinessHours;
use Carbon\CarbonImmutable;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

/**
 * Lo de conversaciones del Inicio (0.15.0 «Enfoque», docs/diseno/enfoque-v3.md §4 y la investigación de competencia):
 *
 * - `conversations`: quién espera a una persona (los 3 que más llevan esperando, con «Atender»), lo que la IA atendió
 *   hoy y resolvió sola, las **ventas desde conversaciones** del mes (MoneyGenerated::fromConversations) junto a las
 *   ventas totales, partidas en IA, equipo y leads ganados por chat, con «Cómo lo contamos»; el embudo corto del mes
 *   (chats → los atendió la IA → resolvió sola → compraron → dinero); el tiempo que ahorró la IA con su supuesto a la
 *   vista; y, en servicios, los leads nuevos y las citas de hoy.
 * - `away` («Mientras no estabas»): lo mismo desde la visita anterior de la persona al Inicio.
 * - `agent_needs`: lo que espera en «Por revisar» del estudio.
 * - `first_week`: «La primera semana de tu agente» (en un canal, ficha que cubre los temas, 10 chats revisados).
 * - `alerts`: lo que frena ventas (WhatsApp caído, plantillas rechazadas, tope de IA).
 *
 * Solo hechos calculados (principio 6). Consultas en lote: ninguna por fila.
 */
final class HomeConversations
{
    public const TOP_WAITING = 3;

    /** Chats revisados para dar por buena la primera semana (como la puesta en marcha de Gorgias). */
    public const FIRST_WEEK_REVIEWS = 10;

    /** Una visita nueva al Inicio empieza si pasó este tiempo desde la anterior. */
    public const AWAY_GAP_MINUTES = 30;

    public const AWAY_MAX_DAYS = 7;

    /** Los temas de la ficha que conviene tener por tipo de negocio (`AgentSettings::PROFILE_KEYS`). */
    public const PROFILE_TOPICS = [
        'store' => ['about', 'offer', 'shipping', 'payment_methods', 'hours'],
        'services' => ['about', 'offer', 'hours', 'contact', 'payment_methods'],
    ];

    public function __construct(
        private readonly MoneyGenerated $money,
        private readonly AgentPerformance $performance,
        private readonly AiAvailability $availability,
    ) {}

    /**
     * `$names` es si quien mira puede ver los contactos (`viewAllContacts`): sin ese permiso, «Esperan respuesta» trae cuántos
     * son y desde cuándo, sin nombres ni chats; `$texts`, si además puede leer los chats (`useInbox`) y ve lo último que
     * escribió cada persona (0.84.0).
     *
     * @return array<string, mixed>
     */
    public function conversations(Workspace $workspace, StrategyContext $ctx, string $tz, bool $names, bool $texts = false): array
    {
        $now = CarbonImmutable::now($tz);
        $today = $now->startOfDay();
        [$monthFrom] = MoneyGenerated::month($workspace);
        [$prevFrom, $prevTo] = MoneyGenerated::sameStretchLastMonth($workspace, $now);
        $settings = AgentSettings::current($workspace->id);
        $agentOn = $settings->enabled && $settings->default_mode !== 'off';
        // Sin la IA disponible el agente prendido no responde (0.26.1): no sale como «atiende al instante» y los chats
        // esperan a una persona desde el primer minuto.
        $aiUnavailable = $agentOn ? $this->availability->reason($workspace->id) : null;

        $sales = self::monthSales($workspace, $this->money);
        $previous = MetricQueryRunner::remember($workspace, 'home:conversations-money:'.MoneyGenerated::stretchKey($prevFrom, $prevTo), fn () => $this->money->fromConversations($workspace, $prevFrom, $prevTo));
        $todayAi = $this->performance->counts($today);
        $monthAi = $this->performance->counts($monthFrom);
        $chats = DB::table('conversations')->where('workspace_id', $workspace->id)->where('last_inbound_at', '>=', $monthFrom->utc())->count();
        $total = (float) $sales['total'];
        $prev = HistoryStart::covers(HistoryStart::of($workspace), $prevFrom, $prevTo) ? (float) $previous['total'] : 0.0;
        $type = $ctx->businessType();

        return [
            'available' => $this->live($workspace, $ctx, $chats),
            'channel' => ['connected' => $this->hasConversationChannel($ctx), 'whatsapp' => $ctx->channels()['whatsapp'] ?? null],
            'agent' => ['enabled' => $settings->enabled, 'mode' => $settings->default_mode, 'on' => $agentOn, 'when' => (string) ($settings->attentionRules()['when'] ?? 'always'),
                'ai_unavailable' => $aiUnavailable],
            'waiting' => $this->waiting($workspace, $agentOn && $aiUnavailable === null, $names, $names && $texts),
            'today' => ['attended' => $todayAi['attended'], 'resolved_alone' => $todayAi['alone'], 'replies' => $todayAi['replies']],
            'sales' => self::agentSales($workspace->id, $settings, $sales) + [
                'previous' => ['total' => $previous['total'], 'orders' => $previous['orders'], 'from' => $previous['from'], 'to' => $previous['to']],
                'change_pct' => $prev > 0 ? round(($total - $prev) / $prev * 100, 1) : null,
            ],
            'funnel' => [
                'chats' => $chats,
                'attended' => $monthAi['attended'],
                'resolved_alone' => $monthAi['alone'],
                'bought' => $sales['orders'],
                'revenue' => $sales['total'],
            ],
            'time_saved' => self::timeSaved($workspace->id, $monthAi['replies']),
            'services' => $type === 'services' || $type === 'both' ? [
                'leads_today' => DB::table('leads')->where('workspace_id', $workspace->id)->where('created_at', '>=', $today->utc())->count(),
                'appointments_today' => DB::table('appointments')->where('workspace_id', $workspace->id)
                    ->where('starts_at', '>=', $today->utc())->where('starts_at', '<', $today->addDay()->utc())->where('status', '!=', 'cancelled')->count(),
            ] : null,
        ];
    }

    /** Hay con qué mostrar el bloque de conversaciones: un canal conectado o chats este mes; si no, la invitación a conectar. */
    public function live(Workspace $workspace, StrategyContext $ctx, ?int $chats = null): bool
    {
        return $this->hasConversationChannel($ctx) || ($chats ?? DB::table('conversations')->where('workspace_id', $workspace->id)
            ->where('last_inbound_at', '>=', MoneyGenerated::month($workspace)[0]->utc())->count()) > 0;
    }

    /**
     * Las ventas desde conversaciones del mes en curso (`MoneyGenerated::fromConversations`) con la caché del Inicio: el
     * panel de la agencia (0.31.0, A4) muestra la misma cifra sin calcularla dos veces.
     *
     * @return array<string, mixed>
     */
    public static function monthSales(Workspace $workspace, MoneyGenerated $money): array
    {
        [$from, $to] = MoneyGenerated::month($workspace);

        return MetricQueryRunner::remember($workspace, 'home:conversations-money:'.$from->toDateString(), fn () => $money->fromConversations($workspace, $from, $to));
    }

    /**
     * Varios agentes (0.23.0, docs/diseno/varios-agentes.md §3.7): con agentes publicados además del principal, las ventas
     * de la IA por agente (`agents`: [{key, name, avatar, revenue, orders}], el principal primero y en el orden del equipo);
     * sin agentes, sin la llave.
     *
     * @param  array<string, mixed>  $sales  lo de `MoneyGenerated::fromConversations`
     * @return array<string, mixed>
     */
    private static function agentSales(string $workspaceId, AgentSettings $settings, array $sales): array
    {
        $byKey = (array) ($sales['agents'] ?? []);
        unset($sales['agents']);
        $agents = AgentProfile::publishedFor($workspaceId);
        if ($agents === []) {
            return $sales;
        }
        $zero = ['revenue' => '0.00', 'orders' => 0];
        $sales['agents'] = array_map(fn (array $brief) => $brief + (array) ($byKey[$brief['key']] ?? $zero),
            [AgentConfig::mainBrief($settings), ...array_map(fn (AgentProfile $a) => $a->brief(), $agents)]);

        return $sales;
    }

    /**
     * Los chats que esperan a una persona, con **la** regla de la bandeja (`Inbox\Support\WaitingChats::waiting`). Lo usan
     * el Inicio, «Para hoy», «Mientras no estabas», su detalle, Conversaciones y el resumen diario; sin `$aiAnswers` lo
     * decide `WaitingChats::aiAnswers()`.
     */
    public static function waitingQuery(string $workspaceId, ?bool $aiAnswers = null): Builder
    {
        return WaitingChats::waiting(DB::table('conversations')->where('conversations.workspace_id', $workspaceId), WaitingChats::cutoff($workspaceId, $aiAnswers), WaitingChats::asking([$workspaceId]));
    }

    /** @return array{count: int, questions: int, oldest_since: string|null, top: list<array<string, mixed>>} */
    private function waiting(Workspace $workspace, bool $agentOn, bool $seeNames, bool $seeTexts): array
    {
        $all = self::waitingQuery($workspace->id, $agentOn)->selectRaw('COUNT(*) AS waiting, MIN(COALESCE(conversations.awaiting_since, conversations.last_inbound_at)) AS oldest')->first();
        $count = (int) ($all->waiting ?? 0);
        $oldest = self::iso($all->oldest ?? null);
        if ($count === 0) {
            return ['count' => 0, 'questions' => 0, 'oldest_since' => null, 'top' => []];
        }
        // En cuántos espera la IA que alguien del equipo le conteste algo (0.87.0): los que abre el filtro «Te preguntan», y van primero.
        $asking = WaitingChats::asking([$workspace->id]);
        $questions = $asking === [] ? 0 : self::waitingQuery($workspace->id, $agentOn)->whereIn('conversations.id', $asking)->count();
        if (! $seeNames) {
            return ['count' => $count, 'questions' => $questions, 'oldest_since' => $oldest, 'top' => []];
        }
        $rows = WaitingChats::askingFirst(self::waitingQuery($workspace->id, $agentOn), $asking)
            ->leftJoin('channel_accounts as a', 'a.id', '=', 'conversations.channel_account_id')
            ->selectRaw('conversations.id, conversations.contact_id, conversations.ai_hold, a.channel, COALESCE(conversations.awaiting_since, conversations.last_inbound_at) AS since')
            ->orderByRaw('COALESCE(conversations.awaiting_since, conversations.last_inbound_at) ASC')->limit(self::TOP_WAITING)->get();
        $asks = WaitingChats::askingAmong($asking, array_values($rows->map(fn ($r) => (string) $r->id)->all()));
        $people = $rows->pluck('contact_id')->filter()->map(fn ($v) => (string) $v)->values()->all();
        $names = self::contactNames($people);
        $written = $seeTexts ? LastInbound::forContacts(array_values($people)) : [];
        $top = [];
        foreach ($rows as $row) {
            // Lo último que escribió, si fue por el canal de este chat: por otro, aquí no se entendería.
            $last = $written[(string) $row->contact_id] ?? null;
            $top[] = [
                'id' => Conversation::ID_PREFIX.'_'.$row->id,
                'name' => $names[(string) $row->contact_id] ?? __('Sin nombre'),
                'channel' => $row->channel !== null ? (string) $row->channel : null,
                'since' => self::iso($row->since),
                'handoff' => $row->ai_hold === 'handoff',
                'asks' => in_array((string) $row->id, $asks, true),
                'last' => $last !== null && $last['channel'] === $row->channel ? ['text' => $last['text'], 'type' => $last['type']] : null,
            ];
        }

        return ['count' => $count, 'questions' => $questions, 'oldest_since' => $oldest, 'top' => $top];
    }

    /**
     * El tiempo que ahorró la IA con sus respuestas, a lo que tarda tu equipo en responder (`TimeSaved`): los minutos, las
     * respuestas, los minutos por respuesta y si salen de medir al equipo (`measured`, con cuántas respuestas) o del
     * supuesto. Lo usan el Inicio y los informes (`ChatResults`).
     *
     * @return array{minutes: int, replies: int, minutes_per_reply: float, measured: bool, samples: int}
     */
    public static function timeSaved(string $workspaceId, int $replies): array
    {
        $pace = TimeSaved::pace($workspaceId);

        return ['minutes' => (int) round($replies * $pace['minutes']), 'replies' => $replies, 'minutes_per_reply' => $pace['minutes'],
            'measured' => $pace['measured'], 'samples' => $pace['samples']];
    }

    /**
     * «Mientras dormías» (0.33.0, R10): lo que atendió y resolvió sola la IA en el último tramo fuera del horario del
     * equipo (`NightShift`) y lo que vendió (la cifra de la IA de `MoneyGenerated::fromConversations` en ese tramo), con el
     * tiempo que le ahorró al equipo. Null fuera de un horario o si la IA no hizo nada en ese tramo.
     *
     * @return array<string, mixed>|null
     */
    public function night(Workspace $workspace): ?array
    {
        $window = NightShift::window($workspace);
        if ($window === null) {
            return null;
        }
        [$from, $to] = [$window['from'], $window['to']];
        $ai = $this->performance->counts($from, $to);
        $sales = MetricQueryRunner::remember($workspace, 'home:night-money:'.MoneyGenerated::stretchKey($from, $to), fn () => $this->money->fromConversations($workspace, $from, $to))['ai'];
        if ($ai['attended'] === 0 && (int) $sales['orders'] === 0) {
            return null;
        }

        return [
            'from' => $from->toIso8601String(),
            'to' => $to->toIso8601String(),
            'attended' => $ai['attended'],
            'resolved_alone' => $ai['alone'],
            'sales' => ['total' => $sales['revenue'], 'orders' => (int) $sales['orders']],
            'minutes_saved' => self::timeSaved($workspace->id, $ai['replies'])['minutes'],
        ];
    }

    /**
     * «Mientras no estabas»: desde la visita anterior de la persona al Inicio (si fue hace más de 30 minutos; una recarga
     * no lo reinicia), como mucho 7 días; la primera vez, desde el comienzo del día. Marca esta visita, salvo que solo se
     * esté precargando (`$visit` en false, 0.84.0): pasar el puntero por el menú no es entrar.
     *
     * @return array<string, mixed>|null
     */
    public function away(Workspace $workspace, ?User $user, string $tz, bool $visit = true): ?array
    {
        if ($user === null) {
            return null;
        }
        $from = $this->visit($workspace, (string) $user->getKey(), $tz, $visit);
        $ai = $this->performance->counts($from);
        $sales = $this->money->fromConversations($workspace, $from, CarbonImmutable::now($tz)->addSecond());

        return [
            'from' => $from->toIso8601String(),
            'attended' => $ai['attended'],
            'resolved_alone' => $ai['alone'],
            'sales' => ['total' => $sales['total'], 'orders' => $sales['orders']],
            'waiting' => self::waitingQuery($workspace->id)->count(),
            'new_chats' => DB::table('conversations')->where('workspace_id', $workspace->id)->where('created_at', '>=', $from->utc())->count(),
        ];
    }

    private function visit(Workspace $workspace, string $userId, string $tz, bool $mark): CarbonImmutable
    {
        $now = CarbonImmutable::now($tz);
        $row = DB::table('onboarding_user_states')->where('workspace_id', $workspace->id)->where('user_id', $userId)->first(['home_seen_at', 'away_from']);
        $seen = $row?->home_seen_at !== null ? CarbonImmutable::parse((string) $row->home_seen_at, 'UTC')->setTimezone($tz) : null;
        $away = $row?->away_from !== null ? CarbonImmutable::parse((string) $row->away_from, 'UTC')->setTimezone($tz) : null;
        if ($seen === null) {
            $away = $now->startOfDay();
        } elseif ($seen->lt($now->subMinutes(self::AWAY_GAP_MINUTES)) || $away === null) {
            $away = $seen;
        }
        $away = $away->max($now->subDays(self::AWAY_MAX_DAYS));
        if (! $mark) {
            return $away;
        }
        DB::table('onboarding_user_states')->upsert(
            [['workspace_id' => $workspace->id, 'user_id' => $userId, 'home_seen_at' => now(), 'away_from' => $away->utc(), 'created_at' => now(), 'updated_at' => now()]],
            ['workspace_id', 'user_id'],
            ['home_seen_at', 'away_from', 'updated_at'],
        );

        return $away;
    }

    /**
     * «Tu agente necesita»: lo que espera en «Por revisar» (preguntas al dueño, propuestas para ordenar lo que sabe,
     * reglas nuevas por aprobar y preguntas sin responder de los clientes) y, desde la 0.87.0, las acciones que fallan
     * porque el sistema del negocio no contesta bien (`ActionHealth`).
     *
     * @return array{actions: int, questions: int, proposals: int, lessons: int, gaps: int, total: int}
     */
    public function agentNeeds(): array
    {
        $out = [
            'actions' => ActionHealth::failing(),
            'questions' => AgentQuestion::query()->where('status', 'pending')->count(),
            'proposals' => AgentProposal::query()->where('status', 'pending')->count(),
            'lessons' => AgentLesson::query()->where('status', 'pending')->count(),
            'gaps' => KnowledgeGap::query()->where('status', 'open')->count(),
        ];

        return $out + ['total' => array_sum($out)];
    }

    /**
     * «La primera semana de tu agente»: atiende en un canal, la ficha cubre los temas principales y el equipo revisó
     * 10 chats. Sale con el agente prendido mientras falte algo.
     *
     * @return array<string, mixed>|null
     */
    public function firstWeek(Workspace $workspace, StrategyContext $ctx): ?array
    {
        $settings = AgentSettings::current($workspace->id);
        if (! $settings->enabled || $settings->default_mode === 'off') {
            return null;
        }
        $topics = self::PROFILE_TOPICS[$ctx->businessType() === 'services' ? 'services' : 'store'];
        $texts = $settings->profileTexts();
        // El horario cuenta si está en la ficha o en Tu negocio (el único horario, 0.34.0, A11).
        if (BusinessHours::of($workspace) !== null) {
            $texts['hours'] = 'business_hours';
        }
        $covered = count(array_filter($topics, fn (string $k) => trim((string) ($texts[$k] ?? '')) !== ''));
        // Solo importa llegar a `FIRST_WEEK_REVIEWS`: se cuentan como mucho esos chats, no todos los revisados de la historia.
        $reviewed = DB::query()->fromSub(AgentTurn::query()->where('is_test', false)->whereNotNull('review_status')->whereNotNull('conversation_id')
            ->select('conversation_id')->distinct()->limit(self::FIRST_WEEK_REVIEWS)->toBase(), 'r')->count();
        $steps = [
            ['key' => 'channel', 'done' => $this->hasConversationChannel($ctx), 'to' => 'configurar'],
            ['key' => 'profile', 'done' => $covered >= count($topics), 'count' => $covered, 'target' => count($topics), 'to' => 'bandeja/agente?tab=sabe'],
            ['key' => 'reviews', 'done' => $reviewed >= self::FIRST_WEEK_REVIEWS, 'count' => min($reviewed, self::FIRST_WEEK_REVIEWS), 'target' => self::FIRST_WEEK_REVIEWS, 'to' => 'bandeja/agente?seccion=revisar'],
        ];
        $done = count(array_filter($steps, fn (array $s) => $s['done']));
        if ($done === count($steps)) {
            return null;
        }

        return ['steps' => $steps, 'completed' => $done, 'total' => count($steps)];
    }

    /**
     * Lo que frena ventas ahora, de lo más grave a lo menos: el WhatsApp caído, plantillas de WhatsApp rechazadas o
     * pausadas por Meta que se siguen usando y el agente prendido sin IA que lo atienda (apagada, sin clave, sin cupo…).
     *
     * @return list<array{key: string, to: string, count?: int}>
     */
    public function alerts(Workspace $workspace, StrategyContext $ctx): array
    {
        $out = [];
        if ($ctx->channelDown('whatsapp') && ! $ctx->hasChannel('whatsapp')) {
            $out[] = ['key' => 'whatsapp_down', 'to' => 'canales'];
        }
        $rejected = DB::table('templates as t')->join('wa_templates as w', 'w.id', '=', 't.wa_template_id')
            ->where('t.workspace_id', $workspace->id)->where('t.status', '!=', 'archived')->whereIn('w.status', ['REJECTED', 'PAUSED', 'DISABLED'])->count();
        if ($rejected > 0) {
            $out[] = ['key' => 'templates_rejected', 'to' => 'plantillas', 'count' => $rejected];
        }
        $settings = AgentSettings::current($workspace->id);
        if ($settings->enabled && $settings->default_mode !== 'off') {
            // El agente prendido sin IA (0.26.1): la plataforma la tiene apagada, el plan no la incluye o se usó el cupo.
            $alert = match ($this->availability->reason($workspace->id)) {
                'disabled' => ['key' => 'ai_off', 'to' => 'plataforma?pestana=ajustes&seccion=ai'],
                'plan' => ['key' => 'ai_plan', 'to' => 'facturacion'],
                'budget' => ['key' => 'ai_budget', 'to' => 'facturacion'],
                'own_key' => ['key' => 'ai_own_key', 'to' => 'ia'],
                'own_models' => ['key' => 'ai_own_models', 'to' => 'ia'],
                'own_error' => ['key' => 'ai_own_error', 'to' => 'ia'],
                'own_budget' => ['key' => 'ai_own_budget', 'to' => 'ia'],
                default => null,
            };
            if ($alert !== null) {
                $out[] = $alert;
            }
        }

        return $out;
    }

    private function hasConversationChannel(StrategyContext $ctx): bool
    {
        return $ctx->hasChannel('whatsapp', 'messenger', 'instagram');
    }

    /**
     * Nombres para mostrar de varios contactos en una consulta (como la bandeja: nombre, o el teléfono enmascarado).
     *
     * @param  array<int, string>  $ids  IDs internos, con o sin repetir
     * @return array<string, string>
     */
    public static function contactNames(array $ids): array
    {
        if ($ids === []) {
            return [];
        }
        $out = [];
        foreach (Contact::query()->whereIn('id', array_values(array_unique($ids)))->get() as $contact) {
            $out[(string) $contact->id] = InboxQuery::name($contact);
        }

        return $out;
    }

    public static function iso(mixed $value): ?string
    {
        return $value !== null ? CarbonImmutable::parse((string) $value, 'UTC')->toIso8601String() : null;
    }
}
