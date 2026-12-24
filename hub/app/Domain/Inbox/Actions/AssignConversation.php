<?php

declare(strict_types=1);

namespace App\Domain\Inbox\Actions;

use App\Domain\Contacts\Support\ContactRelationship;
use App\Domain\Inbox\Models\ConversationEvent;
use App\Domain\Inbox\Models\InboxTeam;
use App\Domain\Inbox\Realtime\InboxUpdated;
use App\Domain\Inbox\Says\SaysRouting;
use App\Domain\Inbox\Support\ChatActor;
use App\Domain\Inbox\Support\ChatPreview;
use App\Domain\Inbox\Support\ChatTaken;
use App\Domain\Inbox\Support\InboxRouting;
use App\Domain\Inbox\Support\RuleMoves;
use App\Domain\Inbox\Support\TeamStatus;
use App\Domain\Inbox\Support\TeamStepsIn;
use App\Domain\Messaging\Models\Conversation;
use App\Domain\Messaging\Models\Message;
use App\Domain\Notices\Data\TeamNotice;
use App\Domain\Notices\Jobs\DeliverTeamNotice;
use App\Domain\Workspaces\Enums\WorkspaceRole;
use App\Domain\Workspaces\Models\User;
use App\Domain\Workspaces\Models\Workspace;
use App\Support\Ids\PrefixedId;
use App\Support\Tenancy\RedisKey;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

/**
 * Asignación de conversaciones (M11): a mano, a un equipo o automática al llegar un mensaje a una conversación sin
 * dueño. La automática (0.39.0, `Support\InboxRouting`):
 *  1. los agentes con IA que pasan el chat a ciertas personas (0.23.0, `$among`), por turnos entre las disponibles;
 *  2. «al mismo asesor de antes» (`routing.sticky`), si está disponible;
 *  3. las reglas en orden: la primera que cumple va a una persona o a un equipo. Una que depende de lo que dice el cliente (0.93.0) puede
 *     esperar unos segundos a que se lea (`$mayWait`) y mover después un chat que nadie ha atendido (`bySaying`);
 *  4. si ninguna, por turnos o a quien tiene menos chats abiertos entre quienes están disponibles y no llegaron al tope.
 * Sin nadie disponible, la conversación queda en «Sin asignar» (en la cola del equipo, si una regla la mandó a uno).
 *
 * Un chat que vuelve y cuya persona no está (`routing.reopen_offline`) busca a otra **sin quitárselo antes** (0.85.0): pasa
 * directo de una a otra y, si nadie lo toma, sigue a su nombre. Antes se le quitaba primero y podía quedar sin dueño.
 *
 * Fuera de «Disponible» (0.88.0, `Support\TeamStatus`) **nada automático** le pasa chats a una persona: ni el reparto, ni una regla
 * o una automatización que la nombra (`toPerson`), ni la IA. Los que ya tiene siguen a su nombre, y una persona del equipo sí le
 * puede asignar uno (`assign`): ve por qué no está y hasta cuándo.
 */
final class AssignConversation
{
    /** Sin un aviso por cada chat (`quietly`, 0.88.0). */
    private bool $quiet = false;

    public function __construct(private readonly InboxPresence $presence, private readonly SaysRouting $says) {}

    /**
     * Mueve muchos chats sin mandar un aviso por cada uno (ni a la cola de cada equipo): quien lo llama manda uno solo al final, con
     * cuántos fueron (0.88.0, `TransferChats`).
     *
     * @template T
     *
     * @param  callable(self): T  $move
     * @return T
     */
    public function quietly(callable $move): mixed
    {
        $before = $this->quiet;
        $this->quiet = true;
        try {
            return $move($this);
        } finally {
            $this->quiet = $before;
        }
    }

    /**
     * @param  array<string, string>  $extra  datos del evento: `team` (`itm_…`) y `via` (rule | team | sticky | turns | least_busy)
     */
    public function assign(Conversation $conversation, ?string $userId, string $actor, array $extra = []): Conversation
    {
        if ($userId !== null && ! in_array($userId, self::agents($conversation->workspace_id), true)) {
            throw new InvalidArgumentException(__('Esa persona no atiende la bandeja de este espacio de trabajo.'));
        }
        if ($conversation->assignee_id === $userId) {
            return $conversation;
        }
        $conversation->forceFill(['assignee_id' => $userId])->save();
        ConversationEvent::record($conversation->workspace_id, $conversation->id, $userId === null ? 'unassigned' : 'assigned', $actor,
            $userId === null ? [] : ['user' => PrefixedId::encode(User::ID_PREFIX, $userId)] + $extra);
        event(new InboxUpdated($conversation->workspace_id, $conversation->publicId(), 'assigned', $userId));
        if ($userId !== null && $userId !== $actor && ! $this->quiet) {
            // Centro de avisos y, según «Mis avisos» → Chats, push, correo o WhatsApp (0.9.0; antes el push iba aparte).
            $workspace = Workspace::query()->find($conversation->workspace_id);
            if ($workspace !== null) {
                self::tell($workspace, $conversation, $userId);
            }
        }

        return $conversation;
    }

    /** «Te asignaron el chat de Ana»: el aviso de un chat. El de varios a la vez, `Support\ManyChats` (0.88.0). */
    public static function tell(Workspace $workspace, Conversation $conversation, string $userId): void
    {
        DeliverTeamNotice::for($workspace, new TeamNotice(
            kind: 'conversation.assigned', group: 'conversations', title: __('Te asignaron el chat de :name', ['name' => ChatPreview::name($conversation)]), body: null,
            path: 'bandeja/'.$conversation->publicId(), dedupe: 'conversation:'.$conversation->id.':assigned:'.$userId.':'.now()->timestamp,
            subjectType: 'conversation', subjectId: $conversation->id, userIds: [$userId], quoteChat: $conversation->id,
        ));
    }

    /**
     * Deja el chat con la persona y el equipo que tenía («Deshacer» de varios chats, 0.88.0): sin repartirlo otra vez y con su línea en la
     * historia. Si esa persona ya no atiende, queda sin asignar.
     */
    public function putBack(Conversation $conversation, ?string $userId, ?string $teamId, string $actor): Conversation
    {
        if ($conversation->team_id !== $teamId) {
            $conversation->forceFill(['team_id' => $teamId])->save();
            ConversationEvent::record($conversation->workspace_id, $conversation->id, 'team', $actor,
                $teamId !== null ? ['team' => PrefixedId::encode(InboxTeam::ID_PREFIX, $teamId)] : []);
            event(new InboxUpdated($conversation->workspace_id, $conversation->publicId(), 'team', $conversation->assignee_id));
        }

        return $this->assign($conversation, $userId !== null && in_array($userId, self::agents($conversation->workspace_id), true) ? $userId : null, $actor);
    }

    /**
     * Pasa el chat a una persona que eligió el negocio en una automatización o en la calificación de la IA. Si está fuera de
     * «Disponible» (0.88.0) no le llega: sigue con quien lo tenga o va al reparto de siempre, donde lo toma quien sí está. Devuelve
     * a quién quedó.
     *
     * @throws InvalidArgumentException si esa persona no atiende la bandeja
     */
    public function toPerson(Conversation $conversation, string $userId, string $actor): ?string
    {
        return TeamStatus::isOut($conversation->workspace_id, $userId) ? $this->auto($conversation, actor: ChatActor::flowId($actor) !== null ? $actor : 'system') : $this->assign($conversation, $userId, $actor)->assignee_id;
    }

    /**
     * Quedarse con el chat («Tomar el chat» o «Asignarme»). Con `$check` (0.81.0), `$seen` es a quién veía asignado en su
     * pantalla: si ahora lo tiene otra persona, no se lo quita sin saberlo.
     *
     * @throws ChatTaken con el nombre de quien lo tiene
     */
    public function claim(Conversation $conversation, string $userId, bool $check = false, ?string $seen = null): Conversation
    {
        return DB::transaction(function () use ($conversation, $userId, $check, $seen): Conversation {
            $now = Conversation::query()->whereKey($conversation->id)->lockForUpdate()->value('assignee_id');
            if ($check && $now !== null && $now !== $userId && $now !== $seen) {
                throw new ChatTaken((string) User::query()->whereKey($now)->value('name'));
            }
            $conversation->forceFill(['assignee_id' => $now])->syncOriginalAttribute('assignee_id');

            return $this->assign($conversation, $userId, $userId);
        });
    }

    /**
     * Pasa el chat a un equipo (o lo saca de su equipo con null): sin dueño, el equipo lo reparte entre sus miembros
     * disponibles; si nadie está, queda en su cola y se avisa a todo el equipo. Devuelve a quién quedó.
     *
     * @param  bool  $away  quien lo tiene no está (un chat que vuelve, 0.85.0): lo toma otra persona del equipo o espera en su
     *                      cola; si en el equipo no hay nadie más que lo vea, sigue a su nombre
     * @param  string|null  $says  la idea del negocio que lo mandó ahí («Si el cliente dice…», 0.93.0), para la historia del chat
     */
    public function toTeam(Conversation $conversation, ?InboxTeam $team, string $actor, bool $away = false, ?string $says = null): ?string
    {
        if ($team !== null && $team->workspace_id !== $conversation->workspace_id) {
            throw new InvalidArgumentException(__('Ese equipo no es de este espacio de trabajo.'));
        }
        $teamId = $team?->id;
        if ($conversation->team_id !== $teamId) {
            $conversation->forceFill(['team_id' => $teamId])->save();
            ConversationEvent::record($conversation->workspace_id, $conversation->id, 'team', $actor,
                $team !== null ? ['team' => $team->publicId()] + ($says !== null ? ['says' => $says] : []) : []);
            event(new InboxUpdated($conversation->workspace_id, $conversation->publicId(), 'team', $conversation->assignee_id));
        }
        if ($team === null) {
            return $conversation->assignee_id;
        }
        $workspace = Workspace::query()->find($conversation->workspace_id);
        if ($workspace === null) {
            return null;
        }
        // Quien lo tenía y es del equipo se queda con él; si no, el equipo lo reparte.
        $owner = $conversation->assignee_id;
        $members = self::membersOf($team);
        if ($owner !== null && ($away ? array_diff($members, [$owner]) === [] : in_array($owner, $members, true))) {
            return $owner;
        }
        $user = $this->pickFromTeam($workspace, $team);
        $this->assign($conversation, $user, $actor, $user !== null ? ['team' => $team->publicId(), 'via' => 'team'] : []);
        if ($user === null) {
            $this->alertQueue($workspace, $conversation, $team);
        }

        return $user;
    }

    /**
     * Asignación automática; devuelve a quién quedó (o null).
     *
     * @param  list<string>  $among  varios agentes (0.23.0, `handoff_assignees` del agente que pasa el chat): primero entre
     *                               estas personas disponibles, por turnos; si ninguna está, las reglas de siempre
     * @param  bool  $reopened  el chat estaba cerrado y el cliente volvió a escribir (para `routing.reopen_offline`)
     * @param  bool  $asked  alguien lo pidió («Repartir ahora», 0.88.0): también con el reparto automático apagado
     * @param  bool  $mayWait  acaba de escribir: si una regla depende de lo que dijo y se está leyendo, espera unos segundos sin asignar
     *                         (0.93.0, `Says\SaysRouting`)
     * @param  string  $actor  a nombre de quién queda en la historia: `system` o la automatización que lo reparte (0.93.0, `ChatActor`)
     */
    public function auto(Conversation $conversation, array $among = [], bool $reopened = false, bool $asked = false, bool $mayWait = false, string $actor = 'system'): ?string
    {
        $workspace = Workspace::query()->find($conversation->workspace_id);
        if ($workspace === null) {
            return $conversation->assignee_id;
        }
        $agents = self::agents($workspace->id);
        $shares = $asked || $workspace->setting('inbox.auto_assign', true) !== false;
        $options = InboxRouting::options($workspace);
        $away = false;
        if ($conversation->assignee_id !== null && ! in_array($conversation->assignee_id, $agents, true)) {
            // Quien lo tenía ya no atiende la bandeja (salió del equipo o cambió de rol): el chat vuelve al reparto.
            $this->assign($conversation, null, 'system');
        } elseif ($conversation->assignee_id !== null) {
            // Quien lo tiene no está: se busca a otra persona sin quitárselo antes. Si nadie lo toma, sigue a su nombre.
            $away = $shares && $reopened && $options['reopen_offline'] && ! $this->presence->isOnline($workspace->id, $conversation->assignee_id);
            if (! $away) {
                return $conversation->assignee_id;
            }
        }
        if (! $shares) {
            return null;
        }
        if ($among !== []) {
            $chosen = $this->presence->online($workspace->id, array_values(array_intersect($agents, $among)));
            if ($chosen !== []) {
                sort($chosen);
                // Turnos propios del grupo (la clave lleva el grupo): no corren los de toda la bandeja.
                $turn = (int) Cache::increment(RedisKey::for($workspace->id, 'inbox:rr:'.md5(implode(',', $chosen))));
                $user = $chosen[($turn - 1) % count($chosen)];
                $this->assign($conversation, $user, $actor);

                return $user;
            }
        }
        if ($options['sticky']) {
            $before = $this->previousAssignee($conversation, $agents);
            if ($before !== null && $this->presence->isOnline($workspace->id, $before)) {
                $this->assign($conversation, $before, $actor, ['via' => 'sticky']);

                return $before;
            }
        }
        $memo = [];
        foreach (InboxRouting::rules($workspace) as $rule) {
            if (! InboxRouting::matches($rule['when'], $conversation, $workspace, $memo)) {
                if ($mayWait && $this->says->waits($rule['when'], $conversation, $workspace, $memo)) {
                    SaysRouting::hold($conversation, $reopened);

                    return $conversation->assignee_id;
                }

                continue;
            }
            $to = self::target($workspace, $rule['to'], $agents);
            if ($to === null) {
                continue;
            }

            return $this->byRule($conversation, $to, $rule['when'], $actor, $away);
        }
        // Un chat que ya está en la cola de un equipo sigue con su equipo.
        if ($conversation->team_id !== null) {
            $team = InboxTeam::query()->where('workspace_id', $workspace->id)->find($conversation->team_id);
            if ($team !== null) {
                return $this->toTeam($conversation, $team, $actor, $away);
            }
        }
        $user = $this->pick($workspace, $agents, $options['method'], $options['max_open'], 'inbox:rr');
        if ($user !== null) {
            $this->assign($conversation, $user, $actor, ['via' => $options['method'] === 'least_busy' ? 'least_busy' : 'turns']);
        }

        return $conversation->assignee_id;
    }

    /**
     * El cliente dijo algo que espera una regla cuando el chat ya se había repartido (0.93.0, «Si el cliente dice…»: empezó con un «hola»).
     * Pasa a quien diga esa regla solo si es la primera que cumple y **nadie del equipo lo ha atendido**: lo repartió el sistema, y nadie ha
     * escrito, dejado una nota ni cambiado nada. Cuenta entre las tres veces al día que las reglas pueden pasar un chat (`RuleMoves`). Devuelve
     * a quién quedó.
     */
    public function bySaying(Conversation $conversation): ?string
    {
        $workspace = Workspace::query()->find($conversation->workspace_id);
        if ($workspace === null || $workspace->setting('inbox.auto_assign', true) === false) {
            return $conversation->assignee_id;
        }
        if ($conversation->assignee_id === null && $conversation->team_id === null) {
            return $this->auto($conversation);
        }
        $agents = self::agents($workspace->id);
        $memo = [];
        foreach (self::untouched($conversation) ? InboxRouting::rules($workspace) : [] as $rule) {
            $to = InboxRouting::matches($rule['when'], $conversation, $workspace, $memo) ? self::target($workspace, $rule['to'], $agents) : null;
            if ($to !== null) {
                $same = $to instanceof InboxTeam ? $conversation->team_id === $to->id : $conversation->assignee_id === $to;

                if (! isset($rule['when']['says']) || $same) {
                    return $conversation->assignee_id;
                }
                // Se lo quita a quien lo tenía: por la única puerta de las reglas, y mirando otra vez, con la fila bloqueada, que nadie lo haya tomado.
                RuleMoves::run($conversation, 'says', fn (Conversation $c): ?string => self::untouched($c) ? $this->byRule($c, $to, $rule['when']) : $c->assignee_id);

                return $conversation->assignee_id;
            }
        }

        return $conversation->assignee_id;
    }

    /**
     * A quién manda una regla, si hoy puede: el equipo que sigue existiendo o la persona. Con la app cerrada se lo pasa igual, como siempre: lo
     * pidió el dueño y lo ve al volver. En pausa, en el almuerzo o «No disponible» (0.88.0) no: el cliente espera ahora, así que decide la regla
     * que siga o el reparto.
     *
     * @param  array{user?: string, team?: string}  $to
     * @param  list<string>  $agents
     */
    private static function target(Workspace $workspace, array $to, array $agents): InboxTeam|string|null
    {
        if (isset($to['team'])) {
            return InboxTeam::query()->where('workspace_id', $workspace->id)->find(PrefixedId::decode(InboxTeam::ID_PREFIX, $to['team']));
        }
        $user = PrefixedId::decode(User::ID_PREFIX, (string) ($to['user'] ?? ''));

        return $user !== null && in_array($user, $agents, true) && ! TeamStatus::isOut($workspace->id, $user) ? $user : null;
    }

    /** @param array<string, string|bool> $when */
    private function byRule(Conversation $conversation, InboxTeam|string $to, array $when, string $actor = 'system', bool $away = false): ?string
    {
        // `says`: la idea del negocio que lo mandó ahí (0.93.0), para la historia del chat. Nunca lo que escribió el cliente.
        $says = is_string($when['says'] ?? null) ? $when['says'] : null;
        if ($to instanceof InboxTeam) {
            return $this->toTeam($conversation, $to, $actor, $away, $says);
        }
        $this->assign($conversation, $to, $actor, ['via' => 'rule'] + ($says !== null ? ['says' => $says] : []));

        return $to;
    }

    /** ¿Lo repartió el sistema y nadie del equipo lo ha atendido desde que se abrió? */
    private static function untouched(Conversation $conversation): bool
    {
        $since = $conversation->opened_at ?? now()->subDay();
        $events = ConversationEvent::query()->where('conversation_id', $conversation->id)->where('created_at', '>=', $since)->orderByDesc('id')->limit(100)->get(['actor', 'kind', 'data']);
        $last = $events->first(fn (ConversationEvent $e): bool => $e->kind === 'assigned');

        return ($conversation->assignee_id === null || in_array($last?->data['via'] ?? null, ['turns', 'least_busy', 'rule', 'team'], true))
            && $events->every(fn (ConversationEvent $e): bool => ! PrefixedId::isUlid($e->actor)) && ! HeldSends::pending($conversation->id)
            && ! TeamStepsIn::byPeople(Message::query()->where('conversation_id', $conversation->id)->where('direction', 'out')->where('created_at', '>=', $since))->exists();
    }

    /**
     * Tiempo máximo de respuesta (0.47.0, `WatchResponseTime`): el chat que lo pasó va a otra persona disponible y bajo el
     * tope (de su equipo si está en la cola de uno, si no de toda la bandeja), por el método del reparto. Sin nadie más
     * disponible queda como estaba. Devuelve a quién quedó, o null si no se movió. Con lo que hagan las automatizaciones, como mucho tres
     * veces en el día (0.93.0, `RuleMoves`).
     */
    public function reassignLate(Conversation $conversation): ?string
    {
        return RuleMoves::run($conversation, 'late', fn (Conversation $c): ?string => $this->toSomeoneElse($c, 'late'))[1];
    }

    /**
     * El chat va a otra persona disponible y bajo el tope: de su equipo si está en uno, si no de toda la bandeja. `$via` es el motivo
     * que queda en la historia: `late` (pasó el tiempo máximo), `shared` (alguien repartió los chats de una persona, 0.88.0,
     * `TransferChats`) o `flow` (una automatización, 0.93.0). null si no hay nadie más.
     */
    public function toSomeoneElse(Conversation $conversation, string $via, string $actor = 'system'): ?string
    {
        $workspace = Workspace::query()->find($conversation->workspace_id);
        if ($workspace === null) {
            return null;
        }
        $options = InboxRouting::options($workspace);
        $team = $conversation->team_id !== null ? InboxTeam::query()->where('workspace_id', $workspace->id)->find($conversation->team_id) : null;
        $pool = $team !== null ? self::membersOf($team) : self::agents($workspace->id);
        $others = array_values(array_filter($pool, fn (string $u) => $u !== $conversation->assignee_id));
        $user = $this->pick($workspace, $others, $team !== null ? $team->method : $options['method'], $options['max_open'], 'inbox:rr:'.$via);
        if ($user === null) {
            return null;
        }
        $this->assign($conversation, $user, $actor, ['via' => $via] + ($team !== null ? ['team' => $team->publicId()] : []));

        return $user;
    }

    /** @return list<string> usuarios del espacio de trabajo cuyo rol atiende la bandeja */
    public static function agents(string $workspaceId): array
    {
        return array_values(DB::table('workspace_user')->where('workspace_id', $workspaceId)->get(['user_id', 'role'])
            ->filter(fn ($r) => WorkspaceRole::tryFrom((string) $r->role)?->can('useInbox') === true)
            ->pluck('user_id')->map(fn ($v) => (string) $v)->all());
    }

    /** @return list<string> quienes administran la bandeja (0.88.0): a quienes se les avisa lo que otra persona del equipo no decide */
    public static function managers(string $workspaceId): array
    {
        return array_values(DB::table('workspace_user')->where('workspace_id', $workspaceId)->get(['user_id', 'role'])
            ->filter(fn ($r) => WorkspaceRole::tryFrom((string) $r->role)?->can('manageInbox') === true)
            ->pluck('user_id')->map(fn ($v) => (string) $v)->all());
    }

    /**
     * Los chats abiertos de cada persona (para el tope y «a quien tiene menos»). Desde la 0.88.0 solo cuentan los de contactos del
     * negocio, los mismos que se ven al abrir su lista: un chat con un familiar ya no le ocupa un cupo a nadie.
     *
     * @param  list<string>|null  $userIds  null: los de todas
     * @return array<string, int>
     */
    public static function openCounts(string $workspaceId, ?array $userIds = null): array
    {
        if ($userIds === []) {
            return [];
        }
        $open = DB::table('conversations')->where('workspace_id', $workspaceId)->where('status', 'open')
            ->when($userIds === null, fn ($q) => $q->whereNotNull('assignee_id'), fn ($q) => $q->whereIn('assignee_id', $userIds));

        return ContactRelationship::onlyBusiness($open)->groupBy('assignee_id')->selectRaw('assignee_id, COUNT(*) AS n')->pluck('n', 'assignee_id')
            ->map(fn ($n) => (int) $n)->all();
    }

    /** @return list<string> los miembros del equipo que atienden la bandeja hoy */
    public static function membersOf(InboxTeam $team): array
    {
        return array_values(array_intersect($team->members(), self::agents($team->workspace_id)));
    }

    private function pickFromTeam(Workspace $workspace, InboxTeam $team): ?string
    {
        $options = InboxRouting::options($workspace);

        return $this->pick($workspace, self::membersOf($team), $team->method, $options['max_open'], 'inbox:rr:team:'.$team->id);
    }

    /**
     * Entre las personas disponibles y que no llegaron al tope: por turnos o a quien tiene menos chats abiertos (en un
     * empate, por turnos entre las empatadas).
     *
     * @param  list<string>  $candidates
     */
    private function pick(Workspace $workspace, array $candidates, string $method, ?int $maxOpen, string $turnKey): ?string
    {
        $online = $this->presence->online($workspace->id, $candidates);
        if ($online === []) {
            return null;
        }
        sort($online);
        $counts = $maxOpen !== null || $method === 'least_busy' ? self::openCounts($workspace->id, $online) : [];
        if ($maxOpen !== null) {
            $online = array_values(array_filter($online, fn (string $u) => ($counts[$u] ?? 0) < $maxOpen));
            if ($online === []) {
                return null;
            }
        }
        if ($method === 'least_busy') {
            $least = min(array_map(fn (string $u) => $counts[$u] ?? 0, $online));
            $online = array_values(array_filter($online, fn (string $u) => ($counts[$u] ?? 0) === $least));
            $turnKey .= ':least';
        }
        $turn = (int) Cache::increment(RedisKey::for($workspace->id, $turnKey));

        return $online[($turn - 1) % count($online)];
    }

    /**
     * Quien atendió a esta persona la última vez (en este chat o en otro de sus chats, por cualquier canal), si sigue en
     * la bandeja. Dentro de `InboxRouting::STICKY_DAYS`.
     *
     * @param  list<string>  $agents
     */
    private function previousAssignee(Conversation $conversation, array $agents): ?string
    {
        $chats = DB::table('conversations')->where('workspace_id', $conversation->workspace_id)->where('contact_id', $conversation->contact_id)->pluck('id');
        $events = DB::table('conversation_events')->where('workspace_id', $conversation->workspace_id)->whereIn('conversation_id', $chats)
            ->where('kind', 'assigned')->where('created_at', '>=', now()->subDays(InboxRouting::STICKY_DAYS))
            ->orderByDesc('id')->limit(20)->pluck('data');
        foreach ($events as $raw) {
            $data = is_string($raw) ? (array) json_decode($raw, true) : (array) $raw;
            $user = PrefixedId::decode(User::ID_PREFIX, (string) ($data['user'] ?? ''));
            if ($user !== null && in_array($user, $agents, true)) {
                return $user;
            }
        }

        return null;
    }

    /** Nadie del equipo estaba disponible: el aviso va a todo el equipo (el chat espera en su cola). */
    private function alertQueue(Workspace $workspace, Conversation $conversation, InboxTeam $team): void
    {
        if (! $this->quiet) {
            self::tellQueue($workspace, $conversation, $team);
        }
    }

    /** «Un chat espera en Ventas: Ana». El de varios a la vez, `Support\ManyChats` (0.88.0). */
    public static function tellQueue(Workspace $workspace, Conversation $conversation, InboxTeam $team): void
    {
        $members = self::membersOf($team);
        if ($members === []) {
            return;
        }
        DeliverTeamNotice::for($workspace, new TeamNotice(
            kind: 'conversation.team_queue', group: 'conversations', title: __('Un chat espera en :team: :name', ['team' => $team->name, 'name' => ChatPreview::name($conversation)]), body: null,
            path: 'bandeja/'.$conversation->publicId(), dedupe: 'conversation:'.$conversation->id.':team:'.$team->id.':'.now()->format('YmdHi'),
            subjectType: 'conversation', subjectId: $conversation->id, userIds: $members, quoteChat: $conversation->id,
        ));
    }
}
