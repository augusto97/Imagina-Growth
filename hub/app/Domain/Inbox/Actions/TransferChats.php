<?php

declare(strict_types=1);

namespace App\Domain\Inbox\Actions;

use App\Domain\Contacts\Support\ContactRelationship;
use App\Domain\Inbox\Jobs\MoveChats;
use App\Domain\Inbox\Models\ChatTransfer;
use App\Domain\Inbox\Models\ConversationEvent;
use App\Domain\Inbox\Models\InboxTeam;
use App\Domain\Inbox\Queries\InboxNow;
use App\Domain\Inbox\Realtime\InboxPeopleChanged;
use App\Domain\Inbox\Support\ChatActor;
use App\Domain\Inbox\Support\InboxRouting;
use App\Domain\Inbox\Support\WaitingChats;
use App\Domain\Messaging\Models\Conversation;
use App\Domain\Notices\Data\TeamNotice;
use App\Domain\Notices\Jobs\DeliverTeamNotice;
use App\Domain\Workspaces\Actions\RecordAuditLog;
use App\Domain\Workspaces\Models\User;
use App\Domain\Workspaces\Models\Workspace;
use App\Support\Ids\PrefixedId;
use App\Support\Tenancy\RedisKey;
use Carbon\CarbonImmutable;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Throwable;

/**
 * «Pasar sus chats a otra persona» y «Repartir ahora» de la pestaña «Ahora» (0.88.0, docs/diseno/equipo-en-orden.md §5): los chats
 * abiertos de una persona pasan a otra o se reparten entre quienes están disponibles, y los que esperan sin dueño se reparten con las
 * reglas de siempre (`AssignConversation::auto`: las reglas, los equipos, el tope y «al mismo asesor de antes»), también con el
 * reparto automático apagado.
 *
 * - **Por tandas.** La lista de chats queda fija al pedirlo. La primera tanda (`BATCH`) sale en la misma petición, así lo de todos los
 *   días se ve al instante; las demás, en la cola (`Jobs\MoveChats`). Cada tanda es una transacción que mueve sus chats y guarda por
 *   dónde va: repetirla no mueve nada dos veces y ningún chat queda a medias. Si algo falla, los que faltaban siguen con quien los tenía.
 * - **No le quita un chat a nadie.** Cada uno se revisa justo antes de moverlo: si ya lo tomó otra persona o se cerró, se queda como está.
 * - **Un solo aviso** a cada quien, con cuántos le llegaron, en vez de uno por chat (`AssignConversation::quietly`).
 * - **Deshacer** (`UNDO_MINUTES`): vuelven los que nadie ha tocado. Uno que la persona ya respondió o que cambió de dueño se queda, y se
 *   dice cuántos fueron.
 */
final class TransferChats
{
    public const BATCH = 50;

    /** Los que caben en una vez. Quien tenga más los pasa en dos: los demás se ven a su nombre al terminar. */
    public const MAX = 2000;

    /** Hasta cuándo se puede deshacer; el mismo rato que el resultado se queda a la vista. */
    public const UNDO_MINUTES = 10;

    public function __construct(private readonly AssignConversation $assign, private readonly InboxPresence $presence, private readonly RecordAuditLog $audit) {}

    /**
     * Los chats de una persona.
     *
     * @param  string|null  $to  a quién; null: entre las demás que están disponibles
     * @param  bool  $onlyWaiting  solo los que esperan respuesta
     *
     * @throws ValidationException si no hay a quién pasárselos o no hay chats
     */
    public function ofPerson(Workspace $workspace, string $from, ?string $to, bool $onlyWaiting, string $actor): ChatTransfer
    {
        $agents = AssignConversation::agents($workspace->id);
        if ($to !== null && ($to === $from || ! in_array($to, $agents, true))) {
            throw ValidationException::withMessages(['to' => __('Elige a otra persona que atienda los chats de este negocio.')]);
        }
        if ($to === null) {
            $this->needsSomeone($workspace, array_values(array_diff($agents, [$from])));
        }
        $chats = DB::table('conversations')->where('conversations.workspace_id', $workspace->id)->where('conversations.assignee_id', $from);
        $onlyWaiting ? WaitingChats::waiting($chats, WaitingChats::inboxCutoff($workspace->id), WaitingChats::asking([$workspace->id])) : ContactRelationship::onlyBusiness($chats->where('conversations.status', 'open'), 'conversations.contact_id');

        return $this->start($workspace, ['from_user_id' => $from, 'to_user_id' => $to, 'requested_by' => $actor], $chats,
            $onlyWaiting ? __('Ninguno de sus chats espera respuesta.') : __('No tiene chats abiertos para pasar.'));
    }

    /**
     * Los que esperan sin dueño: todos o los de la cola de un equipo.
     *
     * @throws ValidationException si nadie los puede tomar o no espera nadie
     */
    public function ofQueue(Workspace $workspace, ?InboxTeam $team, string $actor): ChatTransfer
    {
        $agents = AssignConversation::agents($workspace->id);
        $this->needsSomeone($workspace, $team !== null ? array_values(array_intersect($team->members(), $agents)) : $agents, true, $team);
        $chats = WaitingChats::waiting(DB::table('conversations')->where('conversations.workspace_id', $workspace->id), WaitingChats::inboxCutoff($workspace->id), WaitingChats::asking([$workspace->id]))
            ->whereNull('conversations.assignee_id')->when($team !== null, fn ($q) => $q->where('conversations.team_id', $team?->id));

        return $this->start($workspace, ['team_id' => $team?->id, 'requested_by' => $actor], $chats, __('Ya no espera nadie sin asignar.'));
    }

    /** La tanda que sigue, de ida o de vuelta; si quedan más, van a la cola. */
    public function advance(ChatTransfer $transfer): ChatTransfer
    {
        $transfer = $transfer->status === ChatTransfer::UNDOING ? $this->giveBack($transfer) : $this->move($transfer);
        if ($transfer->working()) {
            MoveChats::dispatch($transfer->workspace_id, $transfer->id)->afterCommit();
        }
        $this->refresh($transfer);

        return $transfer;
    }

    /**
     * Devuelve los que nadie ha tocado a quien los tenía (o a «Sin asignar»).
     *
     * @throws ValidationException si ya no se puede
     */
    public function undo(ChatTransfer $transfer, string $actor): ChatTransfer
    {
        $transfer = DB::transaction(function () use ($transfer, $actor): ChatTransfer {
            $t = ChatTransfer::query()->whereKey($transfer->id)->lockForUpdate()->firstOrFail();
            if (! self::canUndo($t)) {
                throw ValidationException::withMessages(['transfer' => $t->status === ChatTransfer::UNDOING || $t->status === ChatTransfer::UNDONE
                    ? __('Ya se deshizo.')
                    : __('Ya no se puede deshacer: pasaron más de :minutes minutos. Puedes volver a pasar los chats a mano.', ['minutes' => self::UNDO_MINUTES])]);
            }
            $t->forceFill(['status' => ChatTransfer::UNDOING, 'position' => 0, 'requested_by' => $actor, 'finished_at' => null])->save();

            return $t;
        });

        return $this->first($transfer);
    }

    public static function canUndo(ChatTransfer $transfer): bool
    {
        return in_array($transfer->status, [ChatTransfer::DONE, ChatTransfer::FAILED], true) && $transfer->moved_count > 0
            && $transfer->finished_at !== null && $transfer->finished_at->greaterThan(now()->subMinutes(self::UNDO_MINUTES));
    }

    /** No se pudo terminar (`MoveChats::failed`): lo que ya pasó, pasó; lo demás sigue como estaba. */
    public function giveUp(string $transferId): void
    {
        $transfer = DB::transaction(function () use ($transferId): ?ChatTransfer {
            $t = ChatTransfer::query()->whereKey($transferId)->lockForUpdate()->first();
            if ($t === null || ! $t->working()) {
                return null;
            }
            $this->finish($t, $t->status === ChatTransfer::UNDOING ? ChatTransfer::UNDONE : ChatTransfer::FAILED);

            return $t;
        });
        if ($transfer !== null) {
            $this->refresh($transfer);
        }
    }

    /**
     * Lo que se está moviendo y lo que acaba de terminar, para mostrarlo en «Ahora» a todos los que la ven.
     *
     * @return Collection<int, ChatTransfer>
     */
    public function recent(string $workspaceId): Collection
    {
        return ChatTransfer::query()->where('workspace_id', $workspaceId)->where('created_at', '>=', now()->subHour())->latest('created_at')->latest('id')->limit(10)
            // Sin las listas de chats: esto se pide todo el tiempo.
            ->get(['id', 'workspace_id', 'from_user_id', 'team_id', 'to_user_id', 'status', 'total', 'position', 'moved_count', 'unplaced', 'undone', 'requested_by', 'finished_at', 'created_at', 'updated_at'])
            ->filter(fn (ChatTransfer $t): bool => $t->working() ? $t->updated_at?->greaterThan(now()->subMinutes(self::UNDO_MINUTES)) === true
                : $t->finished_at?->greaterThan(now()->subMinutes(self::UNDO_MINUTES)) === true)
            ->take(3)->values()->toBase();
    }

    /**
     * @param  array<string, string>  $names  por id de usuario
     * @param  array<string, string>  $teams  por id de equipo
     * @return array<string, mixed>
     */
    public function summary(ChatTransfer $transfer, array $names, array $teams): array
    {
        $person = fn (?string $id): ?array => $id !== null ? ['id' => PrefixedId::encode(User::ID_PREFIX, $id), 'name' => (string) ($names[$id] ?? __('Alguien que ya no está'))] : null;

        return [
            'id' => $transfer->publicId(),
            'status' => $transfer->status,
            'from' => $person($transfer->from_user_id),
            'team' => $transfer->team_id !== null ? ($teams[$transfer->team_id] ?? null) : null,
            'to' => $person($transfer->to_user_id),
            'by' => $person($transfer->requested_by),
            'total' => $transfer->total,
            'position' => $transfer->position,
            'moved' => $transfer->moved_count,
            'unplaced' => $transfer->unplaced,
            'undone' => $transfer->undone,
            'can_undo' => self::canUndo($transfer),
            'at' => ($transfer->finished_at ?? $transfer->updated_at)?->toIso8601String(),
        ];
    }

    /**
     * @param  array<string, string|null>  $what
     */
    private function start(Workspace $workspace, array $what, QueryBuilder $chats, string $none): ChatTransfer
    {
        // Primero los que esperan, y de esos los que más llevan: si algo se corta, lo urgente ya pasó.
        $since = WaitingChats::sinceSql();
        $ids = $chats->orderByRaw('conversations.awaiting_since IS NULL AND conversations.ai_hold IS NULL')->orderByRaw($since)->orderBy('conversations.id')
            ->limit(self::MAX)->pluck('conversations.id')->map(fn ($id): string => (string) $id)->all();
        if ($ids === []) {
            throw ValidationException::withMessages(['chats' => $none]);
        }
        // Dos personas que tocan el mismo botón a la vez: solo uno los mueve.
        $transfer = Cache::lock(RedisKey::for($workspace->id, 'inbox:transfer:'.($what['from_user_id'] ?? 'queue')), 10)->block(5, function () use ($workspace, $what, $ids): ChatTransfer {
            $running = ChatTransfer::query()->whereIn('status', [ChatTransfer::RUNNING, ChatTransfer::UNDOING])->where('from_user_id', $what['from_user_id'] ?? null)
                ->where('updated_at', '>=', now()->subMinutes(self::UNDO_MINUTES))->exists();
            if ($running) {
                throw ValidationException::withMessages(['chats' => __('Esos chats ya se están moviendo. Espera un momento.')]);
            }

            return ChatTransfer::query()->create($what + ['workspace_id' => $workspace->id, 'status' => ChatTransfer::RUNNING, 'conversation_ids' => $ids,
                'total' => count($ids), 'moved' => []]);
        });

        return $this->first($transfer);
    }

    /** La primera tanda, en la misma petición; si no se puede ahora, la hace la cola. */
    private function first(ChatTransfer $transfer): ChatTransfer
    {
        try {
            return $this->advance($transfer);
        } catch (Throwable $e) {
            report($e);
            MoveChats::dispatch($transfer->workspace_id, $transfer->id)->afterCommit();

            return $transfer->refresh();
        }
    }

    private function move(ChatTransfer $transfer): ChatTransfer
    {
        return DB::transaction(function () use ($transfer): ChatTransfer {
            $t = ChatTransfer::query()->whereKey($transfer->id)->lockForUpdate()->firstOrFail();
            if ($t->status !== ChatTransfer::RUNNING) {
                return $t;
            }
            // Quien los iba a recibir salió del equipo o ya no atiende: los que faltan se quedan donde están.
            if ($t->to_user_id !== null && ! in_array($t->to_user_id, AssignConversation::agents($t->workspace_id), true)) {
                return $this->finish($t, ChatTransfer::FAILED);
            }
            $batch = array_slice($t->conversation_ids, $t->position, self::BATCH);
            $unplaced = 0;
            $moved = $this->assign->quietly(function (AssignConversation $assign) use ($t, $batch, &$unplaced): array {
                $moved = [];
                $chats = $this->locked($batch);
                foreach ($batch as $id) {
                    $chat = $chats->get($id);
                    // Lo tomó otra persona, se cerró o pasó a otro equipo mientras tanto: se queda como está.
                    if ($chat === null || $chat->status !== 'open' || $chat->assignee_id !== $t->from_user_id || ($t->team_id !== null && $chat->team_id !== $t->team_id)) {
                        continue;
                    }
                    $user = match (true) {
                        $t->to_user_id !== null => $assign->assign($chat, $t->to_user_id, $t->requested_by)->assignee_id,
                        $t->from_user_id !== null => $assign->toSomeoneElse($chat, 'shared'),
                        default => $assign->auto($chat, asked: true),
                    };
                    $user === null ? $unplaced++ : $moved[$id] = $user;
                }

                return $moved;
            });
            $lines = $moved === [] ? [] : ConversationEvent::query()->whereIn('conversation_id', array_keys($moved))->where('kind', 'assigned')
                ->groupBy('conversation_id')->selectRaw('conversation_id, MAX(id) AS line')->pluck('line', 'conversation_id')->all();
            $t->forceFill([
                'moved' => $t->moved + array_map(fn (string $id): array => [$moved[$id], (int) ($lines[$id] ?? 0)], array_combine(array_keys($moved), array_keys($moved))),
                'moved_count' => $t->moved_count + count($moved), 'unplaced' => $t->unplaced + $unplaced, 'position' => $t->position + count($batch),
            ])->save();

            return $t->position >= $t->total ? $this->finish($t, ChatTransfer::DONE) : $t;
        }, 3);
    }

    private function giveBack(ChatTransfer $transfer): ChatTransfer
    {
        return DB::transaction(function () use ($transfer): ChatTransfer {
            $t = ChatTransfer::query()->whereKey($transfer->id)->lockForUpdate()->firstOrFail();
            if ($t->status !== ChatTransfer::UNDOING) {
                return $t;
            }
            $batch = array_slice(array_keys($t->moved), $t->position, self::BATCH);
            // Si quien los tenía ya no atiende, vuelven a «Sin asignar».
            $back = $t->from_user_id !== null && in_array($t->from_user_id, AssignConversation::agents($t->workspace_id), true) ? $t->from_user_id : null;
            $chats = $this->locked($batch);
            $touched = $this->touched($t, $batch);
            $undone = $this->assign->quietly(function (AssignConversation $assign) use ($t, $batch, $chats, $touched, $back): int {
                $n = 0;
                foreach ($batch as $id) {
                    $chat = $chats->get($id);
                    if ($chat !== null && $chat->status === 'open' && $chat->assignee_id === $t->moved[$id][0] && ! isset($touched[$id])) {
                        $assign->assign($chat, $back, $t->requested_by);
                        $n++;
                    }
                }

                return $n;
            });
            $t->forceFill(['undone' => $t->undone + $undone, 'position' => $t->position + count($batch)])->save();

            return $t->position >= $t->moved_count ? $this->finish($t, ChatTransfer::UNDONE) : $t;
        }, 3);
    }

    /**
     * Los que ya tocó alguien del equipo desde que cambiaron de manos: les respondió, dejó una nota, los movió…
     *
     * @param  list<string>  $ids
     * @return array<string, true>
     */
    private function touched(ChatTransfer $t, array $ids): array
    {
        $lines = array_map(fn (string $id): int => (int) $t->moved[$id][1], $ids);
        if ($lines === []) {
            return [];
        }
        $out = [];
        foreach (ConversationEvent::query()->whereIn('conversation_id', $ids)->where('id', '>', min($lines))->whereNotIn('actor', ['ai', 'system', ChatActor::FLOW])->get(['id', 'conversation_id']) as $event) {
            if ($event->id > (int) $t->moved[$event->conversation_id][1]) {
                $out[$event->conversation_id] = true;
            }
        }

        return $out;
    }

    /**
     * Siempre en el mismo orden: dos tandas a la vez no se esperan una a la otra.
     *
     * @param  list<string>  $ids
     * @return \Illuminate\Database\Eloquent\Collection<string, Conversation>
     */
    private function locked(array $ids): \Illuminate\Database\Eloquent\Collection
    {
        return Conversation::query()->whereIn('id', $ids)->orderBy('id')->lockForUpdate()->get()->keyBy('id');
    }

    /** Terminó (dentro de su transacción): queda en la actividad y cada quien se entera una vez de lo que le tocó. */
    private function finish(ChatTransfer $t, string $status): ChatTransfer
    {
        $t->forceFill(['status' => $status, 'finished_at' => CarbonImmutable::now()])->save();
        $back = $status === ChatTransfer::UNDONE;
        $count = $back ? $t->undone : $t->moved_count;
        if ($count === 0) {
            return $t;
        }
        $names = User::query()->whereIn('id', array_filter([$t->from_user_id, $t->to_user_id, $t->requested_by]))->pluck('name', 'id')->all();
        $from = $t->from_user_id !== null ? (string) ($names[$t->from_user_id] ?? '') : null;
        $this->audit->handle($back ? 'inbox.chats_returned' : 'inbox.chats_transferred', $t, array_filter([
            'count' => $count, 'from' => $from, 'to' => $t->to_user_id !== null ? (string) ($names[$t->to_user_id] ?? '') : null,
        ], fn ($v): bool => $v !== null), $t->workspace_id, null, $t->requested_by);
        $workspace = Workspace::query()->find($t->workspace_id);
        if ($workspace !== null) {
            $back ? $this->tellReturned($workspace, $t, (string) ($names[$t->requested_by] ?? ''), $from) : $this->tell($workspace, $t, $names, $from);
        }

        return $t;
    }

    /** @param  array<string, string>  $names */
    private function tell(Workspace $workspace, ChatTransfer $t, array $names, ?string $from): void
    {
        $mine = [];
        foreach ($t->moved as [$user]) {
            $mine[$user] = ($mine[$user] ?? 0) + 1;
        }
        $waiting = WaitingChats::waiting(DB::table('conversations')->where('conversations.workspace_id', $workspace->id), WaitingChats::inboxCutoff($workspace->id), WaitingChats::asking([$workspace->id]))
            ->whereIn('conversations.id', array_keys($t->moved))->groupBy('assignee_id')->selectRaw('assignee_id, COUNT(*) AS n')->pluck('n', 'assignee_id')->all();
        foreach ($mine as $user => $count) {
            if ($user === $t->requested_by) {
                continue;
            }
            $wait = (int) ($waiting[$user] ?? 0);
            DeliverTeamNotice::for($workspace, new TeamNotice(
                kind: 'conversation.assigned_many', group: 'conversations',
                title: $from !== null
                    ? trans_choice('{1} Te pasaron un chat de :name|[2,*] Te pasaron :count chats de :name', $count, ['name' => $from])
                    : trans_choice('{1} Te asignaron un chat que esperaba|[2,*] Te asignaron :count chats que esperaban', $count),
                body: $wait > 0 ? trans_choice('{1} Un cliente espera respuesta.|[2,*] :count clientes esperan respuesta.', $wait) : null,
                path: 'bandeja?vista=mios', dedupe: 'inbox-transfer:'.$t->id.':to', userIds: [(string) $user],
            ));
        }
        if ($t->from_user_id !== null && $t->from_user_id !== $t->requested_by) {
            $by = (string) ($names[$t->requested_by] ?? '');
            DeliverTeamNotice::for($workspace, new TeamNotice(
                kind: 'conversation.passed_on', group: 'conversations',
                title: $t->to_user_id !== null
                    ? trans_choice('{1} :by le pasó uno de tus chats a :to|[2,*] :by le pasó :count de tus chats a :to', $t->moved_count, ['by' => $by, 'to' => (string) ($names[$t->to_user_id] ?? '')])
                    : trans_choice('{1} :by le pasó uno de tus chats a otra persona|[2,*] :by repartió :count de tus chats entre el equipo', $t->moved_count, ['by' => $by]),
                body: null, path: 'bandeja', dedupe: 'inbox-transfer:'.$t->id.':from', userIds: [$t->from_user_id],
            ));
        }
    }

    /** Se deshizo: a quien le habían llegado y a quien le vuelven, para que nadie busque unos chats que ya no están ahí. */
    private function tellReturned(Workspace $workspace, ChatTransfer $t, string $by, ?string $from): void
    {
        $had = array_values(array_diff(array_unique(array_column($t->moved, 0)), [$t->requested_by]));
        if ($had !== []) {
            DeliverTeamNotice::for($workspace, new TeamNotice(
                kind: 'conversation.passed_on', group: 'conversations',
                title: $from !== null ? __(':by deshizo el cambio: los chats volvieron a :name', ['by' => $by, 'name' => $from]) : __(':by deshizo el reparto: los chats volvieron a «Sin asignar»', ['by' => $by]),
                body: __('Los que ya habías respondido siguen contigo.'), path: 'bandeja?vista=mios', dedupe: 'inbox-transfer:'.$t->id.':undo-to', userIds: $had,
            ));
        }
        if ($t->from_user_id !== null && $t->from_user_id !== $t->requested_by) {
            DeliverTeamNotice::for($workspace, new TeamNotice(
                kind: 'conversation.assigned_many', group: 'conversations',
                title: trans_choice('{1} Uno de tus chats volvió a ti|[2,*] :count de tus chats volvieron a ti', $t->undone),
                body: null, path: 'bandeja?vista=mios', dedupe: 'inbox-transfer:'.$t->id.':undo-from', userIds: [$t->from_user_id],
            ));
        }
    }

    /**
     * Para repartir hace falta alguien disponible y con cupo; se dice cuál de las dos falta y qué se puede hacer.
     *
     * @param  list<string>  $people
     *
     * @throws ValidationException
     */
    private function needsSomeone(Workspace $workspace, array $people, bool $queue = false, ?InboxTeam $team = null): void
    {
        $online = $this->presence->online($workspace->id, $people);
        if ($online === []) {
            throw ValidationException::withMessages(['to' => match (true) {
                $team !== null => __('Nadie de :team está disponible ahora. Se pueden repartir cuando alguien vuelva.', ['team' => $team->name]),
                $queue => __('Nadie está disponible ahora. Se pueden repartir cuando alguien vuelva.'),
                default => __('Nadie más está disponible ahora. Elige a una persona o espera a que alguien vuelva.'),
            }]);
        }
        $max = InboxRouting::options($workspace)['max_open'];
        if ($max === null) {
            return;
        }
        $open = AssignConversation::openCounts($workspace->id, $online);
        if (array_filter($online, fn (string $id): bool => ($open[$id] ?? 0) < $max) === []) {
            $full = trans_choice('{1} Quienes están disponibles ya tienen 1 chat, el tope por persona.|[2,*] Quienes están disponibles ya tienen :count chats, el tope por persona.', $max);
            throw ValidationException::withMessages(['to' => $full.' '.($queue ? __('Súbelo en Ajustes o espera a que cierren alguno.') : __('Súbelo en Ajustes o elige a una persona.'))]);
        }
    }

    private function refresh(ChatTransfer $transfer): void
    {
        InboxNow::forget($transfer->workspace_id);
        event(new InboxPeopleChanged($transfer->workspace_id, $transfer->from_user_id ?? $transfer->requested_by));
    }
}
