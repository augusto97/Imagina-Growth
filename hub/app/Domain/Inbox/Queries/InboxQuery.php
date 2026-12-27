<?php

declare(strict_types=1);

namespace App\Domain\Inbox\Queries;

use App\Analytics\Ch;
use App\Domain\BankNotices\Models\BankPayment;
use App\Domain\Capture\Support\TeamOptIn;
use App\Domain\Cases\Queries\CaseList;
use App\Domain\Commerce\Http\OrderActionController;
use App\Domain\Commerce\Models\Cart;
use App\Domain\Commerce\Models\Order;
use App\Domain\Commerce\Models\OrderAction;
use App\Domain\Commerce\Shipping\ShipmentFacts;
use App\Domain\Commerce\Support\CartRestoreLink;
use App\Domain\Commerce\Support\OrderActions;
use App\Domain\Consent\Policy\PolicyDecision;
use App\Domain\Contacts\Models\Contact;
use App\Domain\Contacts\Models\ContactIdentity;
use App\Domain\Contacts\Queries\ContactSearch;
use App\Domain\Contacts\Support\ContactRelationship;
use App\Domain\Flows\Models\Flow;
use App\Domain\Inbox\Actions\ChatReminders;
use App\Domain\Inbox\Actions\InboxPresence;
use App\Domain\Inbox\Erase\EraseClientFile;
use App\Domain\Inbox\Erase\ErasedFile;
use App\Domain\Inbox\Incidents\IncidentChats;
use App\Domain\Inbox\Jobs\RunConversationAgent;
use App\Domain\Inbox\Models\ChatTask;
use App\Domain\Inbox\Models\ConversationEvent;
use App\Domain\Inbox\Models\ConversationMention;
use App\Domain\Inbox\Models\ConversationNote;
use App\Domain\Inbox\Models\InboxTeam;
use App\Domain\Inbox\Models\MessageAttachment;
use App\Domain\Inbox\Outcomes\ClosedChats;
use App\Domain\Inbox\Outcomes\CloseOutcomes;
use App\Domain\Inbox\Quality\ScoreCards;
use App\Domain\Inbox\Quality\ScoreSight;
use App\Domain\Inbox\Support\AutoReply;
use App\Domain\Inbox\Support\ChatAccess;
use App\Domain\Inbox\Support\ChatActor;
use App\Domain\Inbox\Support\ChatInstructions;
use App\Domain\Inbox\Support\ChatPayments;
use App\Domain\Inbox\Support\ChatRating;
use App\Domain\Inbox\Support\DeliveryProblem;
use App\Domain\Inbox\Support\InboxCursor;
use App\Domain\Inbox\Support\ServiceLevel;
use App\Domain\Inbox\Support\Undelivered;
use App\Domain\Inbox\Support\WaitingChats;
use App\Domain\Inbox\Tasks\ChatHold;
use App\Domain\Inbox\Tasks\ChatTasks;
use App\Domain\Intelligence\Ai\Agent\Actions\ResolveAgentReview;
use App\Domain\Intelligence\Ai\Agent\Actions\SendTurnFiles;
use App\Domain\Intelligence\Ai\Agent\FollowUp\FollowUpPlan;
use App\Domain\Intelligence\Ai\Agent\Models\AgentProfile;
use App\Domain\Intelligence\Ai\Agent\Models\AgentSettings;
use App\Domain\Intelligence\Ai\Agent\Models\AgentTrainingMessage;
use App\Domain\Intelligence\Ai\Agent\Models\AgentTurn;
use App\Domain\Intelligence\Ai\Agent\Models\ConversationScore;
use App\Domain\Intelligence\Ai\Agent\Models\ConversationTopic;
use App\Domain\Intelligence\Ai\Agent\Models\TeamQuestion;
use App\Domain\Intelligence\Ai\Agent\Support\AgentAttention;
use App\Domain\Intelligence\Ai\Agent\Support\AgentConfig;
use App\Domain\Intelligence\Ai\Agent\Support\AgentMail;
use App\Domain\Intelligence\Ai\Agent\Support\AiNoReply;
use App\Domain\Intelligence\Ai\Agent\Support\TeamQuestionCards;
use App\Domain\Measurement\AdChats\AdChatOrigin;
use App\Domain\Messaging\Calls\Support\CallingAccount;
use App\Domain\Messaging\Channels\DriverRegistry;
use App\Domain\Messaging\Coexistence\BusinessAppMessages;
use App\Domain\Messaging\Comments\Queries\CommentInbox;
use App\Domain\Messaging\Comments\ReplyToComment;
use App\Domain\Messaging\Email\Mailbox\HandleInboundEmail;
use App\Domain\Messaging\Email\Mailbox\MailFiles;
use App\Domain\Messaging\Email\Mailbox\MailReply;
use App\Domain\Messaging\Email\Mailbox\MailRow;
use App\Domain\Messaging\Email\Mailbox\MailSignatures;
use App\Domain\Messaging\Email\Mailbox\MailSubjects;
use App\Domain\Messaging\Enums\Channel;
use App\Domain\Messaging\Jobs\FetchQuotedMessage;
use App\Domain\Messaging\Models\ChannelAccount;
use App\Domain\Messaging\Models\Conversation;
use App\Domain\Messaging\Models\Message;
use App\Domain\Messaging\OtherAssistant\OtherAssistant;
use App\Domain\Messaging\Support\AdFreeWindow;
use App\Domain\Messaging\Support\ChannelHealth;
use App\Domain\Messaging\Support\ConversationWindow;
use App\Domain\Messaging\Support\ProviderMessages;
use App\Domain\Messaging\WebChat\Verify\CheckForTeam;
use App\Domain\Messaging\WebChat\WebChatPresence;
use App\Domain\Messaging\WebChat\WebChatRich;
use App\Domain\Privacy\Actions\ExportContactData;
use App\Domain\Sites\Models\Site;
use App\Domain\Workspaces\Models\User;
use App\Domain\Workspaces\Models\Workspace;
use App\Support\Cache\RequestMemo;
use App\Support\Ids\PrefixedId;
use App\Support\Pii\Pii;
use App\Support\Tenancy\CurrentWorkspace;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Throwable;

/**
 * Lo que muestra la bandeja (M11): la lista de conversaciones, el chat y el panel
 * del contacto. `$userId` y `$seesAll` aplican la regla de visibilidad: quien no
 * ve todos los contactos (rol agente) solo ve las conversaciones que tiene asignadas.
 *
 * Varios agentes (0.23.0, docs/diseno/varios-agentes.md §3.6 y §3.7): con agentes publicados además del principal, la
 * fila y el chat traen `ai_agent` `{key, name, avatar}` (el principal incluido) y la lista `ai_agents` para el filtro
 * `ai_agent=<clave|main>`; sin agentes, `ai_agent` es null y `ai_agents` vacío. Los agentes se leen una vez por espacio de
 * trabajo (`agentMap`).
 */
final class InboxQuery
{
    /** Mensajes por página del chat (`detail` y `history`). */
    public const PAGE = 50;

    /** Notas y eventos de un tramo del chat, como mucho. */
    private const WINDOW_CAP = 200;

    /** «Último producto que vio» del panel: solo lo de estos días (no recorre toda la historia de eventos en ClickHouse). */
    public const LAST_VIEWED_DAYS = 90;

    /** Los filtros de lo que está por atender: solo de los chats que la persona lleva, no de donde la nombraron (0.88.0). */
    private const WORK_FILTERS = ['unread', 'waited', 'ai_alone', 'ai_review', 'ai_question'];

    /** Hasta cuántos contactos personales se comparan por lista al contar los chats abiertos (`openCounts`). */
    private const PERSONAL_LIST = 500;

    /** Chats que se miran para armar la lista de etiquetas del filtro (los más recientes). */
    private const LABEL_SAMPLE = 1000;

    /** @var array<string, array<string, array{key: string, name: string, color: string}>> los resultados de cierre por espacio de trabajo (0.88.0) */
    private array $outcomeMaps = [];

    /** @var array<string, list<InboxTeam>> los equipos por espacio de trabajo, una consulta por petición (0.39.0) */
    private array $teamCache = [];

    /**
     * La primera página trae además `counts`, `next_waiting`, `accounts`, `ai_agents`, `teams` y `available` (los filtros
     * que tienen sentido en el negocio, `InboxFilterOptions`, 0.59.2); las siguientes (`before` válido), solo `data` y
     * `next_before`.
     *
     * «No leídos» (0.59.1): `unread` deja solo los chats con mensajes sin leer y se combina con la vista y los filtros;
     * `counts.unread_view` dice cuántos quedarían con lo que está puesto (la vista, el estado y los filtros, sin `unread`),
     * el número del botón.
     *
     * «Te nombraron» (0.88.0, `view=mentioned`): los chats donde lo nombraron con «@» en una nota, en cualquier estado si no se pide
     * uno, sean suyos o no; `counts.mentioned` son los que le falta ver y cada fila trae `mention`. Los que solo puede abrir por eso
     * (`ChatAccess`) salen también en «Todas» y al buscar, pero lo que está por atender es de quien lleva el chat: no cuentan en sus
     * números ni salen con esos filtros (`WORK_FILTERS`).
     *
     * @param  array{view?: string|null, status?: string|null, label?: string|null, intent?: string|null, q?: string|null, before?: string|null, channel?: string|null, quality?: string|null, topic?: string|null, ai_review?: bool|string|null, ai_question?: bool|string|null, ai_agent?: string|null, sort?: string|null, team?: string|null, unread?: bool|string|null, assignee?: string|null, waited?: int|string|null, ai_alone?: bool|string|null, outcome?: string|null, closed_by?: string|null, closed_from?: string|null, closed_to?: string|null, incident?: string|null}  $f
     * @return array{data: list<array<string, mixed>>, next_before: string|null, counts?: array<string, int>, next_waiting?: string|null, accounts?: list<array{id: string, channel: string, name: string, identity: string|null, status: string}>, ai_agents?: list<array{key: string, name: string, avatar: string|null}>, teams?: list<array{id: string, name: string, mine: bool}>, available?: array{channels: list<string>, intents: list<string>, quality: bool, ai: bool, personal: bool, outcomes: list<string>, mentioned: bool}}
     */
    public function list(Workspace $workspace, string $userId, bool $seesAll, array $f, int $limit = 30): array
    {
        // Familia, amigos, equipo y proveedores (ContactRelationship) van aparte, en «Personales»: no cuentan en «Sin
        // asignar», «Mías» ni «No leídas» (lote 0.4.2).
        $all = fn (): Builder => $this->visible(Conversation::query(), $userId, $seesAll);
        $base = fn (): Builder => $all()->where(fn (Builder $q) => $q->whereNotIn('contact_id', ContactRelationship::nonBusinessIds()));
        $personal = fn (): Builder => $all()->whereIn('contact_id', ContactRelationship::nonBusinessIds());
        $view = $f['view'] ?? 'all';
        $named = ConversationMention::chatsOf($userId);
        // Cómo terminaron (0.88.0): solo los que lleva, los mismos de la cifra que abre la lista (`Outcomes\OutcomeStats`).
        $ended = ClosedChats::asked($f);
        $browsing = $named !== [] && $view === 'all' && ! $ended && ($f['incident'] ?? null) === null && array_filter(array_intersect_key($f, array_flip(self::WORK_FILTERS)), fn ($v): bool => filter_var($v, FILTER_VALIDATE_BOOLEAN) || (int) $v > 0) === [];
        $query = match (true) {
            $view === 'personal' => $personal(),
            $view === 'mentioned' => ChatAccess::named(Conversation::query(), $userId),
            $browsing => ChatAccess::scope(Conversation::query(), $userId, $seesAll)->whereNotIn('contact_id', ContactRelationship::nonBusinessIds()),
            default => $base(),
        };
        match ($view) {
            'mine' => $query->where('assignee_id', $userId),
            'unassigned' => $query->whereNull('assignee_id'),
            'ai' => $query->whereIn('ai_mode', ['assist', 'auto']),
            // Los que esperan a una persona, con la misma regla del Inicio (0.84.0): los pasó la IA (0.8.0), una respuesta
            // espera su aprobación (0.22.0), le preguntó algo al equipo (0.87.0) o nadie les ha respondido.
            'needs_person' => WaitingChats::unattended($query, WaitingChats::inboxCutoff($workspace->id), WaitingChats::asking([$workspace->id])),
            default => null,
        };
        $status = $f['status'] ?? ($view === 'mentioned' || $ended ? 'all' : 'open');
        if ($status !== 'all') {
            $query->where('status', $status);
        }
        ClosedChats::filter($workspace, $query, $f);
        if (($f['label'] ?? null) !== null && $f['label'] !== '') {
            $query->whereJsonContains('labels', (string) $f['label']);
        }
        if (($f['intent'] ?? null) !== null && $f['intent'] !== '') {
            $query->where('intent', (string) $f['intent']);
        }
        if (($f['channel'] ?? null) !== null && $f['channel'] !== '') {
            $query->whereIn('channel_account_id', ChannelAccount::query()->where('channel', (string) $f['channel'])->select('id'));
        }
        // La calidad (0.18.0): «Nota baja» (la última calificación del chat) y los chats de un tema.
        if (($f['quality'] ?? null) === 'low') {
            $query->whereIn('id', $this->scores($workspace, $userId)->where('score', '<=', ConversationScore::LOW)->select('conversation_id'));
        }
        $topic = PrefixedId::decode(ConversationTopic::ID_PREFIX, isset($f['topic']) ? (string) $f['topic'] : null);
        if ($topic !== null) {
            $query->whereIn('id', ConversationScore::query()->where('topic_id', $topic)->select('conversation_id'));
        }
        // Las respuestas que esperan la aprobación de una persona (0.22.0).
        if (filter_var($f['ai_review'] ?? false, FILTER_VALIDATE_BOOLEAN)) {
            $query->whereNotNull('ai_review_turn_id');
        }
        // «Te preguntan» (0.87.0): la IA le preguntó algo al equipo y nadie ha contestado.
        if (filter_var($f['ai_question'] ?? false, FILTER_VALIDATE_BOOLEAN)) {
            $query->whereIn('id', WaitingChats::asking([$workspace->id]));
        }
        // El agente que atiende el chat (0.23.0): `main` = el principal (sin agente).
        $agent = trim((string) ($f['ai_agent'] ?? ''));
        if ($agent === AgentProfile::MAIN) {
            $query->whereNull('ai_agent_id');
        } elseif ($agent !== '') {
            $query->where('ai_agent_id', AgentProfile::query()->where('key', $agent)->value('id') ?? '-');
        }
        // El equipo del chat (0.39.0).
        $team = PrefixedId::decode(InboxTeam::ID_PREFIX, isset($f['team']) ? (string) $f['team'] : null);
        if ($team !== null) {
            $query->where('team_id', $team);
        }
        $this->nowFilters($workspace, $query, $f);
        IncidentChats::filter($query, $f['incident'] ?? null);
        $q = trim((string) ($f['q'] ?? ''));
        if ($q !== '') {
            $about = MailSubjects::matching($workspace->id, $q);
            $query->where(fn (Builder $w) => $w->whereIn('contact_id', $this->searchContacts($workspace, $q))->when($about !== [], fn (Builder $w) => $w->orWhereIn('id', $about)));
        }
        // El orden (C8, 0.27.0): lo más reciente primero (el de siempre) o «Quién lleva más esperando» (`awaiting_since`
        // ascendente, los que no esperan al final). La página siguiente (E1, 0.26.1) sigue ese orden: fecha + id de
        // desempate (`InboxCursor`).
        $waitingFirst = ($f['sort'] ?? null) === 'waiting';
        // En «Necesitan a una persona» esperan todos, también los que la IA pasó y respondió después: el mismo reloj de «Ahora» (0.88.0).
        $clock = $waitingFirst && $view === 'needs_person';
        $column = $clock ? InboxCursor::WAITING_SINCE : ($waitingFirst ? 'awaiting_since' : 'last_message_at');
        $before = (string) ($f['before'] ?? '');
        $cursor = InboxCursor::decode($before, Conversation::ID_PREFIX);
        // «No leídos» (0.59.1): el número del botón sale de lo que se ve sin ese filtro, solo en la primera página.
        $plain = array_diff_key(array_filter($f, fn ($v): bool => $v !== null && $v !== '' && $v !== false), array_flip(['before', 'sort', 'unread', 'view', 'status'])) === []
            && $view === 'all' && $status === 'open';
        $unreadView = $cursor === null && ! $plain ? ($browsing ? $this->visible(clone $query, $userId, $seesAll) : clone $query)->where('unread_count', '>', 0)->count() : null;
        if (filter_var($f['unread'] ?? false, FILTER_VALIDATE_BOOLEAN)) {
            $query->where('unread_count', '>', 0);
        }
        if ($cursor !== null) {
            InboxCursor::after($query, $cursor, $column, $waitingFirst);
        } else {
            $before = '';
        }
        // En «Por atender», las revisiones pendientes y lo que la IA pregunta (0.87.0) van primero (todas en la primera página) y
        // después lo demás.
        $pending = null;
        if ($view === 'needs_person') {
            $asking = WaitingChats::asking([$workspace->id]);
            $pending = $before === '' ? InboxCursor::order((clone $query)->where(fn (Builder $q) => $q->whereNotNull('ai_review_turn_id')->orWhereIn('id', $asking)), $column, $waitingFirst)->limit($limit)->get() : null;
            $query->whereNull('ai_review_turn_id')->whereNotIn('id', $asking);
        }
        $rows = InboxCursor::order($query, $column, $waitingFirst)->limit($limit + 1)->get();
        $more = $rows->count() > $limit;
        $rows = $rows->take($limit);
        $tail = $rows->last();
        $next = $more && $tail !== null
            ? InboxCursor::encode($clock ? WaitingChats::start($tail) : ($waitingFirst ? $tail->awaiting_since : $tail->last_message_at), $tail->publicId()) : null;
        if ($pending !== null && $pending->isNotEmpty()) {
            $rows = $pending->concat($rows);
        }

        $contacts = Contact::query()->whereIn('id', $rows->pluck('contact_id'))->get()->keyBy('id');
        $last = $this->lastMessages(array_values(array_map('strval', $rows->modelKeys())));
        // Quién escribió el último mensaje (0.81.0): el nombre va en la misma consulta que el de los dueños de los chats.
        $authors = $this->writtenBy($last);
        $users = $this->userNames(array_values(array_unique([...array_map('strval', $rows->pluck('assignee_id')->filter()->all()),
            ...array_filter(array_values($authors), PrefixedId::isUlid(...))])));
        $scores = $this->scores($workspace, $userId)->whereIn('conversation_id', $rows->modelKeys())->orderBy('scored_at')->pluck('score', 'conversation_id')->all();
        $whatsapp = $this->whatsappConversations($workspace->id, $rows);
        $reviews = $this->reviews($rows->all());
        $questions = TeamQuestionCards::marks($rows->modelKeys());
        // «Agendando» o «Pidiendo datos» (0.79.0): solo se consulta si algún chat de la página tiene una acción en curso.
        $busy = $rows->where('ai_hold', 'task')->modelKeys();
        $tasks = $busy !== [] ? ChatTask::query()->whereIn('active_conversation_id', $busy)->pluck('kind', 'conversation_id')->all() : [];
        // «Posponer» (0.88.0): cuándo vuelve cada uno; solo se consulta si en la página hay chats en espera.
        $back = ChatReminders::backAt($rows->where('status', 'pending')->modelKeys());
        $cutoff = WaitingChats::inboxCutoff($workspace->id);
        $mentions = ChatAccess::mentions($rows, $userId, $seesAll);
        $data = $rows->map(function (Conversation $c) use ($contacts, $users, $last, $authors, $scores, $whatsapp, $reviews, $questions, $tasks, $mentions, $userId, $cutoff, $back): array {
            $message = $last[$c->id] ?? null;
            // A quien solo nombraron (0.88.0), ni el otro chat de la persona ni la nota de este: no los puede abrir ni le tocan.
            $guest = $mentions[$c->id]['guest'] ?? false;

            return $this->summary($c, $contacts->get($c->contact_id), $users, $guest ? [] : $whatsapp, $cutoff, isset($questions[$c->id])) + ['preview' => $message !== null ? self::preview($message, $authors[$message->id] ?? null, $users, $userId) : null,
                'quality_score' => ! $guest && isset($scores[$c->id]) ? (int) $scores[$c->id] : null, 'ai_review' => $reviews[$c->id] ?? null,
                'ai_question' => $questions[$c->id] ?? null, 'task_kind' => $tasks[$c->id] ?? null, 'mention' => $mentions[$c->id] ?? null,
                'snoozed_until' => $back[$c->id] ?? null];
        })->values()->all();
        // Las páginas siguientes (`before`) solo traen los chats: la SPA toma los conteos, los números, los agentes y los
        // equipos de la primera (`mergeListPages`), así no se recalculan con cada «Ver más».
        if ($before !== '') {
            /** @var list<array<string, mixed>> $data */
            return ['data' => $data, 'next_before' => $next];
        }

        $open = $this->openCounts($all(), $userId, $workspace->id);
        // Sin filtros, «No leídos» de lo que se ve es el mismo número: no se cuenta dos veces.
        $counts = ['mine' => $open['mine'], 'unassigned' => $open['unassigned'], 'unread' => $open['unread'], 'unread_view' => $unreadView ?? $open['unread'],
            'needs_person' => $open['needs_person'], 'ai_review' => $open['ai_review'], 'ai_question' => $open['ai_question'], 'personal' => $open['personal'],
            // Los que esperan sin dueño porque nadie está «Disponible» (0.84.0): solo se mira si hay alguno.
            'nobody' => $open['ownerless'] > 0 && app(InboxPresence::class)->nobodyFor($workspace, $userId) ? $open['ownerless'] : 0,
            // Donde lo nombraron y le falta ver (0.88.0).
            'mentioned' => count(array_filter($named))];

        /** @var list<array<string, mixed>> $data */
        return ['data' => $data, 'next_before' => $next, 'counts' => $counts,
            'next_waiting' => $counts['needs_person'] > 0 ? $this->nextWaiting($base(), $workspace->id) : null,
            'accounts' => $this->accounts(), 'ai_agents' => $this->agentMap($workspace->id)['list'] ?? [], 'teams' => $this->teams($userId),
            'available' => app(InboxFilterOptions::class)->for($workspace, ScoreSight::for($workspace, $userId)) + ['mentioned' => $named !== []]];
    }

    /**
     * Los filtros con los que «Ahora» abre la lista (0.88.0, `InboxNow`), con sus mismas reglas para que la cifra y la lista digan lo
     * mismo: de quién es el chat (`assignee`: `usr_…` o `none`), los que esperan a una persona hace más de tantos minutos (`waited`) y
     * los que la IA atiende sola (`ai_alone`).
     *
     * @param  Builder<Conversation>  $query
     * @param  array<string, mixed>  $f
     */
    private function nowFilters(Workspace $workspace, Builder $query, array $f): void
    {
        $assignee = (string) ($f['assignee'] ?? '');
        if ($assignee === 'none') {
            $query->whereNull('assignee_id');
        } elseif ($assignee !== '') {
            $query->where('assignee_id', PrefixedId::decode(User::ID_PREFIX, $assignee) ?? '-');
        }
        $waited = (int) ($f['waited'] ?? 0);
        if ($waited > 0) {
            WaitingChats::longerThan(WaitingChats::unattended($query, WaitingChats::inboxCutoff($workspace->id), WaitingChats::asking([$workspace->id])), $workspace, $waited);
        }
        if (filter_var($f['ai_alone'] ?? false, FILTER_VALIDATE_BOOLEAN)) {
            WaitingChats::aiAlone($query, WaitingChats::inboxCutoff($workspace->id), WaitingChats::asking([$workspace->id]));
        }
    }

    /**
     * «Atender el siguiente» (C8, 0.27.0): de los chats que esperan a una persona (`WaitingChats`, los del número), el que
     * lleva más esperando; los que no tienen hora de espera, después, por su último mensaje. Antes que todos, lo que la IA le
     * pregunta al equipo (0.87.0).
     *
     * @param  Builder<Conversation>  $base
     */
    private function nextWaiting(Builder $base, string $workspaceId): ?string
    {
        $asking = WaitingChats::asking([$workspaceId]);
        $since = WaitingChats::sinceSql();
        $next = WaitingChats::askingFirst(WaitingChats::unattended($base->where('status', 'open'), WaitingChats::inboxCutoff($workspaceId), $asking), $asking)
            ->orderByRaw("{$since} IS NULL")->orderByRaw($since)->orderBy('last_message_at')->orderBy('id')->first(['id']);

        return $next?->publicId();
    }

    /**
     * Las etiquetas del filtro de la lista (C8, 0.27.0): las que llevan los chats que la persona ve, las más usadas
     * primero (de los `LABEL_SAMPLE` chats más recientes).
     *
     * @return list<string>
     */
    public function labels(string $userId, bool $seesAll): array
    {
        $counts = [];
        $rows = $this->visible(Conversation::query(), $userId, $seesAll)->whereNotNull('labels')
            ->orderByDesc('last_message_at')->limit(self::LABEL_SAMPLE)->pluck('labels');
        foreach ($rows as $labels) {
            foreach (is_array($labels) ? $labels : [] as $label) {
                if (is_string($label) && $label !== '') {
                    $counts[$label] = ($counts[$label] ?? 0) + 1;
                }
            }
        }
        uksort($counts, fn (string $a, string $b): int => [$counts[$b], $a] <=> [$counts[$a], $b]);

        return array_slice(array_keys($counts), 0, 50);
    }

    /**
     * Las cuentas que conversan en la bandeja (WhatsApp, Messenger, Instagram, el chat de la web y las direcciones de correo) con su estado, para que la bandeja diga
     * en palabras si alguna está desconectada o con error y hay que reconectarla para responder. Sin las que quitó una persona
     * en Conexiones (0.71.1, `ChannelAccount::scopeNotRemoved`): esas no se avisan.
     *
     * @return list<array{id: string, channel: string, name: string, identity: string|null, status: string}>
     */
    private function accounts(): array
    {
        return array_values(ChannelAccount::query()->holdsChats()
            ->whereIn('status', [...ChannelAccount::CONNECTED, 'paused', 'error', 'disconnected'])->notRemoved()->orderBy('created_at')->limit(20)->get()
            ->map(fn (ChannelAccount $a): array => [
                'id' => $a->publicId(), 'channel' => $a->channel->value, 'name' => (string) $a->display_name,
                'identity' => $a->identity !== null ? (string) $a->identity : null, 'status' => (string) $a->status,
            ])->all());
    }

    /**
     * La conversación con la última página de mensajes (`PAGE`, los más recientes antes de `before`) y lo que pasó desde el
     * primero de ellos: notas y eventos. Lo anterior se pide con `history` y el `next_before` (E2, 0.26.1).
     *
     * @return array<string, mixed>
     */
    public function detail(Conversation $c, ?string $before = null): array
    {
        $contact = Contact::query()->find($c->contact_id);
        $cursor = $before !== null ? InboxCursor::decode($before, Message::ID_PREFIX) : null;
        $page = $this->messagePage($c, $cursor);
        $from = $page['has_more'] ? $page['messages']->first()?->created_at : null;
        $to = $cursor['at'] ?? null;

        $account = ChannelAccount::query()->find($c->channel_account_id);
        $caps = $account !== null ? app(DriverRegistry::class)->capabilitiesOf($account) : null;

        $asks = WaitingChats::askingAmong(WaitingChats::asking([$c->workspace_id]), [$c->id]) !== [];
        // Si a quien lo mira lo nombraron con «@» en una nota (0.88.0): en cuál, y si puede abrir el chat solo por eso (`guest`). A ese no se
        // le manda ni el otro chat de la persona ni la nota de este.
        $mention = ($me = (string) Auth::id()) !== '' ? ChatAccess::mentions([$c], $me, Gate::allows('ws.viewAllContacts'))[$c->id] ?? null : null;
        $guest = $mention['guest'] ?? false;

        return $this->summary($c, $contact, $this->userNames(array_filter([$c->assignee_id])), $guest ? [] : $this->whatsappConversations($c->workspace_id, [$c]), WaitingChats::inboxCutoff($c->workspace_id), $asks) + [
            // Qué puede mandar el número de esta conversación: sin botones las opciones salen numeradas; sin plantillas de
            // Meta, la plantilla sale como texto (ChannelCapabilities).
            'account' => $account === null || $caps === null ? null : [
                // 0.75.0: si no está activa, el editor dice por qué no se puede enviar (en pausa, desconectada, reconectando).
                'status' => $account->status,
                // 0.77.0: activa, pero no está enviando (la clave, el saldo, el celular) o Meta la restringió.
                'problem' => ChannelHealth::notice($account, (string) ($this->workspaceOf($c)->timezone ?: 'America/Bogota')),
                'name' => (string) $account->display_name, 'provider' => (string) $account->provider, 'official' => $caps->official,
                'templates' => $caps->templates, 'buttons' => $caps->buttons, 'media' => $caps->media !== [], 'media_types' => $caps->media, 'options_as' => $caps->optionsAs(), 'replies' => $caps->replies,
                // 0.84.0: cuánto cabe en un mensaje (en Instagram, en bytes) y en el pie de un archivo.
                'max_text' => $caps->maxText, 'text_bytes' => $caps->textBytes, 'max_caption' => $caps->maxCaption,
                // 0.52.0: formularios de WhatsApp (agendar, cotizar, calificar) y carrusel de productos.
                'forms' => $caps->forms, 'carousel' => $caps->carousel,
                // 0.36.0: el número tiene las llamadas de WhatsApp activadas (el botón «Llamar» del chat).
                'calls' => CallingAccount::receives($account),
                // 0.87.0: los chats del número le están llegando a otro asistente.
                'other_assistant' => OtherAssistant::present($account),
            ] + ($account->isMailbox() ? ['mail' => $this->mailReply($c, $account)] : []),
            // El anuncio del que llegó (0.80.0): qué decía y qué mostraba, para responderle con el mismo producto en mente.
            'ad' => AdChatOrigin::shown($c->workspace_id, $c->id),
            'messages' => $this->messageRows($c, $page['messages']),
            'has_more' => $page['has_more'],
            'next_before' => $page['next_before'],
            'notes' => $this->notes($c, $from, $to),
            'ai_instructions' => ChatInstructions::active($c)->map(fn (ConversationNote $n) => ['id' => $n->publicId(), 'body' => $n->body,
                'author' => $n->user_id !== null ? ($this->userNames([$n->user_id])[$n->user_id] ?? null) : null, 'at' => $n->created_at?->toIso8601String()])->all(),
            // Lo que la IA le dejó al equipo al pasarle el chat (0.8.0).
            'handoff_summary' => $c->ai_hold === 'handoff' ? $c->handoff_summary : null,
            // Si la IA va a responder sola y cuándo, o si ahora atiende el equipo (0.8.0).
            'ai_status' => AgentAttention::status($c, AgentSettings::current($c->workspace_id), $this->workspaceOf($c))
                // «La IA no respondió» (0.16.0): el motivo y desde cuándo espera el cliente.
                + ['no_reply' => AiNoReply::for($c, AgentSettings::current($c->workspace_id), $this->workspaceOf($c))],
            'ai_suggestion' => $this->suggestion($c),
            // La respuesta que espera la aprobación de una persona (0.22.0), con su texto y por qué.
            'ai_review' => $this->reviews([$c], true)[$c->id] ?? null,
            // Lo que la IA le pregunta al equipo (0.87.0): cada una con lo que hace falta para contestarla sin leer el chat.
            'ai_questions' => $this->teamQuestions($c),
            'events' => $this->events($c, $from, $to),
            // La acción que corre en el chat y la hora apartada de la persona (0.79.0).
            'task' => ($task = $c->ai_hold === 'task' ? ChatTasks::live($c->id) : null) !== null ? ChatTasks::present($task) : null,
            'hold' => ChatHold::for($c, $contact),
            // En qué va «Comprobar quién es» (0.90.0): «Comprobó su correo a las 10:42», o que falta que termine.
            'identity' => $account?->channel === Channel::Web ? CheckForTeam::of($c) : null,
            // Los casos de esta persona que siguen abiertos (0.91.0), o el que se acaba de responder si volvió a escribir. A quien solo nombraron, nada.
            'cases' => $guest || $contact === null ? [] : app(CaseList::class)->ofChat($this->workspaceOf($c), $c, $me, Gate::allows('ws.viewAllContacts')),
            // La última calificación del chat (0.18.0): nota, motivo, tema y el mensaje donde se torció; desde la 0.88.0, si la puede ver
            // (`ScoreSight`), y el comentario que le dejaron a quien lo abre. A quien solo nombraron, ninguna de las dos.
            'quality' => $guest ? null : ScoreCards::ofChat($c, ScoreSight::current()),
            'quality_comment' => $guest ? null : ScoreCards::commentFor($c, (string) auth()->id()),
            'mention' => $mention,
            // «Posponer» (0.88.0): cuándo vuelve.
            'snoozed_until' => ChatReminders::backAt($c->status === 'pending' ? [$c->id] : [])[$c->id] ?? null,
        ];
    }

    /**
     * La última nota de cada chat, la que muestra la lista: solo las que cuentan y las que puede ver quien la mira (0.88.0, §7).
     *
     * @return Builder<ConversationScore>
     */
    private function scores(Workspace $workspace, string $userId): Builder
    {
        return ScoreSight::for($workspace, $userId)->apply(ConversationScore::query())->counted()->where('latest', true);
    }

    /**
     * Las personas bloqueadas (0.80.0) en los chats que ve quien pregunta, la más reciente primero.
     *
     * @return list<array{id: string, name: string, channel: string, account: string|null, scope: string, at: string|null, by: string|null}>
     */
    public function blocked(string $userId, bool $seesAll): array
    {
        $chats = $this->visible(Conversation::query(), $userId, $seesAll)->whereNotNull('blocked_at')->orderByDesc('blocked_at')->limit(200)->get();
        $contacts = Contact::query()->whereIn('id', $chats->pluck('contact_id')->unique())->get()->keyBy('id');
        $accounts = ChannelAccount::query()->whereIn('id', $chats->pluck('channel_account_id')->unique())->pluck('display_name', 'id');
        $users = $this->userNames(array_values(array_unique(array_filter($chats->pluck('blocked_by')->all()))));

        return array_values($chats->map(function (Conversation $c) use ($contacts, $accounts, $users): array {
            $channel = $this->accountChannel($c->channel_account_id);
            $contact = $contacts->get($c->contact_id);

            return ['id' => $c->publicId(), 'name' => $contact !== null ? self::name($contact, $channel) : (string) __('Sin nombre'), 'channel' => $channel->value,
                'account' => $accounts->get($c->channel_account_id), 'scope' => (string) $c->blocked_scope, 'at' => self::iso($c->blocked_at), 'by' => $users[(string) $c->blocked_by] ?? null];
        })->all());
    }

    /**
     * Cómo sale lo que se responda en un chat de correo (0.96.0): a quién, desde qué dirección, a quiénes se les puede copiar y con qué firma. `ai`:
     * qué hace la IA con los de esta dirección (`AgentMail`).
     *
     * @return array<string, mixed>
     */
    private function mailReply(Conversation $c, ChannelAccount $account): array
    {
        $workspace = $this->workspaceOf($c);
        $me = User::query()->find((string) Auth::id());

        return MailReply::preview($workspace, $account, $c) + ['signature' => $me !== null ? MailSignatures::person($me, $workspace) : null,
            'ai' => AgentMail::modeFor(AgentSettings::current($c->workspace_id), $c)];
    }

    /**
     * Mensajes anteriores de un chat (E2, 0.26.1): la página antes de `before` (el `next_before` de `detail` o de la página
     * anterior) con las notas y los eventos de ese tramo. Sin más páginas, también todo lo que quedaba antes.
     *
     * @return array{messages: list<array<string, mixed>>, notes: list<array<string, mixed>>, events: list<array<string, mixed>>, has_more: bool, next_before: string|null}
     */
    public function history(Conversation $c, string $before): array
    {
        $cursor = InboxCursor::decode($before, Message::ID_PREFIX);
        if ($cursor === null) {
            return ['messages' => [], 'notes' => [], 'events' => [], 'has_more' => false, 'next_before' => null];
        }
        $page = $this->messagePage($c, $cursor);
        $from = $page['has_more'] ? $page['messages']->first()?->created_at : null;

        return ['messages' => $this->messageRows($c, $page['messages']), 'notes' => $this->notes($c, $from, $cursor['at']),
            'events' => $this->events($c, $from, $cursor['at']), 'has_more' => $page['has_more'], 'next_before' => $page['next_before']];
    }

    /**
     * Una página de mensajes en orden `created_at DESC, id DESC` (el id desempata los del mismo segundo) y el cursor de la
     * siguiente.
     *
     * @param  array{at: CarbonImmutable|null, id: string|null}|null  $cursor
     * @return array{messages: Collection<int, Message>, has_more: bool, next_before: string|null}
     */
    private function messagePage(Conversation $c, ?array $cursor): array
    {
        $query = Message::query()->where('conversation_id', $c->id);
        if ($cursor !== null) {
            InboxCursor::after($query, $cursor, 'created_at');
        }
        $rows = $query->orderByDesc('created_at')->orderByDesc('id')->limit(self::PAGE + 1)->get();
        $more = $rows->count() > self::PAGE;
        $rows = $rows->take(self::PAGE);
        $oldest = $rows->last();

        return ['messages' => $rows->reverse()->values(), 'has_more' => $more,
            'next_before' => $more && $oldest !== null ? InboxCursor::encode($oldest->created_at, $oldest->publicId()) : null];
    }

    /**
     * @param  Collection<int, Message>  $messages
     * @return list<array<string, mixed>>
     */
    private function messageRows(Conversation $c, $messages): array
    {
        // Quién escribió cada saliente: solo los eventos de los mensajes de esta página.
        $authors = [];
        $ids = $messages->map(fn (Message $m): string => $m->publicId())->all();
        // `message_id` es la columna virtual con `data.message` (índice `(workspace_id, message_id)`).
        foreach (ConversationEvent::query()->where('conversation_id', $c->id)->where('kind', 'message')->whereIn('message_id', $ids)->get(['actor', 'message_id']) as $e) {
            $authors[(string) $e->getAttribute('message_id')] = $e->actor;
        }
        // Y quién borró un archivo del cliente (0.88.0, `ErasedFile`).
        $erased = array_filter($messages->mapWithKeys(fn (Message $m): array => [$m->id => ErasedFile::of((array) $m->payload)])->all());
        $names = $this->userNames(array_values(array_filter(array_unique([...array_values($authors), ...array_column($erased, 'by')]), fn ($a) => ! in_array($a, ['ai', 'system', 'flow', BusinessAppMessages::ACTOR, OtherAssistant::ACTOR], true))));
        // Sin las imágenes que van dentro de un correo (0.96.0): el logo de la firma no es algo que mandó la persona.
        $attachments = MessageAttachment::query()->whereIn('message_id', $messages->pluck('id'))->where('inline', false)->orderBy('id')->get()->groupBy('message_id');
        // Enlaces para comprar o pagar que salieron por el chat (0.16.0): enviado, abierto o pagado.
        $sells = SellStatus::forMessages($messages);
        // Lo que ve el cliente (0.27.0): tarjetas de producto, carrito o pago (las mismas del chat de la web) y la cita.
        $cards = WebChatRich::cards($c->workspace_id, $messages);
        $quotes = $this->quotes($c, $messages);
        // «Corregir» en la respuesta de la IA (0.38.0): el turno que la escribió, para abrir «Entrenar» con ella.
        $turns = $this->aiTurns($c, $messages);
        // Por qué no salió uno (0.84.0): la cuenta y la ventana del chat dicen qué hacer.
        $account = $messages->contains(fn (Message $m): bool => $m->direction === 'out' && in_array($m->status, Undelivered::STATUSES, true))
            ? ChannelAccount::query()->find($c->channel_account_id) : null;
        $window = $account !== null ? ConversationWindow::state($account->channel, $c->window_expires_at, $c->last_inbound_at, null, $account->isUnofficial()) : null;
        // Un correo sale por otra cuenta, la que envía (0.96.0, `MailReply`): lo que falló es de ella.
        $mails = $c->isMail() ? MailRow::many($messages->toBase()) : [];
        $senders = $account?->isMailbox() === true ? ChannelAccount::query()->whereIn('id', $messages->pluck('channel_account_id')->filter()->unique()->values()->all())->get()->keyBy('id') : null;

        return array_values($messages->map(function (Message $m) use ($authors, $names, $attachments, $sells, $cards, $quotes, $turns, $account, $senders, $window, $erased, $mails): array {
            $payload = (array) $m->payload;
            $author = $authors[$m->publicId()] ?? null;
            // Coexistencia: lo que el negocio escribió en la app del celular (en el momento o en el historial copiado).
            $fromPhone = $author === BusinessAppMessages::ACTOR || ($author === null && $m->direction === 'out' && in_array($m->source_type, BusinessAppMessages::SOURCES, true));

            return [
                'id' => $m->publicId(),
                // De qué envío del editor es (0.85.0, `client_id` y, en los siguientes de un texto largo, `client_id:2`…): el panel lo
                // cambia por el que puso en el chat mientras salía, sin repetirlo.
                'client_id' => $m->direction === 'out' && preg_match('/^inbox:[0-9A-Z]{26}:(.+)$/', (string) $m->getAttribute('idempotency_key'), $sent) === 1 ? $sent[1] : null,
                'direction' => $m->direction,
                'kind' => $m->kind->value,
                'source' => $m->source_type,
                'type' => isset($erased[$m->id]) ? 'erased' : (! empty($payload['revoked']) ? 'revoked' : (string) ($payload['type'] ?? (is_array($payload['wa'] ?? null) ? 'template' : 'text'))),
                'text' => isset($payload['text']) && is_string($payload['text']) ? $payload['text'] : null,
                // Lo que tiene de correo (0.96.0, `MailRow`): quién lo escribió, a quién más le llegó, la firma, lo citado y si se ve como venía.
                'mail' => $mails[$m->id] ?? null,
                // Qué era, por qué y quién lo borró (0.88.0): «Laura borró una foto: documento de identidad».
                'erased' => isset($erased[$m->id]) ? ['by' => $names[$erased[$m->id]['by']] ?? null] + $erased[$m->id] : null,
                'edited' => ! empty($payload['edited']),
                'template' => is_array($payload['wa'] ?? null) ? (string) ($payload['wa']['name'] ?? '') : null,
                'status' => $m->shownStatus(),
                'author' => match (true) {
                    $fromPhone => ['kind' => 'phone', 'name' => __('Desde :app', ['app' => self::phoneApp($m->channel)])],
                    // Lo contestó otra herramienta conectada al número (0.87.0).
                    $m->source_type === OtherAssistant::SOURCE => ['kind' => 'other', 'name' => __('Otro asistente')],
                    // Comentarios al chat (0.32.0, C12): el mensaje privado automático a quien comentó una palabra.
                    $author === null && $m->source_type === ReplyToComment::SOURCE => ['kind' => 'user', 'name' => __('Respuesta automática a un comentario')],
                    $author === null => null,
                    $author === 'ai' => ['kind' => 'ai', 'name' => __('Asistente IA')],
                    // Bienvenida y ausencia sin IA (0.32.0, C10).
                    $author === AutoReply::ACTOR => ['kind' => 'auto', 'name' => __('Respuesta automática')],
                    // «Responder en el chat» de una automatización (0.53.0).
                    $author === 'flow' => ['kind' => 'auto', 'name' => __('Automatización')],
                    // Lo que respondió otro sistema por la API pública (0.80.0).
                    $author === 'api' => ['kind' => 'user', 'name' => __('Otro sistema (API)')],
                    default => ['kind' => 'user', 'name' => $names[$author] ?? __('Equipo')],
                },
                'media_url' => is_string($payload['media']['url'] ?? null) ? (string) $payload['media']['url'] : null,
                // Lo que el cliente compartió y su reacción (0.10.2, `SharedContent`).
                'location' => is_array($payload['location'] ?? null) ? $payload['location'] : null,
                'contacts' => is_array($payload['contacts'] ?? null) ? array_values($payload['contacts']) : null,
                'order' => is_array($payload['order'] ?? null) ? $payload['order'] : null,
                'reaction' => is_string($payload['reaction']['emoji'] ?? null) ? (string) $payload['reaction']['emoji'] : null,
                // Escucha y ve (0.16.0): la transcripción de la nota de voz y lo que la IA ve en la foto o el PDF.
                'transcript' => self::understood($payload['transcript'] ?? null, ['text', 'language', 'duration', 'provider']),
                'vision' => self::understood($payload['vision'] ?? null, ['kind', 'description', 'receipt']),
                'sell' => $sells[$m->id] ?? null,
                'cards' => $cards[$m->id] ?? [],
                'quoted' => $quotes[$m->id] ?? null,
                'ai_turn' => $turns[$m->id]['id'] ?? null,
                // Si alguien corrigió esa respuesta (0.87.0): aplicada o en revisión.
                'ai_fix' => $turns[$m->id]['fix'] ?? null,
                // El archivo se ve en el chat por `GET inbox/attachments/{id}` cuando ya está guardado (`ready`, 0.9.0).
                'attachments' => ! empty($payload['revoked']) ? [] : ($attachments->get($m->id) ?? collect())->map(fn (MessageAttachment $a) => [
                    'id' => $a->publicId(), 'kind' => $a->kind, 'mime' => $a->mime, 'caption' => $a->caption,
                    // Cómo se llama (0.87.0): «Lista de precios 2027.pdf» dice más que «PDF».
                    'name' => $a->name ?? self::fileName($payload),
                    'size' => $a->getAttribute('size') !== null ? (int) $a->getAttribute('size') : null, 'ready' => $a->getAttribute('disk_path') !== null,
                    // Por qué no se pudo bajar (0.23.4, `InboxMedia::recordProblem`): la burbuja lo dice y deja reintentar.
                    // El de un correo (0.96.0) no se baja de ninguna parte: pesaba mucho o puede dañar un equipo.
                    'problem' => $a->getAttribute('disk_path') === null && is_array($payload['media_problem'] ?? null)
                        ? array_intersect_key($payload['media_problem'], array_flip(['code', 'status', 'host', 'at']))
                        : (($missing = MailFiles::missing($a)) !== null ? ['code' => $missing] : null),
                ])->values()->all(),
                'failed_reason' => $m->getAttribute('failed_reason'),
                // No salió (0.84.0, `DeliveryProblem`): por qué en palabras, lo que dijo el proveedor, si sirve volver a enviarlo
                // (`POST …/messages/{id}/retry`) y, si no, cuál es la salida.
                'problem' => $m->direction === 'out' && in_array($m->status, Undelivered::STATUSES, true) ? DeliveryProblem::of($m, $senders !== null ? $senders->get($m->channel_account_id) : $account, $window) : null,
                // Aplazado (0.10.3): a qué hora sale y por qué (el tope del número, el del proveedor, el horario).
                'deferred_until' => $m->status === 'deferred' ? $m->getAttribute('deferred_until')?->toIso8601String() : null,
                'deferred_reason' => $m->status === 'deferred' ? $m->getAttribute('policy_reason') : null,
                // Lo que el proveedor no pudo mandar de una plantilla compuesta como texto (p. ej. la imagen del encabezado).
                'degraded' => array_values(array_filter((array) ($payload['degraded'] ?? []), 'is_string')),
                'at' => ($m->getAttribute('sent_at') ?? $m->queued_at ?? $m->created_at)?->toIso8601String(),
                'delivered_at' => $m->getAttribute('delivered_at')?->toIso8601String(),
                'read_at' => $m->getAttribute('read_at')?->toIso8601String(),
            ];
        })->all());
    }

    /**
     * Un mensaje de ese chat como sale en `messages` (0.88.0): lo que devuelve quien acaba de cambiarlo.
     *
     * @return array<string, mixed>
     */
    public function message(Conversation $c, Message $message): array
    {
        return $this->messageRows($c, (new Message)->newCollection([$message]))[0];
    }

    /**
     * Un tramo de un chat como sale en `history` (0.88.0, `ChatStretch`): esos mensajes con las notas y lo que pasó en ese rato.
     *
     * @param  Collection<int, Message>  $messages
     * @return array{messages: list<array<string, mixed>>, notes: list<array<string, mixed>>, events: list<array<string, mixed>>}
     */
    public function stretch(Conversation $c, $messages, ?CarbonInterface $from, ?CarbonInterface $to): array
    {
        return ['messages' => $this->messageRows($c, $messages), 'notes' => $this->notes($c, $from, $to), 'events' => $this->events($c, $from, $to)];
    }

    /**
     * El turno del agente que escribió cada saliente de la página (0.38.0), en una consulta: el ID público del turno
     * por el ID del mensaje, y si esa respuesta se corrigió (0.87.0, `applied` o `sent`), en otra solo si alguna lo está. Solo los
     * turnos reales (no los de prueba) de esta conversación.
     *
     * @param  Collection<int, Message>  $messages
     * @return array<string, array{id: string, fix: string|null}>
     */
    private function aiTurns(Conversation $c, $messages): array
    {
        $out = $messages->filter(fn (Message $m): bool => $m->direction === 'out')->pluck('id')->all();
        if ($out === []) {
            return [];
        }

        $rows = AgentTurn::query()->where('workspace_id', $c->workspace_id)->where('conversation_id', $c->id)
            ->whereIn('reply_message_id', $out)->where('is_test', false)->get(['id', 'reply_message_id', 'validation->taught_training as fix']);
        $fixes = array_filter($rows->map(fn (AgentTurn $t): ?string => PrefixedId::decode(AgentTrainingMessage::ID_PREFIX, (string) $t->getAttribute('fix')))->all());
        $states = $fixes === [] ? collect() : AgentTrainingMessage::query()->where('workspace_id', $c->workspace_id)->whereIn('id', $fixes)
            ->whereIn('change_status', ['applied', 'sent'])->pluck('change_status', 'id');
        $turns = [];
        foreach ($rows as $i => $t) {
            $turns[(string) $t->reply_message_id] = ['id' => $t->publicId(), 'fix' => isset($fixes[$i]) ? $states->get($fixes[$i]) : null];
        }

        return $turns;
    }

    /**
     * El mensaje citado de cada burbuja (0.27.0), en lote: el saliente guarda el `msg_…` que se citó (`payload.reply_to`)
     * y el entrante el ID del proveedor (`payload.context_id`, `InboundHandler`), que se busca en la misma cuenta
     * (`ProviderMessages`). Si no está (un estado de WhatsApp, un mensaje de antes de conectar el número), la cita va sin `id` y
     * con `direction` si WhatsApp dijo de quién es (`payload.context_from`, 0.79.0): la burbuja lo dice y explica por qué no se
     * ve. En Imagina Whats se le pregunta qué decía
     * (`FetchQuotedMessage`). `image` es el adjunto guardado de una foto citada, para la miniatura.
     *
     * @param  Collection<int, Message>  $messages
     * @return array<string, array{id: string|null, direction: string|null, type: string|null, text: string|null, image: string|null}>
     */
    private function quotes(Conversation $c, $messages): array
    {
        $wanted = [];
        foreach ($messages as $m) {
            $payload = (array) $m->payload;
            if ($m->direction === 'in' && ($payload['type'] ?? null) === 'reaction') {
                continue;
            }
            $own = is_string($payload['reply_to'] ?? null) ? PrefixedId::decode(Message::ID_PREFIX, $payload['reply_to']) : null;
            $provider = is_string($payload['context_id'] ?? null) && $payload['context_id'] !== '' ? $payload['context_id'] : null;
            // Un botón tocado también trae `context_id` (el mensaje de las opciones): eso no es una cita.
            if ($own === null && ($provider === null || ! empty($payload['button_payload']) || ! empty($payload['option_reply']))) {
                continue;
            }
            $wanted[$m->id] = [$own, $provider, match ($payload['context_from'] ?? null) {
                'business' => 'out',
                'customer' => 'in',
                default => null,
            }, is_array($payload['quoted'] ?? null) ? $payload['quoted'] : []];
        }
        if ($wanted === []) {
            return [];
        }
        $own = array_values(array_filter(array_column($wanted, 0)));
        $provider = array_values(array_filter(array_column($wanted, 1)));
        $byId = $own === [] ? collect() : Message::query()->where('conversation_id', $c->id)->whereIn('id', $own)->get(['id', 'direction', 'payload'])->keyBy('id');
        $byProvider = $provider === [] || $c->channel_account_id === null ? collect()
            : ProviderMessages::many($c->channel_account_id, $provider, $c->contact_id, ['direction', 'payload']);
        $images = $this->quotedImages($byId->values()->concat($byProvider->values())->all());

        $account = null;
        $out = [];
        foreach ($wanted as $messageId => [$ownId, $providerId, $from, $asked]) {
            $q = ($ownId !== null ? $byId->get($ownId) : null) ?? ($providerId !== null ? $byProvider->get($providerId) : null);
            if ($q === null) {
                // Lo que respondió Imagina Whats de un mensaje que no pasó por la bandeja; si no se le ha preguntado, se pide.
                $out[$messageId] = ['id' => null, 'direction' => $asked['direction'] ?? $from, 'type' => $asked['type'] ?? null, 'text' => $asked['text'] ?? null, 'image' => null];
                $account ??= $c->channel_account_id === null ? false : (ChannelAccount::query()->find($c->channel_account_id) ?? false);
                $message = $messages->firstWhere('id', $messageId);
                if ($account !== false && $message !== null) {
                    FetchQuotedMessage::whenMissing($account, $message);
                }

                continue;
            }
            $qp = (array) $q->payload;
            if (ErasedFile::gone($qp)) {
                $kept = ErasedFile::of($qp) !== null && is_string($qp['text'] ?? null) && trim($qp['text']) !== '' ? mb_substr(trim($qp['text']), 0, 280) : null;
                $out[$messageId] = ['id' => $q->publicId(), 'direction' => $q->direction, 'type' => ErasedFile::of($qp) !== null ? 'erased' : 'revoked', 'text' => $kept, 'image' => null];

                continue;
            }
            $text = is_string($qp['text'] ?? null) ? trim($qp['text']) : '';
            $out[$messageId] = [
                'id' => $q->publicId(),
                'direction' => $q->direction,
                'type' => (string) ($qp['type'] ?? (is_array($qp['wa'] ?? null) ? 'template' : 'text')),
                'text' => $text === '' ? null : mb_substr($text, 0, 280),
                'image' => $images[$q->id] ?? null,
            ];
        }

        return $out;
    }

    /**
     * La foto ya guardada de cada mensaje citado.
     *
     * @param  array<int, Message>  $messages
     * @return array<string, string> por el ID del mensaje
     */
    private function quotedImages(array $messages): array
    {
        $ids = [];
        foreach ($messages as $m) {
            if ((((array) $m->payload)['type'] ?? null) === 'image') {
                $ids[] = $m->id;
            }
        }
        if ($ids === []) {
            return [];
        }

        return MessageAttachment::query()->whereIn('message_id', array_values(array_unique($ids)))->where('kind', 'image')->whereNotNull('disk_path')
            ->get(['id', 'message_id'])->mapWithKeys(fn (MessageAttachment $a): array => [(string) $a->message_id => $a->publicId()])->all();
    }

    /**
     * Las notas del tramo [`from`, `to`) del chat (sin límites: todas, hasta `WINDOW_CAP`), las más nuevas primero.
     *
     * @return list<array<string, mixed>>
     */
    private function notes(Conversation $c, ?CarbonInterface $from, ?CarbonInterface $to): array
    {
        $notes = ConversationNote::query()->where('conversation_id', $c->id)
            ->when($from !== null, fn ($q) => $q->where('created_at', '>=', $from))
            ->when($to !== null, fn ($q) => $q->where('created_at', '<', $to))
            ->latest()->orderByDesc('id')->limit(self::WINDOW_CAP)->get();
        $names = $this->userNames(array_values(array_unique(array_filter($notes->pluck('user_id')->all(), 'is_string'))));
        $flows = self::flowNames($notes->pluck('flow_id')->all());
        // A quiénes nombra con «@» (0.88.0), como quedó escrito, y si es a quien la lee o a uno de sus equipos.
        $me = (string) Auth::id();
        $teams = $me !== '' && $notes->contains(fn (ConversationNote $n): bool => ($n->mentions ?? []) !== []) ? InboxTeam::idsOf($me) : [];
        $mentions = fn (ConversationNote $n): array => array_map(fn (array $m): array => ['label' => (string) $m['label'],
            'me' => isset($m['user']) ? $m['user'] === $me : in_array($m['team'] ?? null, $teams, true)], $n->mentions ?? []);

        return array_values($notes->map(fn (ConversationNote $n) => ['id' => $n->publicId(), 'body' => $n->body, 'mentions' => $mentions($n), 'author' => $n->user_id !== null ? ($names[$n->user_id] ?? null) : ($n->flow_id !== null ? self::flowTitle($flows[$n->flow_id] ?? null) : null),
            'by_ai' => $n->user_id === null && $n->flow_id === null, 'at' => $n->created_at?->toIso8601String(),
            // Instrucción para la IA (0.16.0): vale mientras no la quiten ni se cierre el chat.
            'for_ai' => (bool) $n->for_ai, 'active' => (bool) $n->for_ai && $n->ai_cleared_at === null])->all());
    }

    /**
     * La sugerencia de la IA para el último mensaje del cliente, si nadie lo respondió todavía (modo «te sugiere», o una
     * respuesta que no pasó la revisión de cifras): la bandeja la muestra lista para usar.
     *
     * @return array{id: string, text: string, flagged: bool, sources: list<array{id: string, title: string}>, files: list<array{id: string, name: string}>, message_id: string, approval_topic: string|null}|null
     */
    private function suggestion(Conversation $c): ?array
    {
        $last = Message::query()->where('conversation_id', $c->id)->asked()->orderByDesc('id')->first();
        if ($last === null || RunConversationAgent::answered($c, $last)) {
            return null;
        }
        $turn = AgentTurn::query()->where('conversation_id', $c->id)->where('inbound_message_id', $last->id)->where('status', 'suggested')
            ->where('is_test', false)->latest('id')->first();
        $text = $turn?->suggestion;

        if ($turn === null || ! is_string($text) || trim($text) === '') {
            return null;
        }

        return ['id' => $turn->publicId(), 'text' => $text, 'flagged' => (bool) $turn->flagged,
            // «Según: …» (0.16.0): lo que leyó de la biblioteca para sugerir.
            'sources' => self::sources($turn->validation), 'message_id' => $last->publicId(),
            // Los archivos que mandaría (0.87.0): salen al enviarla, o quedan en el editor al editarla.
            'files' => SendTurnFiles::shown($turn),
            // El revisor en modo sugerencia (0.22.0): el tema delicado que la habría retenido, para marcarla.
            'approval_topic' => $turn->approval_topic,
            // Lo que no sabe y le preguntaría al equipo si respondiera sola (0.87.0), y lo que le pediría permiso para hacer (0.90.0).
            'asks' => TeamQuestionCards::wouldAsk($turn->validation), 'wants' => TeamQuestionCards::wouldAsk($turn->validation, 'approval')];
    }

    /** @return list<array<string, mixed>> las tarjetas «La IA te pregunta» del chat (0.87.0, `TeamQuestionCards`) */
    private function teamQuestions(Conversation $c): array
    {
        $rows = TeamQuestionCards::open($c->id);
        $names = $this->userNames(array_values(array_unique(array_filter(array_map(fn (TeamQuestion $q) => $q->answered_by, $rows)))));

        return array_map(fn (TeamQuestion $q) => TeamQuestionCards::card($q, $names, $c), $rows);
    }

    /**
     * Las respuestas que esperan la aprobación de una persona (0.22.0) de estos chats, en lote: el turno, el tema, cuándo
     * vence y si el cliente escribió después del mensaje que atendía (`stale`). En el chat, también el texto y por qué.
     *
     * @param  array<int, Conversation>  $conversations
     * @return array<string, array<string, mixed>>
     */
    private function reviews(array $conversations, bool $withText = false): array
    {
        $turnIds = [];
        foreach ($conversations as $c) {
            if ($c->ai_review_turn_id !== null) {
                $turnIds[$c->id] = $c->ai_review_turn_id;
            }
        }
        if ($turnIds === []) {
            return [];
        }
        $turns = AgentTurn::query()->whereIn('id', array_values($turnIds))->where('approval_status', 'pending')->get()->keyBy('id');
        $newest = Message::query()->whereIn('conversation_id', array_keys($turnIds))->asked()
            ->groupBy('conversation_id')->selectRaw('conversation_id, max(id) as last_id')->pluck('last_id', 'conversation_id')->all();
        $out = [];
        foreach ($turnIds as $conversationId => $turnId) {
            $turn = $turns->get($turnId);
            if (! $turn instanceof AgentTurn) {
                continue;
            }
            $last = $newest[$conversationId] ?? null;
            $stale = $turn->inbound_message_id !== null && is_string($last) && strcmp($last, (string) $turn->inbound_message_id) > 0;
            $out[$conversationId] = ResolveAgentReview::present($turn, $stale, $withText);
        }

        return $out;
    }

    /**
     * Las fuentes de la biblioteca que leyó un turno (`validation.sources`).
     *
     * @return list<array{id: string, title: string}>
     */
    public static function sources(mixed $validation): array
    {
        $rows = is_array($validation) && is_array($validation['sources'] ?? null) ? $validation['sources'] : [];

        return array_values(array_filter(array_map(fn ($r) => is_array($r) && is_string($r['id'] ?? null) && is_string($r['title'] ?? null)
            ? ['id' => $r['id'], 'title' => $r['title']] : null, array_slice($rows, 0, 5))));
    }

    /**
     * Lo que se entendió de un audio, una foto o un PDF (`payload.transcript`/`vision`), solo con lo que muestra la bandeja.
     *
     * @param  list<string>  $keys
     * @return array<string, mixed>|null
     */
    private static function understood(mixed $state, array $keys): ?array
    {
        if (! is_array($state) || ! is_string($state['status'] ?? null)) {
            return null;
        }

        return array_filter(['status' => $state['status'], 'reason' => $state['reason'] ?? null] + array_intersect_key($state, array_flip($keys)), fn ($v) => $v !== null);
    }

    /** Desde dónde respondió el equipo por fuera de Imagina Growth: en Instagram y Messenger también puede ser Meta Business Suite (0.77.0). */
    private static function phoneApp(?Channel $channel): string
    {
        return $channel !== null && $channel->isSocial() ? $channel->label() : (string) __('la app de WhatsApp');
    }

    /**
     * La historia del chat entre los mensajes (0.8.0): quién lo tomó, cuándo la IA lo pasó a una persona o se pausó, y
     * cuándo se cerró o reabrió. Sin datos personales: actor, tipo y motivo.
     *
     * @return list<array{id: int, kind: string, at: string, actor: array{kind: string, name: string|null}, data: array<string, string|int>}>
     */
    private function events(Conversation $c, ?CarbonInterface $from = null, ?CarbonInterface $to = null): array
    {
        // Ordenar el chat (0.24.0): las etiquetas y los datos del contacto solo cuando los puso la IA (lo de una persona
        // ya se ve en su lugar) o, las etiquetas, una automatización (0.93.0). La calificación del chat de la web (0.26.0, chat-web.md §7.4) va con su puntaje y el
        // comentario que abrió el chat (0.32.0, C12), con la palabra y la red.
        // «Enviar más tarde» (0.32.0, C7): `scheduled {at}`, `scheduled_failed {reason}` y `scheduled_cancelled {user}` (0.84.0, el
        // cliente escribió antes; `user`, quien lo programó); el recordatorio es de una persona.
        // Pedir permiso de promociones (K12): quién preguntó y qué respondió.
        // Tableros (0.43.0): `board {board, column}` o `{board, removed}` cuando alguien la mueve desde el chat.
        // El agente por etapa (0.46.0): `lead_stage {from, to, label, reason}` cuando la IA pasa al lead a otra etapa.
        // Atención medible (0.47.0): `response_late {minutes, user?}` (pasó el tiempo máximo), `rating_asked` (salió la
        // encuesta) y el cierre por inactividad (`status` con `reason = idle`).
        // Llamadas de WhatsApp (0.35.0): `call {status, seconds, user, reason}`, «Llamada de 4 min · la atendió Ana»; desde
        // la 0.36.0 también las que hace el negocio (`direction = out`) y el permiso para llamar (`call_permission`).
        // Pedidos desde el chat (0.48.0): `order_action {kind, status, number, reason?}`. Cobros (0.51.0): `payment_link
        // {status, amount, currency, kind, provider, concept, method?}` cuando el cliente paga el enlace.
        // Seguimiento automático (0.73.0): `follow_up {step, total, channel, via, elsewhere?}` y cuándo alguien (o la IA) lo detuvo.
        // Acciones del chat (0.79.0): `chat_task {kind, status, reason?, name?}` al empezar (`running`) y al terminar.
        // Bloquear (0.80.0): `blocked {scope}` y `unblocked`.
        // Lo que la IA le preguntó al equipo (0.87.0): `team_question`, `team_answered` y `team_question_expired`, con el id de la
        // pregunta; el texto se lee de `ai_team_questions`, donde va cifrado. `order_check {number, waiting_for}`: quedó de avisar de un pedido.
        // Lo que pidió permiso para hacer (0.90.0) usa los mismos, con `kind = approval`, y `team_question_withdrawn` si el cliente ya no lo quiso.
        // Lo que hizo la IA con las acciones del negocio (en la historia desde la 0.90.0): `action {name, status, kind, error?}`, si le pidió confirmar
        // algo al cliente, lo hizo o falló. Lo que solo consultó está al pie de su mensaje («En qué se basó»); lo que autorizó una persona ya lo dice
        // `team_answered`; y `rejected` es un dato que le faltaba y pidió. `review_requested {topic, title?}`: una respuesta que esperó aprobación.
        // Otro asistente en el número (0.87.0): `other_assistant {state, role?}`, con `taken`, `returned` o `passed`.
        // Comprobar quién es en el chat de la web (0.90.0): `identity_check {state, channel?, to?, reason?}`; `to`, tapado.
        // Cómo terminó (0.88.0): va en `status` al cerrar; `outcome` es alguien corrigiéndolo en un chat ya cerrado.
        // Un correo (0.96.0): `other_mail {state, limit?}`, con `in` (lo trajeron de «Otros correos»), `out` («No es un chat») o `held` (mandó más de `limit`
        // en una hora y los demás quedaron allá).
        // Un pago que avisó el banco (0.96.0): `bank_payment {status, amount, currency, concept?}`, con `paid`, `part`, `already`, `noted` o `undone`.
        // Un archivo que se borró (0.88.0): `file_erased {message, what, reason}`. No es una línea: quita el archivo de los mensajes
        // de más arriba que ya estaban en la pantalla.
        $rows = ConversationEvent::query()->where('conversation_id', $c->id)
            ->where(fn ($q) => $q->whereIn('kind', ['handoff', 'team_notified', 'ai_mode', 'assigned', 'unassigned', 'status', 'agent_routed', 'agent_transferred', 'agent_changed', 'visitor_rating', 'payment_confirmed', 'scheduled', 'scheduled_failed', 'scheduled_cancelled', 'comment_reply', 'call', 'call_permission', 'team', 'board', 'lead_stage', 'response_late', 'order_action', 'payment_link', 'chat_form', 'chat_task', 'blocked', 'unblocked', 'team_question', 'team_answered', 'team_question_expired', 'team_question_withdrawn', 'review_requested', 'order_check', 'outcome', 'identity_check', BankPayment::EVENT, HandleInboundEmail::EVENT, EraseClientFile::EVENT, OtherAssistant::EVENT, FollowUpPlan::SENT, FollowUpPlan::OFF, FollowUpPlan::ON, ChatRating::ASKED, TeamOptIn::ASKED, TeamOptIn::ANSWERED])
                ->orWhere(fn ($q) => $q->whereIn('kind', ['label', 'contact_field'])->where('actor', 'ai'))
                ->orWhere(fn ($q) => $q->where('kind', 'label')->where('actor', ChatActor::FLOW))
                ->orWhere(fn ($q) => $q->where('kind', 'action')->whereIn('actor', ['ai', 'contact'])->where('data->status', '!=', 'rejected')
                    ->where(fn ($q) => $q->where('data->kind', '!=', 'read')->orWhere('data->status', '!=', 'succeeded'))))
            ->when($from !== null, fn ($q) => $q->where('created_at', '>=', $from))
            ->when($to !== null, fn ($q) => $q->where('created_at', '<', $to))
            ->orderByDesc('id')->limit(self::WINDOW_CAP)->get()->reverse()->values();
        $people = [];
        foreach ($rows as $e) {
            if (! in_array($e->actor, ['ai', 'system', 'contact', ChatActor::FLOW, BusinessAppMessages::ACTOR], true)) {
                $people[] = $e->actor;
            }
            $user = PrefixedId::decode(User::ID_PREFIX, (string) ($e->data['user'] ?? ''));
            if ($user !== null) {
                $people[] = $user;
            }
        }
        $names = $this->userNames(array_values(array_unique($people)));
        $flowOf = fn (ConversationEvent $e): ?string => $e->actor === ChatActor::FLOW ? PrefixedId::decode(Flow::ID_PREFIX, is_string($e->data['flow'] ?? null) ? $e->data['flow'] : null) : null;
        $flows = self::flowNames($rows->map($flowOf)->all());
        $questions = TeamQuestionCards::texts($rows->map(fn (ConversationEvent $e) => $e->data['question'] ?? null)->all());
        $proven = self::identityNames($c, $rows);

        return array_values($rows->map(function (ConversationEvent $e) use ($names, $flows, $flowOf, $questions, $proven, $c): array {
            $data = (array) ($e->data ?? []);
            $asked = is_string($data['question'] ?? null) ? ($questions[$data['question']] ?? null) : null;
            $user = PrefixedId::decode(User::ID_PREFIX, (string) ($data['user'] ?? ''));

            return [
                'id' => (int) $e->id,
                'kind' => $e->kind,
                'at' => $e->created_at->toIso8601String(),
                'actor' => match ($e->actor) {
                    'ai' => ['kind' => 'ai', 'name' => null],
                    'system' => ['kind' => 'system', 'name' => null],
                    BusinessAppMessages::ACTOR => ['kind' => 'phone', 'name' => self::phoneApp($this->accountChannel($c->channel_account_id))],
                    'contact' => ['kind' => 'contact', 'name' => null],
                    'api' => ['kind' => 'user', 'name' => (string) __('Otro sistema (API)')],
                    // Lo que hizo una automatización (0.93.0; el formulario que manda, 0.81.0), con cuál fue: el panel la abre.
                    ChatActor::FLOW => ['kind' => 'user', 'name' => self::flowTitle($flows[(string) $flowOf($e)] ?? null)] + (isset($flows[(string) $flowOf($e)]) ? ['flow' => (string) $data['flow']] : []),
                    default => ['kind' => 'user', 'name' => $names[$e->actor] ?? null],
                },
                'data' => array_filter([
                    'reason' => isset($data['reason']) ? (string) $data['reason'] : null,
                    'mode' => isset($data['mode']) ? (string) $data['mode'] : null,
                    'to' => isset($data['to']) ? (string) $data['to'] : null,
                    // Varios agentes (0.23.0): `agent_routed {to, rule, topic}`, `agent_transferred {from, to, reason}` y
                    // `agent_changed {from, to}`, con claves (la SPA pone los nombres con `ai_agents`).
                    'from' => isset($data['from']) ? (string) $data['from'] : null,
                    'rule' => isset($data['rule']) && is_numeric($data['rule']) ? (int) $data['rule'] : null,
                    'topic' => isset($data['topic']) ? (string) $data['topic'] : null,
                    'scope' => isset($data['scope']) ? (string) $data['scope'] : null,
                    'what' => isset($data['what']) ? (string) $data['what'] : null,
                    'message' => $e->kind === EraseClientFile::EVENT && is_string($data['message'] ?? null) ? $data['message'] : null,
                    'send_at' => $e->kind === 'scheduled' && isset($data['at']) ? (string) $data['at'] : null,
                    // 0.24.1: la IA pasó el chat por una falla suya y sigue respondiendo mientras nadie lo toma.
                    'ai_keeps' => $e->kind === 'handoff' && ($data['ai_keeps'] ?? false) === true ? 1 : null,
                    // 0.32.0 (K12): «Sí, quiero» o «No, gracias» al pedir permiso de promociones.
                    'answer' => $e->kind === TeamOptIn::ANSWERED && in_array($data['answer'] ?? null, ['yes', 'no'], true) ? (string) $data['answer'] : null,
                    // 0.87.0: qué le preguntó la IA al equipo y qué le contestaron.
                    'question' => $asked['question'] ?? null,
                    'reply' => $e->kind === 'team_answered' ? ($asked['answer'] ?? null) : null,
                    // 0.90.0: qué decidió quien lo autorizó o no, el motivo que dio y lo que cambió antes de hacerlo.
                    'decision' => $e->kind === 'team_answered' ? ($asked['decision'] ?? null) : null,
                    'why' => $e->kind === 'team_answered' ? ($asked['why'] ?? null) : null,
                    'changes' => $e->kind === 'team_answered' ? ($asked['changes'] ?? null) : null,
                    // Y de qué pedido quedó de avisar, con lo que espera la persona (shipment | payment | status).
                    'waiting_for' => $e->kind === 'order_check' && is_string($data['waiting_for'] ?? null) ? $data['waiting_for'] : null,
                    'user' => $user !== null ? ($names[$user] ?? null) : null,
                    // Equipos (0.39.0): `team {team}` y `assigned {user, team?, via?}` con el nombre del equipo.
                    'team' => isset($data['team']) ? ($this->teamOf(PrefixedId::decode(InboxTeam::ID_PREFIX, (string) $data['team']))['name'] ?? null) : null,
                    // 0.24.0: `label {added}` y `contact_field {labels}` de la IA, en una línea cada uno.
                    'labels' => $e->kind === 'label' && ($data['added'] ?? []) !== [] ? implode(', ', array_map('strval', (array) $data['added'])) : null,
                    'labels_removed' => $e->kind === 'label' && ($data['removed'] ?? []) !== [] ? implode(', ', array_map('strval', (array) $data['removed'])) : null,
                    'fields' => $e->kind === 'contact_field' && ($data['labels'] ?? []) !== [] ? implode(', ', array_map('strval', (array) $data['labels'])) : null,
                    'score' => $e->kind === 'visitor_rating' && is_int($data['score'] ?? null) ? $data['score'] : null,
                    // 0.32.0 (C4): `payment_confirmed {order, number}`, «Laura confirmó el pago del pedido #1042».
                    'number' => isset($data['number']) ? (string) $data['number'] : null,
                    // 0.96.0 (`payment_confirmed`): con el aviso del banco.
                    'bank' => $e->kind === 'payment_confirmed' && ($data['bank'] ?? false) === true ? 1 : null,
                    // 0.32.0, C12: la palabra que comentó y dónde (`facebook` | `instagram`).
                    'keyword' => $e->kind === 'comment_reply' && is_string($data['keyword'] ?? null) ? $data['keyword'] : null,
                    'network' => $e->kind === 'comment_reply' && is_string($data['network'] ?? null) ? $data['network'] : null,
                    // 0.35.0: cómo terminó la llamada y cuánto duró (sin audio ni texto de la llamada).
                    'call_status' => $e->kind === 'call' && is_string($data['status'] ?? null) ? $data['status'] : null,
                    'seconds' => $e->kind === 'call' && is_int($data['seconds'] ?? null) ? $data['seconds'] : null,
                    'direction' => $e->kind === 'call' && ($data['direction'] ?? null) === 'out' ? 'out' : null,
                    // 0.36.0: `call_permission {state, kind?, via?, expires_at?}` (pedido, dado, negado o quitado).
                    // Y 0.87.0: `other_assistant {state, role?}` (otro lo tomó, volvió a llegar aquí o nos lo pasaron).
                    // Y 0.90.0: `identity_check {state, channel?, to?, reason?}`, con el nombre de quién es.
                    'state' => in_array($e->kind, ['call_permission', OtherAssistant::EVENT, HandleInboundEmail::EVENT, 'identity_check'], true) && is_string($data['state'] ?? null) ? $data['state'] : null,
                    'limit' => $e->kind === HandleInboundEmail::EVENT && is_int($data['limit'] ?? null) ? $data['limit'] : null,
                    'role' => $e->kind === OtherAssistant::EVENT && is_string($data['role'] ?? null) ? $data['role'] : null,
                    'permission' => $e->kind === 'call_permission' && is_string($data['kind'] ?? null) ? $data['kind'] : null,
                    // El permiso de llamar (cómo llegó) o, en `assigned` (0.39.0), por qué le llegó: rule | team | sticky | turns | least_busy | late (nadie respondió a tiempo, 0.81.0).
                    // «Si el cliente dice…» (0.93.0): la idea del negocio que lo mandó ahí.
                    'says' => is_string($data['says'] ?? null) ? $data['says'] : null,
                    'via' => match (true) {
                        $e->kind === 'call_permission' && is_string($data['via'] ?? null) => $data['via'],
                        $e->kind === 'assigned' && in_array($data['via'] ?? null, ['rule', 'team', 'sticky', 'turns', 'least_busy', 'late', 'shared'], true) => (string) $data['via'],
                        default => null,
                    },
                    'until' => $e->kind === 'call_permission' && is_string($data['expires_at'] ?? null) ? $data['expires_at'] : null,
                    // «Posponer» (0.88.0): hasta cuándo quedó en espera.
                    ...($e->kind === 'status' && is_string($data['until'] ?? null) ? ['until' => $data['until']] : []),
                    // Tableros (0.43.0): `board {board, column}` o `{board, removed}`, con los nombres de cuando se movió.
                    'board' => $e->kind === 'board' && is_string($data['board'] ?? null) ? $data['board'] : null,
                    'column' => $e->kind === 'board' && is_string($data['column'] ?? null) ? $data['column'] : null,
                    'removed' => $e->kind === 'board' && ($data['removed'] ?? false) === true ? 1 : null,
                    // 0.46.0: el nombre de la etapa a la que la IA pasó al lead (`to` es la clave y `reason` el porqué).
                    'stage' => $e->kind === 'lead_stage' && is_string($data['label'] ?? null) ? $data['label'] : null,
                    // 0.48.0 y 0.51.0: qué pedido o cobro y en qué quedó.
                    'kind' => $asked['kind'] ?? (in_array($e->kind, ['order_action', 'payment_link', 'chat_form', 'chat_task', 'action'], true) && is_string($data['kind'] ?? null) ? $data['kind'] : null),
                    'status' => in_array($e->kind, ['order_action', 'payment_link', 'chat_form', 'chat_task', 'action', BankPayment::EVENT], true) && is_string($data['status'] ?? null) ? $data['status'] : null,
                    // 0.52.0: el formulario (`chat_form {kind, status, outcome?, name}`): sent | deferred | answered y en qué quedó.
                    'outcome' => $e->kind === 'chat_form' && is_string($data['outcome'] ?? null) ? $data['outcome'] : null,
                    'name' => $proven[$e->id] ?? (in_array($e->kind, ['chat_form', 'chat_task', 'action'], true) && is_string($data['name'] ?? null) && $data['name'] !== '' ? $data['name'] : null),
                    'error' => $e->kind === 'action' && is_string($data['error'] ?? null) ? $data['error'] : null,
                    'title' => $e->kind === 'review_requested' && is_string($data['title'] ?? null) ? $data['title'] : null,
                    'amount' => in_array($e->kind, ['payment_link', BankPayment::EVENT], true) && is_string($data['amount'] ?? null) ? $data['amount'] : null,
                    // Lo que queda cobrado si devolvieron solo una parte (0.84.0): sin esto la línea decía que ya no cuenta como venta.
                    'left' => $e->kind === 'payment_link' && is_string($data['left'] ?? null) ? $data['left'] : null,
                    // Lo que costaba si pagó menos (`short`, 0.85.0): sin esto la línea decía «$100.000 de $0».
                    'expected' => $e->kind === 'payment_link' && is_string($data['expected'] ?? null) ? $data['expected'] : null,
                    'currency' => in_array($e->kind, ['payment_link', BankPayment::EVENT], true) && is_string($data['currency'] ?? null) ? $data['currency'] : null,
                    'provider' => $e->kind === 'payment_link' && is_string($data['provider'] ?? null) ? $data['provider'] : null,
                    'concept' => in_array($e->kind, ['payment_link', BankPayment::EVENT], true) && is_string($data['concept'] ?? null) ? $data['concept'] : null,
                    'method' => $e->kind === 'payment_link' && is_string($data['method'] ?? null) ? $data['method'] : null,
                    // 0.73.0: cuál de los seguimientos salió y por qué canal (`elsewhere`: por uno distinto al del chat).
                    'step' => $e->kind === FollowUpPlan::SENT && is_int($data['step'] ?? null) ? $data['step'] : null,
                    'total' => $e->kind === FollowUpPlan::SENT && is_int($data['total'] ?? null) ? $data['total'] : null,
                    'channel' => ($e->kind === 'identity_check' || ($e->kind === FollowUpPlan::SENT && ($data['elsewhere'] ?? false) === true)) && is_string($data['channel'] ?? null) ? $data['channel'] : null,
                    // 0.88.0: cómo terminó, al cerrarlo (`status`) o al corregirlo (`outcome`; sin esto, se lo quitaron).
                    'result' => in_array($e->kind, ['status', 'outcome'], true) && is_string($data['outcome'] ?? null) ? $this->outcome($c->workspace_id, $data['outcome'], $data['outcome_name'] ?? null)['name'] : null,
                    // 0.47.0: el tiempo máximo que pasó la espera.
                    'minutes' => $e->kind === 'response_late' && is_int($data['minutes'] ?? null) ? $data['minutes'] : null,
                ], fn ($v) => $v !== null),
            ];
        })->all());
    }

    /**
     * De quién habla cada línea de «Comprobar quién es» (0.90.0): de quien es el chat, de quien es la cuenta de la tienda con la que entró
     * o de quien es el chat donde siguió.
     *
     * @param  Collection<int, ConversationEvent>  $rows
     * @return array<int, string>
     */
    private static function identityNames(Conversation $c, Collection $rows): array
    {
        $rows = $rows->where('kind', 'identity_check');
        $chats = $rows->map(fn (ConversationEvent $e) => PrefixedId::decode(Conversation::ID_PREFIX, (string) ($e->data['chat'] ?? '')))->filter()->all();
        $owners = $chats === [] ? [] : Conversation::query()->whereIn('id', $chats)->pluck('contact_id', 'id')->all();
        $who = $rows->mapWithKeys(fn (ConversationEvent $e): array => [$e->id => match ($e->data['state'] ?? null) {
            'verified' => $c->contact_id,
            'moved' => $owners[PrefixedId::decode(Conversation::ID_PREFIX, (string) ($e->data['chat'] ?? '')) ?? ''] ?? null,
            'account' => PrefixedId::decode(Contact::ID_PREFIX, (string) ($e->data['contact'] ?? '')),
            default => null,
        }])->filter();
        $names = $who->isEmpty() ? collect() : Contact::query()->whereIn('id', $who->unique()->values()->all())->get()->mapWithKeys(fn (Contact $p): array => [$p->id => $p->displayName()]);

        return $who->map(fn (string $id): string => (string) ($names[$id] ?? ''))->filter(fn (string $name): bool => $name !== '')->all();
    }

    /** @return array{key: string, name: string, avatar: string|null}|null */
    private function aiAgent(Conversation $c): ?array
    {
        $map = $this->agentMap($c->workspace_id);
        if ($map === null) {
            return null;
        }

        // Un agente que ya no está publicado: el chat vuelve al principal en el siguiente turno.
        return $map['byId'][(string) ($c->ai_agent_id ?? '')] ?? $map['byId'][''];
    }

    /**
     * Los agentes publicados por id interno (`''` = el principal) y en lista, una vez por espacio de trabajo; null sin
     * agentes además del principal.
     *
     * @return array{byId: array<string, array{key: string, name: string, avatar: string|null}>, list: list<array{key: string, name: string, avatar: string|null}>}|null
     */
    private function agentMap(string $workspaceId): ?array
    {
        if (! array_key_exists($workspaceId, $this->agentMaps)) {
            $agents = AgentProfile::publishedFor($workspaceId);
            $map = null;
            if ($agents !== []) {
                $main = AgentConfig::mainBrief(AgentSettings::current($workspaceId));
                $map = ['byId' => ['' => $main], 'list' => [$main]];
                foreach ($agents as $agent) {
                    $map['byId'][(string) $agent->id] = $agent->brief();
                    $map['list'][] = $agent->brief();
                }
            }
            $this->agentMaps[$workspaceId] = $map;
        }

        return $this->agentMaps[$workspaceId];
    }

    /**
     * Un resultado de cierre con el nombre y el color de hoy (0.88.0); si el negocio ya no lo tiene, el nombre que tenía entonces.
     *
     * @return array{key: string, name: string, color: string}
     */
    private function outcome(string $workspaceId, string $key, mixed $was = null): array
    {
        $this->outcomeMaps[$workspaceId] ??= CloseOutcomes::map(app(CurrentWorkspace::class)->get());

        return $this->outcomeMaps[$workspaceId][$key] ?? ['key' => $key, 'name' => is_string($was) && $was !== '' ? $was : (string) __('Un resultado que ya no existe'), 'color' => 'gray'];
    }

    private function workspaceOf(Conversation $c): Workspace
    {
        return RequestMemo::current()->remember('inbox.workspace', (string) $c->workspace_id, fn (): Workspace => Workspace::query()->findOrFail($c->workspace_id), 4);
    }

    /**
     * Para el número del menú y de la pestaña y los avisos con la app abierta (0.9.0): cuántos chats del negocio que la persona
     * ve tienen mensajes sin leer, cuántos esperan a una persona (`waiting`, el mismo número del Inicio y de la lista, 0.84.0) y
     * cuántos de esos los pasó la IA (`needs_person`, para avisar «La IA te pasó un chat» cuando sube). `teams` (0.78.0), si está en alguno: sus equipos,
     * para avisarle de los chats sin dueño que esperan en la cola de uno. `questions` (0.87.0), si hay: en cuántos le pregunta algo la IA.
     *
     * @return array{unread: int, needs_person: int, waiting: int, questions?: int, teams?: list<string>, comments?: int}
     */
    public function badge(string $userId, bool $seesAll): array
    {
        // Los mismos números de la lista (`counts`): solo los abiertos (0.26.1, E11).
        $open = $this->openCounts($this->visible(Conversation::query(), $userId, $seesAll), $userId, app(CurrentWorkspace::class)->id());

        $teams = array_map(fn (string $id): string => PrefixedId::encode(InboxTeam::ID_PREFIX, $id), InboxTeam::idsOf($userId));
        $comments = CommentInbox::waiting(app(CurrentWorkspace::class)->id());

        return ['unread' => $open['unread'], 'needs_person' => $open['handed'], 'waiting' => $open['needs_person']] + ($open['ai_question'] > 0 ? ['questions' => $open['ai_question']] : []) + ($teams !== [] ? ['teams' => $teams] : []) + ($comments > 0 ? ['comments' => $comments] : []);
    }

    /**
     * Los números de los chats abiertos en **una** consulta (0.72.0, docs/rendimiento.md §9.4; antes eran seis, y la lista
     * se pide todo el tiempo). Los personales van aparte y no cuentan en los demás; `needs_person` es la regla de
     * `WaitingChats` y `handed`, los que pasó la IA (con uno de sus `HOLDS`).
     *
     * Quién es personal se compara con la lista de esos contactos, que son pocos (0.84.0): buscarlo por cada chat abierto
     * tardaba 400 ms con 15.000. Si pasan de `PERSONAL_LIST`, por la subconsulta de antes.
     *
     * @param  Builder<Conversation>  $visible
     * @return array{mine: int, unassigned: int, unread: int, needs_person: int, handed: int, ownerless: int, ai_review: int, ai_question: int, personal: int}
     */
    private function openCounts(Builder $visible, string $userId, string $workspaceId): array
    {
        $cutoff = WaitingChats::inboxCutoff($workspaceId);
        $open = $visible->where('status', 'open')->toBase()->select(['assignee_id', 'unread_count', 'ai_hold', 'ai_review_turn_id', 'awaiting_since']);
        // `personal`: con valor si el contacto del chat no es del negocio (familia, equipo…); null si es un cliente.
        $people = ContactRelationship::nonBusinessIds()->limit(self::PERSONAL_LIST + 1)->toBase()->pluck('id')->all();
        match (true) {
            $people === [] => $open->selectRaw('NULL AS personal'),
            count($people) <= self::PERSONAL_LIST => $open->selectRaw('IF(contact_id IN ('.implode(',', array_fill(0, count($people), '?')).'), 1, NULL) AS personal', $people),
            default => $open->selectSub(ContactRelationship::nonBusinessIds()->whereColumn('contacts.id', 'conversations.contact_id')->toBase(), 'personal'),
        };
        // Donde la IA le preguntó algo al equipo (0.87.0): casi siempre ninguno, y entonces no se compara nada.
        $asking = WaitingChats::asking([$workspaceId]);
        match (true) {
            $asking === [] => $open->selectRaw('0 AS asking'),
            is_array($asking) => $open->selectRaw('id IN ('.implode(',', array_fill(0, count($asking), '?')).') AS asking', $asking),
            default => $open->selectSub($asking->whereColumn('ai_team_questions.conversation_id', 'conversations.id')->select(DB::raw('1'))->limit(1), 'asking'),
        };
        $holds = implode(',', WaitingChats::HOLDS);
        $row = (array) DB::query()->fromSub($open, 'c')->selectRaw(
            'SUM(personal IS NULL AND assignee_id = ?) AS mine, SUM(personal IS NULL AND assignee_id IS NULL) AS unassigned,
             SUM(personal IS NULL AND unread_count > 0) AS unread, SUM(personal IS NULL AND (FIND_IN_SET(ai_hold, ?) > 0 OR awaiting_since <= ? OR asking)) AS needs_person,
             SUM(personal IS NULL AND FIND_IN_SET(ai_hold, ?) > 0) AS handed, SUM(personal IS NULL AND ai_review_turn_id IS NOT NULL) AS ai_review, SUM(personal IS NULL AND asking) AS ai_question,
             SUM(personal IS NULL AND assignee_id IS NULL AND (FIND_IN_SET(ai_hold, ?) > 0 OR awaiting_since <= ? OR asking)) AS ownerless,
             SUM(personal IS NOT NULL AND unread_count > 0) AS personal',
            [$userId, $holds, $cutoff, $holds, $holds, $cutoff])->first();

        return ['mine' => (int) ($row['mine'] ?? 0), 'unassigned' => (int) ($row['unassigned'] ?? 0), 'unread' => (int) ($row['unread'] ?? 0),
            'needs_person' => (int) ($row['needs_person'] ?? 0), 'handed' => (int) ($row['handed'] ?? 0), 'ownerless' => (int) ($row['ownerless'] ?? 0), 'ai_review' => (int) ($row['ai_review'] ?? 0),
            'ai_question' => (int) ($row['ai_question'] ?? 0), 'personal' => (int) ($row['personal'] ?? 0)];
    }

    /**
     * Lo justo para el aviso de un mensaje nuevo con la app abierta (0.9.0): nombre del contacto, canal y el comienzo del
     * último mensaje del cliente. Se pide desde el navegador de quien ve el chat; el push
     * arma el suyo con `ChatPreview`.
     *
     * @return array{id: string, name: string, channel: string, preview: string|null, type: string, assignee: string|null, ai_hold: string|null, question: string|null, question_kind?: string}
     */
    public function peek(Conversation $c): array
    {
        $asking = TeamQuestionCards::asking($c->id);
        $contact = Contact::query()->find($c->contact_id);
        $channel = $this->accountChannel($c->channel_account_id);
        $last = Message::query()->where('conversation_id', $c->id)->asked()->orderByDesc('id')->first();
        $text = $last !== null && is_string(((array) $last->payload)['text'] ?? null) ? (string) ((array) $last->payload)['text'] : null;

        return [
            'id' => $c->publicId(),
            'name' => $contact !== null ? self::name($contact, $channel) : __('Sin nombre'),
            'channel' => $channel->value,
            'preview' => $text !== null ? mb_substr($text, 0, 120) : null,
            'type' => $last !== null ? (string) (((array) $last->payload)['type'] ?? 'text') : 'text',
            'assignee' => $c->assignee_id !== null ? PrefixedId::encode(User::ID_PREFIX, $c->assignee_id) : null,
            'ai_hold' => $c->ai_hold,
            // Lo que la IA espera que contesten (0.87.0) o autoricen (0.90.0); null si nada.
            'question' => $asking?->question,
        ] + ($asking?->isApproval() === true ? ['question_kind' => 'approval'] : []);
    }

    /** @return array<string, mixed> el panel del contacto al lado del chat */
    public function panel(Workspace $workspace, Conversation $c): array
    {
        $contact = Contact::query()->find($c->contact_id);
        if ($contact === null) {
            return [];
        }
        $ids = ExportContactData::contactIds($contact);
        $orders = Order::query()->whereIn('contact_id', $ids)->where('status', '<>', 'trash')->latest('created_at')->limit(5)->get();
        // «Confirmar pago» (0.32.0, C4): el sitio de cada pedido, una consulta.
        $sites = Site::query()->whereIn('id', $orders->pluck('site_id')->unique()->values()->all())->get()->keyBy('id');
        // Pedidos desde el chat (0.48.0): la pregunta abierta de cada pedido, una consulta.
        $openActions = OrderAction::query()->whereIn('order_id', $orders->pluck('id')->all())->whereIn('status', OrderActions::OPEN)
            ->where(fn ($q) => $q->where('status', 'link_sent')->orWhere('expires_at', '>', now()))
            ->latest('created_at')->get()->groupBy('order_id');
        // Envíos (0.49.0): el último envío de cada pedido, una consulta.
        $shipments = ShipmentFacts::forOrders($workspace->id, array_values($orders->pluck('id')->map(fn ($id) => (string) $id)->all()));
        $cart = Cart::query()->whereIn('contact_id', $ids)->whereIn('status', ['active', 'abandoned'])->latest('last_activity_at')->first();
        $tier = $contact->getAttribute('tier_id') !== null ? DB::table('loyalty_tiers')->where('id', $contact->getAttribute('tier_id'))->value('name') : null;
        $segments = DB::table('segment_memberships as m')->join('segments as s', 's.id', '=', 'm.segment_id')
            ->where('m.workspace_id', $workspace->id)->whereIn('m.contact_id', $ids)->orderBy('s.name')->limit(6)->pluck('s.name')->all();
        $origin = Message::query()->where('conversation_id', $c->id)->where('direction', 'in')->oldest('created_at')->first();
        $originPayload = $origin !== null ? (array) $origin->payload : [];

        return [
            'contact' => [
                'id' => $contact->publicId(),
                'name' => self::name($contact, $this->accountChannel($c->channel_account_id)),
                'phone' => is_string($contact->phone) ? Pii::maskPhone($contact->phone) : null,
                'city' => $contact->getAttribute('city'),
                'lifecycle_stage' => $contact->getAttribute('lifecycle_stage'),
                'orders_count' => (int) $contact->getAttribute('orders_count'),
                'revenue_total' => (string) ($contact->getAttribute('revenue_total_ws') ?? '0'),
                'rfm_segment' => $contact->getAttribute('rfm_segment'),
                'points' => (int) $contact->getAttribute('points_balance'),
                'tier' => $tier,
                'wallet' => (string) ($contact->getAttribute('wallet_balance_ws') ?? '0'),
            ],
            'orders' => $orders->map(fn (Order $o) => ['id' => $o->publicId(), 'number' => $o->getAttribute('number'), 'status' => $o->status, 'total' => (string) $o->total,
                'currency' => $o->getAttribute('currency'), 'created_at' => $o->created_at?->toIso8601String(),
                // Pendiente de pago con su enlace de WooCommerce (0.16.0): el chat ofrece «Enviar enlace de pago».
                'can_pay' => ! $o->is_paid && $o->pay_url !== null,
                // Confirmar el pago de una transferencia desde el chat (0.32.0, C4): `confirm_blocked` dice por qué el
                // sitio no lo deja (`plugin_old`, `site_off`) para que el botón lo explique en vez de fallar.
                'can_confirm' => ChatPayments::confirmable($o),
                'confirm_blocked' => ChatPayments::confirmable($o) ? ChatPayments::blocked($sites->get($o->site_id)) : null,
                // Cancelar, cambiar la dirección o pagar ya (0.48.0): por qué no se puede cada una (null = se puede) y la
                // pregunta que espera al cliente.
                'actions' => self::orderActions($o, $sites->get($o->site_id)),
                'open_action' => ($open = $openActions->get($o->id)?->first()) !== null ? OrderActionController::present($open) : null,
                'shipment' => $shipments[(string) $o->id] ?? null])->all(),
            'cart' => $cart === null ? null : [
                'status' => $cart->status, 'items_count' => (int) $cart->getAttribute('items_count'), 'subtotal' => (string) $cart->getAttribute('subtotal'),
                'currency' => $cart->getAttribute('currency'), 'items' => array_values(array_map(fn ($i) => ['name' => is_array($i) ? ($i['name'] ?? null) : null, 'qty' => is_array($i) ? ($i['qty'] ?? 1) : 1], array_slice((array) $cart->items, 0, 5))),
                'restore_url' => self::safe(fn () => CartRestoreLink::for($cart)),
            ],
            'segments' => $segments,
            'last_product_viewed' => $this->lastViewed($workspace, $ids),
            'origin' => [
                // Una respuesta a una historia de Instagram no es un anuncio (Fase 5).
                'ad' => isset($originPayload['ctwa_clid']) || (isset($originPayload['referral_source']) && $originPayload['referral_source'] !== 'story'),
                'source' => $originPayload['referral_source'] ?? null,
                'first_source' => $contact->getAttribute('first_source'),
                // Ventana gratis del anuncio (0.45.0): «Responde antes de…» o «Gratis hasta…»; null si no aplica.
                'ad_window' => AdFreeWindow::state($c),
            ],
        ];
    }

    /**
     * @param  array<string, string>  $users
     * @param  array<string, string>  $whatsapp  contacto → su conversación de WhatsApp (solo los de conversaciones web)
     * @param  CarbonInterface  $cutoff  desde cuándo un mensaje sin respuesta ya espera a una persona (`WaitingChats::cutoff`)
     * @param  bool  $asks  la IA le preguntó algo al equipo en este chat (0.87.0)
     * @return array<string, mixed>
     */
    private function summary(Conversation $c, ?Contact $contact, array $users, array $whatsapp, CarbonInterface $cutoff, bool $asks): array
    {
        $window = $c->window_expires_at;
        $channel = $this->accountChannel($c->channel_account_id);
        $unofficial = $this->accountUnofficial($c->channel_account_id);
        $state = ConversationWindow::state($channel, $window, $c->last_inbound_at, null, $unofficial);
        // Sin ventana de 24 h: WhatsApp no oficial (0.9.0) y el chat de la web (0.21.0).
        $noWindow = $unofficial || $channel->hasNoWindow();

        return [
            'id' => $c->publicId(),
            'contact' => $contact === null ? null : ['id' => $contact->publicId(), 'name' => self::name($contact, $channel), 'relationship' => $contact->getAttribute('relationship')],
            'channel' => $channel->value,
            // De qué es el hilo, si es un correo (0.96.0).
            'subject' => $c->isMail() ? $c->subject : null,
            'window_state' => $state,
            'human_agent_until' => $state === ConversationWindow::HUMAN_AGENT ? $c->last_inbound_at?->copy()->addDays(ConversationWindow::HUMAN_AGENT_DAYS)->toIso8601String() : null,
            'status' => $c->status,
            'assignee' => $c->assignee_id !== null ? ['id' => PrefixedId::encode(User::ID_PREFIX, $c->assignee_id), 'name' => $users[$c->assignee_id] ?? null] : null,
            'team' => $this->teamOf($c->team_id),
            'labels' => array_values((array) $c->labels),
            'intent' => $c->intent,
            'ai_mode' => $c->ai_mode,
            'ai_hold' => $c->ai_hold,
            'ai_resume_at' => self::iso($c->ai_resume_at),
            'handoff_reason' => $c->handoff_reason,
            'unread_count' => (int) $c->unread_count,
            // Cómo terminó la última vez que se cerró (0.88.0, `Outcomes\ChatOutcome`); `outcome_at` sin `outcome`: se cerró sin decirlo.
            'outcome' => $c->outcome !== null ? $this->outcome($c->workspace_id, $c->outcome) : null,
            'outcome_at' => self::iso($c->outcome_at),
            // Bloqueado (0.80.0, `ChatBlock`): desde cuándo y hasta dónde llega.
            'blocked' => $c->isBlocked() ? ['at' => self::iso($c->blocked_at), 'scope' => (string) $c->blocked_scope] : null,
            // Lo atiende otro asistente conectado al número (0.87.0, `OtherAssistant`): desde cuándo se sabe, o null.
            'other_assistant' => OtherAssistant::holds($c) ? self::iso($c->other_assistant_at) : null,
            'last_message_at' => $c->last_message_at?->toIso8601String(),
            'awaiting_since' => self::iso($c->getAttribute('awaiting_since')),
            // Desde cuándo espera a una persona, o null (0.88.0): la misma regla de «Esperan» y de «Ahora».
            'waiting_since' => self::iso(WaitingChats::since($c, $contact, $cutoff, $asks)),
            // Atención medible (0.47.0): la espera en curso pasó el tiempo máximo de respuesta.
            'late' => ServiceLevel::isLate(WaitingChats::clock($c), $c->getAttribute('response_late_at')),
            'window_expires_at' => $noWindow ? null : $window?->toIso8601String(),
            'window_open' => $noWindow || ($window !== null && $window->isFuture()),
            // WhatsApp no oficial (Imagina Whats, Zender) y chat de la web: sin ventana de 24 h ni plantillas; se escribe siempre.
            'no_window' => $noWindow,
            'first_response_seconds' => $c->first_response_seconds,
            // El agente que atiende (0.23.0): null sin agentes además del principal.
            'ai_agent' => $this->aiAgent($c),
            // Chat de la web (0.21.0, docs/diseno/chat-web.md §3.6): si el visitante sigue en la página, cuál, de dónde llegó
            // y su conversación de WhatsApp, si tiene una («Seguir por WhatsApp» en el perfil).
            'visitor' => $channel === Channel::Web ? WebChatPresence::visitor($c->workspace_id, $c->id)
                + ['whatsapp_conversation_id' => $whatsapp[(string) $c->contact_id] ?? null] : null,
        ];
    }

    /**
     * @param  array<string, string>  $users
     * @return array{direction: string, text: string|null, type: string, erased: string|null, file: string|null, by: string|null, author: array{kind: string, name: string|null}|null, at: string|null, undelivered: string|null}
     */
    private static function preview(Message $m, ?string $author, array $users, string $userId): array
    {
        $payload = (array) $m->payload;
        $text = is_string($payload['text'] ?? null) ? (string) $payload['text'] : (is_array($payload['wa'] ?? null) ? '['.($payload['wa']['name'] ?? 'plantilla').']' : null);

        // `type` (0.9.0): la lista dice «Foto», «Audio» o «Documento» cuando el mensaje es un archivo sin texto, también si lo mandó
        // el negocio (0.87.0). `file`: cómo se llama.
        // `by` (0.23.2): `ai` cuando el último mensaje lo escribió la IA, para que la lista diga «IA:» y no «Tú:».
        // `author` (0.81.0): si no fue la IA, quién lo escribió. «Tú» es solo de quien mira la lista.
        // `undelivered` (0.84.0): por qué no salió, en palabras; la fila dice «No salió tu mensaje».
        // `erased` (0.88.0): qué era el archivo que el equipo borró, para decir «Foto borrada».
        $erased = ErasedFile::of($payload);

        return ['direction' => $m->direction, 'text' => $text !== null ? mb_substr($text, 0, 90) : null, 'type' => $erased !== null ? 'erased' : (string) ($payload['type'] ?? $payload['media']['type'] ?? 'text'),
            'erased' => $erased['what'] ?? null,
            'file' => self::fileName($payload), 'by' => $m->direction === 'out' && $author === 'ai' ? 'ai' : null, 'author' => $m->direction === 'out' && $author !== 'ai' ? self::previewAuthor($m, $author, $users, $userId) : null,
            'at' => $m->created_at?->toIso8601String(),
            'undelivered' => self::undelivered($m, $author)];
    }

    /**
     * El nombre del archivo de un mensaje, tal como lo ve la otra persona, o null.
     *
     * @param  array<string, mixed>  $payload
     */
    private static function fileName(array $payload): ?string
    {
        $name = $payload['media']['filename'] ?? null;

        return is_string($name) && trim($name) !== '' ? mb_substr(trim($name), 0, 120) : null;
    }

    /**
     * Por qué no salió el último mensaje, si alguien esperaba que saliera: una campaña que se canceló, una automatización que ya no
     * aplicaba o lo que la IA dejó porque el equipo se encargó antes no se marcan en la lista.
     */
    private static function undelivered(Message $m, ?string $author): ?string
    {
        if ($m->direction !== 'out' || ! in_array($m->status, Undelivered::STATUSES, true)) {
            return null;
        }
        $stopped = in_array($m->status, ['denied', 'skipped'], true);
        $automatic = $author === null || in_array($author, Undelivered::AUTOMATIC, true);

        return $stopped && ($automatic || $m->policy_reason === PolicyDecision::TEAM_FIRST) ? null : DeliveryProblem::of($m)['text'];
    }

    /**
     * Quién escribió el último saliente de un chat, si no fue la IA (0.81.0): `me`, `user` (otra persona del equipo u otro
     * sistema), `phone` (la app del celular), `other` (otro asistente conectado al número, 0.87.0) o `auto` (una campaña, una
     * automatización o una respuesta automática: lo que escribe una persona siempre deja su evento).
     *
     * @param  array<string, string>  $users
     * @return array{kind: string, name: string|null}
     */
    private static function previewAuthor(Message $m, ?string $author, array $users, string $userId): array
    {
        return match (true) {
            $author === $userId => ['kind' => 'me', 'name' => null],
            $author !== null && PrefixedId::isUlid($author) => ['kind' => 'user', 'name' => $users[$author] ?? (string) __('Equipo')],
            $author === 'api' => ['kind' => 'user', 'name' => (string) __('Otro sistema (API)')],
            $author === BusinessAppMessages::ACTOR, $author === null && in_array($m->source_type, BusinessAppMessages::SOURCES, true) => ['kind' => 'phone', 'name' => null],
            $m->source_type === OtherAssistant::SOURCE => ['kind' => 'other', 'name' => null],
            default => ['kind' => 'auto', 'name' => null],
        };
    }

    /**
     * Quién escribió el último saliente de cada chat, en una sola consulta (el evento `message` del chat dice quién lo
     * mandó, como en el detalle).
     *
     * @param  array<string, Message>  $last
     * @return array<string, string> por id del mensaje: el actor del evento
     */
    private function writtenBy(array $last): array
    {
        $out = array_filter($last, fn (Message $m) => $m->direction === 'out');
        if ($out === []) {
            return [];
        }
        $ids = [];
        foreach ($out as $m) {
            $ids[$m->publicId()] = (string) $m->id;
        }
        $found = [];
        $events = ConversationEvent::query()->whereIn('conversation_id', array_keys($out))->where('kind', 'message')
            ->whereIn('message_id', array_keys($ids))->get(['actor', 'message_id']);
        foreach ($events as $e) {
            $id = $ids[(string) $e->getAttribute('message_id')] ?? null;
            if ($id !== null) {
                $found[$id] = (string) $e->actor;
            }
        }

        return $found;
    }

    /**
     * Los chats que lleva una persona, con la regla de `Support\ChatAccess::own` (0.88.0). Los que solo puede abrir porque la nombraron en
     * una nota **no** están aquí: quien quiera dejarlos ver usa `ChatAccess::scope` a propósito.
     *
     * @param  Builder<Conversation>  $q
     * @return Builder<Conversation>
     */
    public function visible(Builder $q, string $userId, bool $seesAll): Builder
    {
        return ChatAccess::own($q, $userId, $seesAll);
    }

    /** Quien no ve todos los chats lo tenía en la cola de uno de sus equipos y ya lo tomó otra persona (0.81.0). */
    public function takenFromQueue(string $publicId, string $userId, bool $seesAll): bool
    {
        $id = $seesAll ? null : PrefixedId::decode(Conversation::ID_PREFIX, $publicId);

        return $id !== null && Conversation::query()->whereKey($id)->whereIn('team_id', InboxTeam::idsOf($userId))
            ->whereNotNull('assignee_id')->where('assignee_id', '!=', $userId)->exists();
    }

    /**
     * Los equipos de la bandeja para la lista y el chat (0.39.0): `{id, name, mine}`, por nombre.
     *
     * @return list<array{id: string, name: string, mine: bool}>
     */
    public function teams(string $userId): array
    {
        return array_values(array_map(fn (InboxTeam $t): array => ['id' => $t->publicId(), 'name' => $t->name, 'mine' => in_array($userId, $t->members(), true)],
            $this->teamModels()));
    }

    /** @return list<InboxTeam> */
    private function teamModels(): array
    {
        $ws = app(CurrentWorkspace::class)->id();

        return $this->teamCache[$ws] ??= array_values(InboxTeam::query()->orderBy('name')->limit(InboxTeam::MAX_PER_WORKSPACE)->get()->all());
    }

    /** @return array{id: string, name: string}|null */
    private function teamOf(?string $teamId): ?array
    {
        if ($teamId === null) {
            return null;
        }
        foreach ($this->teamModels() as $t) {
            if ($t->id === $teamId) {
                return ['id' => $t->publicId(), 'name' => $t->name];
            }
        }

        return null;
    }

    /**
     * Las personas de la búsqueda (0.78.0, la misma de Contactos: todas las palabras del nombre, el correo, el teléfono o
     * sus últimos dígitos), como subconsulta: sin un tope que esconda chats y solo se miran las que tienen uno.
     *
     * @return Builder<Contact>
     */
    private function searchContacts(Workspace $workspace, string $q): Builder
    {
        $contacts = Contact::query()->select('id')->whereNull('merged_into_id');
        ContactSearch::apply($contacts, $workspace, $q);

        return $contacts;
    }

    /**
     * @param  list<string>  $ids
     * @return array<string, string>
     */
    private function userNames(array $ids): array
    {
        return $ids === [] ? [] : User::query()->whereIn('id', $ids)->get(['id', 'name'])->mapWithKeys(fn (User $u) => [$u->id => (string) $u->name])->all();
    }

    /**
     * Las automatizaciones que hicieron algo en el chat (0.93.0), por su id.
     *
     * @param  array<array-key, mixed>  $ids
     * @return array<string, string>
     */
    private static function flowNames(array $ids): array
    {
        $ids = array_values(array_unique(array_filter($ids, is_string(...))));

        return $ids === [] ? [] : Flow::query()->whereIn('id', $ids)->pluck('name', 'id')->map(fn ($name): string => (string) $name)->all();
    }

    /** «La automatización “Nadie contesta”»; sin nombre si ya la borraron. */
    private static function flowTitle(?string $name): string
    {
        return $name !== null ? (string) __('La automatización «:name»', ['name' => $name]) : (string) __('Una automatización');
    }

    /**
     * La conversación de WhatsApp de cada contacto de las conversaciones web de la página (0.21.0, chat-web.md §3.6), la
     * más reciente si tiene varias, con una sola consulta para toda la página y filtrada por el espacio de trabajo.
     *
     * @param  iterable<Conversation>  $conversations
     * @return array<string, string> contact_id → id público de su conversación de WhatsApp
     */
    private function whatsappConversations(string $workspaceId, iterable $conversations): array
    {
        $contactIds = [];
        foreach ($conversations as $c) {
            if ($this->accountChannel($c->channel_account_id) === Channel::Web) {
                $contactIds[(string) $c->contact_id] = true;
            }
        }
        if ($contactIds === []) {
            return [];
        }
        $out = [];
        $rows = Conversation::query()->where('workspace_id', $workspaceId)->whereIn('contact_id', array_keys($contactIds))
            ->whereIn('channel_account_id', ChannelAccount::query()->where('workspace_id', $workspaceId)->where('channel', Channel::WhatsApp->value)->select('id'))
            ->orderByDesc('last_message_at')->orderByDesc('id')->get(['id', 'contact_id']);
        foreach ($rows as $row) {
            $out[(string) $row->contact_id] ??= $row->publicId();
        }

        return $out;
    }

    /**
     * El último mensaje de cada conversación con dos consultas para toda la página (antes, una por conversación):
     * la fecha más reciente por conversación sale del índice (workspace_id, conversation_id, created_at) y, si dos
     * mensajes comparten esa fecha, gana el de id mayor (los ULID crecen con el tiempo).
     *
     * @param  list<string>  $conversationIds
     * @return array<string, Message>
     */
    private function lastMessages(array $conversationIds): array
    {
        if ($conversationIds === []) {
            return [];
        }
        $latest = Message::query()->whereIn('conversation_id', $conversationIds)->groupBy('conversation_id')
            ->selectRaw('conversation_id, MAX(created_at) AS last_at')->toBase()->get()
            ->filter(fn (object $r) => $r->last_at !== null);
        if ($latest->isEmpty()) {
            return [];
        }
        $messages = Message::query()->where(function (Builder $q) use ($latest): void {
            foreach ($latest as $r) {
                $q->orWhere(fn (Builder $w) => $w->where('conversation_id', $r->conversation_id)->where('created_at', $r->last_at));
            }
        })->orderBy('id')->get();
        $out = [];
        foreach ($messages as $m) {
            $out[(string) $m->conversation_id] = $m; // ordenados por id: el último que queda es el de id mayor
        }

        return $out;
    }

    /**
     * @param  list<string>  $ids
     * @return array{product_id: string, name: string, at: string}|null
     */
    private function lastViewed(Workspace $workspace, array $ids): ?array
    {
        $anon = ContactIdentity::query()->whereIn('contact_id', $ids)->where('type', 'anonymous_id')->pluck('value')->map(fn ($v) => (string) $v)->all();
        $row = self::safe(fn () => Ch::forWorkspace($workspace)->select(
            "SELECT product_id, JSONExtractString(toJSONString(properties), 'name') AS name, formatDateTime(occurred_at, '%Y-%m-%dT%H:%i:%SZ', 'UTC') AS at
             FROM events WHERE workspace_id = {workspace_id:UInt32} AND event = 'product.viewed'
               AND occurred_at >= now() - toIntervalDay({days:UInt16})
               AND (has({ids:Array(String)}, contact_id) OR has({anon:Array(String)}, anonymous_id))
             ORDER BY occurred_at DESC LIMIT 1",
            ['ids' => ExportContactData::chArray($ids), 'anon' => ExportContactData::chArray($anon), 'days' => self::LAST_VIEWED_DAYS],
        )[0] ?? null);

        return is_array($row) ? ['product_id' => (string) $row['product_id'], 'name' => (string) $row['name'], 'at' => (string) $row['at']] : null;
    }

    public static function name(Contact $contact, ?Channel $channel = null): string
    {
        $name = trim(((string) $contact->first_name).' '.((string) $contact->last_name));
        if ($name === '' && ! is_string($contact->phone) && $channel !== null && $channel->isSocial()) {
            return $channel === Channel::Instagram ? __('Cliente de Instagram') : __('Cliente de Messenger');
        }
        if ($name === '' && ! is_string($contact->phone) && $channel === Channel::Web) {
            return self::webVisitorName($contact);
        }
        if ($name === '' && $channel === Channel::Email && is_string($contact->email)) {
            return Pii::maskEmail($contact->email);
        }

        return $name !== '' ? $name : (is_string($contact->phone) ? Pii::maskPhone($contact->phone) : __('Sin nombre'));
    }

    /** «Visitante de la web», con la ciudad o el país si se conocen (0.21.0). */
    public static function webVisitorName(Contact $contact): string
    {
        $city = trim((string) $contact->getAttribute('city'));
        $country = strtoupper(trim((string) $contact->getAttribute('country')));
        $place = $city !== '' ? $city : (preg_match('/^[A-Z]{2}$/', $country) === 1 ? \Locale::getDisplayRegion('-'.$country, 'es') : '');

        return $place !== '' ? __('Visitante de la web · :place', ['place' => $place]) : __('Visitante de la web');
    }

    /** @var array<string, Channel> */
    private array $channels = [];

    /** @var array<string, array{byId: array<string, array{key: string, name: string, avatar: string|null}>, list: list<array{key: string, name: string, avatar: string|null}>}|null> */
    private array $agentMaps = [];

    /** @var array<string, bool> */
    private array $unofficial = [];

    /** Canal de la cuenta de la conversación (WhatsApp, Messenger o Instagram), con caché por consulta. */
    private function accountChannel(string $accountId): Channel
    {
        $this->loadAccount($accountId);

        return $this->channels[$accountId];
    }

    /** WhatsApp no oficial (Imagina Whats, Zender): sin ventana de 24 h (0.9.0). */
    private function accountUnofficial(string $accountId): bool
    {
        $this->loadAccount($accountId);

        return $this->unofficial[$accountId];
    }

    private function loadAccount(string $accountId): void
    {
        if (! isset($this->channels[$accountId])) {
            $account = ChannelAccount::query()->find($accountId);
            $this->channels[$accountId] = $account->channel ?? Channel::WhatsApp;
            $this->unofficial[$accountId] = $account !== null && $account->isUnofficial();
        }
    }

    private static function iso(mixed $value): ?string
    {
        return $value instanceof CarbonInterface ? $value->toIso8601String() : (is_string($value) ? CarbonImmutable::parse($value)->toIso8601String() : null);
    }

    /**
     * @template T
     *
     * @param  callable(): T  $fn
     * @return T|null
     */
    private static function safe(callable $fn): mixed
    {
        try {
            return $fn();
        } catch (Throwable) {
            return null;
        }
    }

    /**
     * Lo que se puede pedir de un pedido desde el chat (0.48.0): `cancel` y `address` siempre se muestran y el pago
     * anticipado solo en la contraentrega; el valor es el motivo por el que no (`OrderActions::blocked`) o null.
     *
     * @return array<string, string|null>
     */
    private static function orderActions(Order $order, ?Site $site): array
    {
        $kinds = $order->is_cod ? OrderActions::KINDS : ['cancel', 'address'];
        $out = [];
        foreach ($kinds as $kind) {
            $out[$kind] = OrderActions::blocked($order, $site, $kind);
        }

        return $out;
    }
}
