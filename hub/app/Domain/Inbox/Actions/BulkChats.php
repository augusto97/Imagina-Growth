<?php

declare(strict_types=1);

namespace App\Domain\Inbox\Actions;

use App\Domain\Contacts\Models\Contact;
use App\Domain\Contacts\Support\ContactRelationship;
use App\Domain\Inbox\Models\InboxTeam;
use App\Domain\Inbox\Queries\InboxNow;
use App\Domain\Inbox\Queries\InboxQuery;
use App\Domain\Inbox\Support\ChatSnapshot;
use App\Domain\Inbox\Support\ManyChats;
use App\Domain\Messaging\Models\Conversation;
use App\Domain\Workspaces\Actions\RecordAuditLog;
use App\Domain\Workspaces\Models\Workspace;
use App\Support\Ids\PrefixedId;
use App\Support\Tenancy\RedisKey;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use InvalidArgumentException;
use Throwable;

/**
 * Varios chats a la vez (0.88.0, docs/diseno/equipo-en-orden.md §2): asignar, etiquetar, posponer, cerrar, marcar como leídos y devolver a la
 * IA hasta `MAX` chats. Es lo mismo que hacerlo en cada uno, por las mismas puertas (`UpdateConversation`, `AssignConversation` y
 * `SnoozeChat`) y con su línea en la historia de cada chat, con tres diferencias: quien recibe varios tiene un solo aviso (`ManyChats`),
 * cerrar varios no manda «¿Cómo te atendimos?» y queda una línea en el registro de actividad.
 *
 * Cada chat va en su transacción, con su fila bloqueada: se vuelve a mirar quién lo ve, si está cerrado, si espera que alguien apruebe una
 * respuesta de la IA y si otra persona lo tomó mientras se elegía (`seen`: a quién veía asignado). El que no aplica se queda como está y
 * se dice por qué (`REASONS`). Lo de antes se guarda para «Deshacer» (`UndoBulkChats`).
 */
final class BulkChats
{
    public const MAX = 50;

    public const ACTIONS = ['assign', 'labels', 'snooze', 'close', 'read', 'give_back'];

    /**
     * Por qué un chat se quedó como estaba: ya estaba así, cerrado, espera que aprueben una respuesta de la IA, lo tomó otra persona, ya no
     * lo ve quien lo pide, no le caben más etiquetas, lo lee quien lo tiene, la IA ya lo atiende, la IA no le responde a esa persona o falló.
     */
    public const REASONS = ['same', 'closed', 'review', 'taken', 'gone', 'labels_full', 'someone_elses', 'ai_on', 'no_ai', 'failed'];

    /** Lo que dura la respuesta de una clave: dos toques, o una señal que se fue y volvió, responden lo mismo. */
    private const REMEMBER_SECONDS = 600;

    private const LOCK_SECONDS = 60;

    /** Estas dos también sirven en un chat cerrado o que espera una aprobación, y no se las quitan a nadie. */
    private const ALWAYS = ['labels', 'read'];

    public function __construct(
        private readonly UpdateConversation $update,
        private readonly AssignConversation $assign,
        private readonly SnoozeChat $snooze,
        private readonly UndoBulkChats $undo,
        private readonly InboxQuery $query,
        private readonly RecordAuditLog $audit,
    ) {}

    /**
     * @param  string  $userId  quien lo hace
     * @param  bool  $seesAll  ve todos los chats (`InboxAccess::seesAll`)
     * @param  list<string>  $conversations  ids públicos (`cnv_…`); uno que ya no existe cuenta como `gone`
     * @param  array{user?: string|null, team?: InboxTeam, add?: list<string>, remove?: list<string>, until?: CarbonImmutable, seen?: array<string, string|null>}  $with
     *                                                                                                                                                                    lo de cada acción; `seen` lleva a quién veía asignado cada chat (`usr_…` o null)
     * @param  string|null  $key  la clave del panel: con la misma, no se hace dos veces
     * @return array{done: int, skipped: list<array{reason: string, count: int}>, undo: string|null, queued: int}
     *
     * @throws LockTimeoutException si la primera vez con esa clave todavía no termina
     */
    public function handle(Workspace $workspace, string $userId, bool $seesAll, string $action, array $conversations, array $with = [], ?string $key = null): array
    {
        if ($key === null) {
            return $this->run($workspace, $userId, $seesAll, $action, $conversations, $with);
        }
        $cache = RedisKey::for($workspace->id, 'inbox:bulk:'.$userId.':'.$key);

        return Cache::lock($cache.':lock', self::LOCK_SECONDS)->block((int) (self::LOCK_SECONDS / 2), function () use ($cache, $workspace, $userId, $seesAll, $action, $conversations, $with): array {
            $before = Cache::get($cache);
            if (is_array($before)) {
                return $before;
            }
            $result = $this->run($workspace, $userId, $seesAll, $action, $conversations, $with);
            Cache::put($cache, $result, self::REMEMBER_SECONDS);

            return $result;
        });
    }

    /**
     * @param  list<string>  $conversations
     * @param  array{user?: string|null, team?: InboxTeam, add?: list<string>, remove?: list<string>, until?: CarbonImmutable, seen?: array<string, string|null>}  $with
     * @return array{done: int, skipped: list<array{reason: string, count: int}>, undo: string|null, queued: int}
     */
    private function run(Workspace $workspace, string $userId, bool $seesAll, string $action, array $conversations, array $with): array
    {
        [$changes, $skipped, $given, $queued] = [[], [], [], []];
        foreach ($this->order($action, array_values(array_unique($conversations))) as $publicId) {
            $id = PrefixedId::decode(Conversation::ID_PREFIX, $publicId);
            try {
                $result = $id === null ? 'gone' : $this->assign->quietly(fn (AssignConversation $assign): string|array => DB::transaction(
                    fn (): string|array => $this->one($id, $publicId, $userId, $seesAll, $action, $with, $assign)));
            } catch (Throwable $e) {
                report($e);
                $result = 'failed';
            }
            if (is_string($result)) {
                $skipped[$result] = ($skipped[$result] ?? 0) + 1;

                continue;
            }
            [$changes[(string) $id], $owner] = $result;
            if ($owner !== null && isset($changes[(string) $id]['after']['assignee_id'])) {
                $given[$owner][] = (string) $id;
            } elseif ($owner === null && isset($with['team'])) {
                $queued[] = (string) $id;
            }
        }
        $batch = (string) Str::uuid();
        ManyChats::assigned($workspace, $given, $userId, $batch);
        if (isset($with['team'])) {
            ManyChats::queued($workspace, $with['team'], $queued, $batch);
        }
        if ($changes !== []) {
            InboxNow::forget($workspace->id);
        }
        if (count($changes) > 1) {
            $this->audit->handle('inbox.chats_bulk', null, ['what' => $action, 'count' => count($changes)], $workspace->id, null, $userId);
        }

        return ['done' => count($changes), 'skipped' => array_map(fn (string $reason, int $count): array => ['reason' => $reason, 'count' => $count], array_keys($skipped), $skipped),
            'undo' => $this->undo->remember($workspace, $userId, $changes), 'queued' => count($queued)];
    }

    /**
     * Un chat, con su fila bloqueada. Devuelve cómo estaba y cómo quedó, con quién lo tiene ahora, o por qué se quedó igual.
     *
     * @param  array{user?: string|null, team?: InboxTeam, add?: list<string>, remove?: list<string>, until?: CarbonImmutable, seen?: array<string, string|null>}  $with
     * @return array{array<string, mixed>, string|null}|string
     */
    private function one(string $id, string $publicId, string $userId, bool $seesAll, string $action, array $with, AssignConversation $assign): array|string
    {
        $c = $this->query->visible(Conversation::query(), $userId, $seesAll)->whereKey($id)->lockForUpdate()->first();
        if ($c === null) {
            return $this->query->takenFromQueue($publicId, $userId, $seesAll) ? 'taken' : 'gone';
        }
        if (! in_array($action, self::ALWAYS, true)) {
            $reason = match (true) {
                $c->status === 'closed' => 'closed',
                $c->ai_hold === 'review' => 'review',
                $action === 'assign' && array_key_exists('user', $with) && $c->assignee_id === $with['user'] => 'same',
                self::takenBySomeone($c, $with['seen'] ?? [], $userId) => 'taken',
                default => null,
            };
            if ($reason !== null) {
                return $reason;
            }
        }
        $before = ChatSnapshot::before($c);
        $reason = $this->apply($c, $action, $with, $userId, $assign);
        if ($reason !== null) {
            return $reason;
        }
        $change = ChatSnapshot::change($c, $before);

        return $change === null ? 'same' : [$change, $c->assignee_id];
    }

    /**
     * @param  array{user?: string|null, team?: InboxTeam, add?: list<string>, remove?: list<string>, until?: CarbonImmutable, seen?: array<string, string|null>}  $with
     * @return string|null por qué no se pudo
     */
    private function apply(Conversation $c, string $action, array $with, string $actor, AssignConversation $assign): ?string
    {
        switch ($action) {
            case 'assign':
                isset($with['team']) ? $assign->toTeam($c, $with['team'], $actor) : $assign->assign($c, $with['user'] ?? null, $actor);

                return null;
            case 'labels':
                try {
                    $this->update->changeLabels($c, $with['add'] ?? [], $with['remove'] ?? [], $actor);
                } catch (InvalidArgumentException) {
                    return 'labels_full';
                }

                return null;
            case 'snooze':
                $this->snooze->handle($c, $with['until'] ?? throw new InvalidArgumentException('until'), $actor);

                return null;
            case 'close':
                // Cerrar varios no le escribe a nadie: sin «¿Cómo te atendimos?». El resultado (0.88.0, §4) va en el tercer dato.
                $this->update->status($c, 'closed', $actor, [], survey: false);

                return null;
            case 'read':
                if ((int) $c->unread_count === 0) {
                    return 'same';
                }

                return (int) $this->update->markRead($c, $actor)->unread_count > 0 ? 'someone_elses' : null;
            case 'give_back':
                if ($c->ai_mode === 'auto' && $c->ai_hold !== 'handoff') {
                    return 'ai_on';
                }
                if (! ContactRelationship::contactAiReplies(Contact::query()->find($c->contact_id))) {
                    return 'no_ai';
                }
                $this->update->aiMode($c, 'auto', $actor);

                return null;
            default:
                throw new InvalidArgumentException($action);
        }
    }

    /**
     * ¿Lo tomó otra persona mientras se elegía? Sin `seen` de ese chat no se sabe, y vale lo que se pidió.
     *
     * @param  array<string, string|null>  $seen
     */
    public static function takenBySomeone(Conversation $c, array $seen, string $userId): bool
    {
        return array_key_exists($c->publicId(), $seen) && $c->assignee_id !== null && $c->assignee_id !== $userId && $c->assignee_id !== $seen[$c->publicId()];
    }

    /**
     * En el orden en que se eligieron. Al devolverlos a la IA, primero el que más lleva esperando: los contesta en ese orden.
     *
     * @param  list<string>  $conversations
     * @return list<string>
     */
    private function order(string $action, array $conversations): array
    {
        if ($action !== 'give_back') {
            return $conversations;
        }
        $ids = array_filter(array_map(fn (string $id): ?string => PrefixedId::decode(Conversation::ID_PREFIX, $id), $conversations));
        $waiting = Conversation::query()->whereIn('id', $ids)->whereNotNull('awaiting_since')->orderBy('awaiting_since')->orderBy('id')->pluck('id')
            ->map(fn ($id): string => PrefixedId::encode(Conversation::ID_PREFIX, (string) $id))->all();

        return array_values(array_unique([...array_intersect($waiting, $conversations), ...$conversations]));
    }
}
