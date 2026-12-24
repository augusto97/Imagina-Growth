<?php

declare(strict_types=1);

namespace App\Domain\Inbox\Actions;

use App\Domain\Contacts\Models\Contact;
use App\Domain\Inbox\Jobs\SendToNextChat;
use App\Domain\Inbox\Media\InboxMedia;
use App\Domain\Inbox\Models\BulkSend;
use App\Domain\Inbox\Models\QuickReply;
use App\Domain\Inbox\Queries\InboxNow;
use App\Domain\Inbox\Support\BulkRecipients;
use App\Domain\Inbox\Support\BulkSendRefused;
use App\Domain\Inbox\Support\ManyChats;
use App\Domain\Inbox\Support\QuickReplySteps;
use App\Domain\Messaging\Data\DispatchResult;
use App\Domain\Messaging\Models\ChannelAccount;
use App\Domain\Messaging\Models\Conversation;
use App\Domain\Messaging\Models\Message;
use App\Domain\Notices\Data\TeamNotice;
use App\Domain\Notices\Jobs\DeliverTeamNotice;
use App\Domain\Workspaces\Actions\RecordAuditLog;
use App\Domain\Workspaces\Models\User;
use App\Http\Middleware\ResolveWorkspace;
use App\Support\Ids\PrefixedId;
use App\Support\Tenancy\CurrentWorkspace;
use App\Support\Tenancy\RedisKey;
use Closure;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use InvalidArgumentException;
use Throwable;

/**
 * Una respuesta rápida con mensaje a varios chats (0.88.0, docs/diseno/equipo-en-orden.md §2.3). Cada uno sale por `SendInboxMessage`, como
 * si se escribiera en ese chat, y después corre lo que dice «Y además» (`RunQuickReplySteps`).
 *
 * - **Nunca dos veces:** la clave de cada mensaje es `inbox:{chat}:bulk-{envío}`, y la del panel (`request_key`) hace que dos toques sean
 *   un solo envío. Una persona tiene uno en marcha a la vez.
 * - **A un mensaje por segundo por número:** cada número tiene su fila (`SendToNextChat`), un chat por trabajo, y el turno se reparte con
 *   los demás envíos por ese número (`turn`).
 * - **Solo a quien está esperando** (`BulkRecipients`), mirado otra vez justo antes de cada uno.
 * - **Si el proceso se cae**, `igr:inbox:later` lo retoma donde iba (`recover`); si pasaron `GIVE_UP_MINUTES`, ya no le escribe a nadie más
 *   y lo dice. `next_at` es hasta cuándo se le espera.
 *
 * - **«Responderles a todos»** los que escriben por lo mismo (0.93.0, `Incidents`): igual, con un mensaje escrito en el momento.
 *
 * En `items` queda en qué va cada chat; quien lo mandó lo ve con `Queries\BulkSendView`. Al terminar, un solo aviso a cada persona que
 * recibió chats (`ManyChats`).
 */
final class SendToChats
{
    /** Pasado este rato el mensaje ya no viene al caso: lo que falte no sale. */
    public const GIVE_UP_MINUTES = 15;

    /** Lo que puede tardar un chat antes de darlo por perdido. */
    private const LEASE_SECONDS = 60;

    private const MAX_ATTEMPTS = 3;

    private const REMEMBER_SECONDS = 3600;

    public function __construct(
        private readonly CurrentWorkspace $current,
        private readonly BulkRecipients $recipients,
        private readonly UseQuickReply $use,
        private readonly SendInboxMessage $send,
        private readonly SendTextParts $parts,
        private readonly RunQuickReplySteps $steps,
        private readonly AssignConversation $assign,
        private readonly RecordAuditLog $audit,
    ) {}

    /** Distingue la respuesta que se mostró de otra: si la cambiaron mientras tanto, no se manda sin verla. */
    public static function version(QuickReply $reply): string
    {
        return sha1((string) json_encode([$reply->body, $reply->attachment['path'] ?? null, $reply->location, $reply->steps]));
    }

    /**
     * @param  list<string>  $conversations  ids públicos, en el orden en que se eligieron
     * @param  array<string, string|null>  $seen  a quién veía asignado cada uno
     *
     * @throws BulkSendRefused
     * @throws LockTimeoutException si la primera vez con esa clave todavía no termina de empezar
     */
    public function start(string $userId, bool $seesAll, QuickReply $reply, array $conversations, array $seen, string $key, ?string $version): BulkSend
    {
        $workspace = $this->current->get();

        return Cache::lock(RedisKey::for($workspace->id, 'inbox:bulk-send:'.$userId), 30)->block(10, function () use ($workspace, $userId, $seesAll, $reply, $conversations, $seen, $key, $version): BulkSend {
            $before = BulkSend::query()->where('user_id', $userId)->where('request_key', $key)->first();
            if ($before !== null) {
                return $before;
            }
            if (BulkSend::query()->where('user_id', $userId)->where('status', BulkSend::RUNNING)->exists()) {
                throw new BulkSendRefused('busy', __('Ya estás enviando a varios chats: espera a que termine o páralo.'), 409);
            }
            if ($version !== null && $version !== self::version($reply)) {
                throw new BulkSendRefused('changed', __('Alguien cambió esta respuesta: mira otra vez cómo queda antes de enviarla.'), 409);
            }
            $sorted = $this->recipients->sort($userId, $seesAll, $reply, $conversations, $seen);
            $items = [];
            foreach ($sorted['why'] as $publicId => $why) {
                $id = PrefixedId::decode(Conversation::ID_PREFIX, $publicId);
                if ($id !== null) {
                    $items[$id] = $why !== null ? ['state' => BulkSend::SKIPPED, 'reason' => $why]
                        : ['state' => BulkSend::WAITING, 'account' => $sorted['chats'][$id]->channel_account_id] + (array_key_exists($publicId, $seen) ? ['seen' => $seen[$publicId] ?? ''] : []);
                }
            }
            $count = count(array_filter($items, fn (array $i): bool => $i['state'] === BulkSend::WAITING));
            if ($count === 0) {
                throw new BulkSendRefused('nobody', __('A ninguno de esos chats se le puede escribir ahora: solo a quien está esperando y escribió en las últimas 24 horas.'));
            }
            $send = BulkSend::query()->create(['workspace_id' => $workspace->id, 'user_id' => $userId, 'quick_reply_id' => $reply->getKey(), 'request_key' => $key,
                'reply' => ['title' => $reply->title, 'body' => $reply->body, 'attachment' => $reply->attachment, 'location' => $reply->location, 'steps' => $reply->steps]
                    + ($reply->incident !== null ? ['incident' => $reply->incident] : []),
                'status' => BulkSend::RUNNING, 'items' => $items, 'total' => count($items), 'next_at' => now()->addSeconds(self::LEASE_SECONDS)]);
            $this->audit->handle('inbox.chats_message', $send, ['reply' => $reply->title, 'count' => $count], $workspace->id, null, $userId);
            $this->launch($send);

            return $send->refresh();
        });
    }

    /** «Parar»: el que está saliendo termina; los demás no salen. */
    public function stop(BulkSend $send): BulkSend
    {
        $this->change($send->id, function (BulkSend $send): void {
            if ($send->status === BulkSend::RUNNING) {
                $send->status = BulkSend::STOPPED;
                self::skipWaiting($send, 'stopped');
            }
        });
        $this->finish($send->id);

        return $send->refresh();
    }

    /** El siguiente chat de ese número (`SendToNextChat`), y deja en la cola el que sigue. */
    public function step(string $sendId, string $account, string $chain): void
    {
        if (! in_array(Cache::get(self::chainKey($this->current->id(), $sendId, $account)), [null, $chain], true)) {
            return; // `igr:inbox:later` ya empezó otra fila para ese número
        }
        $chat = null;
        $late = false;
        $send = $this->change($sendId, function (BulkSend $send) use ($account, &$chat, &$late): void {
            $late = $send->finished_at === null && self::tooLate($send) && $send->next_at?->isPast() === true;
            // Uno a medio enviar es de un trabajo que murió: con su clave no sale dos veces.
            $chat = $send->finished_at !== null || $late ? null : $send->in(BulkSend::SENDING, $account)[0] ?? $send->in(BulkSend::WAITING, $account)[0] ?? null;
            if ($chat !== null) {
                $send->mark($chat, ['state' => BulkSend::SENDING, 'attempts' => ($send->items[$chat]['attempts'] ?? 0) + 1]);
                $send->next_at = now()->addSeconds(self::LEASE_SECONDS)->toImmutable();
            }
        });
        if ($send === null || $late) {
            $late ? $this->giveUp($sendId) : null;

            return;
        }
        $messages = $chat !== null ? $this->deliver($send, $chat) : 0;
        $left = $send->refresh()->status === BulkSend::RUNNING && $send->in(BulkSend::WAITING, $account) !== [];
        $left ? $this->push($send, $account, $chain, $messages) : $this->finish($sendId);
    }

    /** Lo retoma `igr:inbox:later` cuando no siguió a la hora que le tocaba. */
    public function recover(BulkSend $send): void
    {
        if ($send->finished_at !== null || $send->next_at === null || $send->next_at->isFuture()) {
            return;
        }
        $send->status === BulkSend::STOPPED || self::tooLate($send) ? $this->giveUp($send->id) : $this->launch($send);
    }

    /**
     * Escribe en un chat y hace lo que sigue. Lo que pasó queda en su línea; si falló de una forma que puede pasar, vuelve al final de la fila.
     *
     * @return int los mensajes que salieron
     */
    private function deliver(BulkSend $send, string $chatId): int
    {
        try {
            $result = $this->write($send, $chatId);
        } catch (Throwable $e) {
            // Lo que decimos nosotros va con sus palabras: el texto quedó muy largo, el archivo no se puede mandar… (nunca nada del cliente).
            $result = $e::class === InvalidArgumentException::class ? ['reason' => 'text', 'detail' => $e->getMessage()] : $this->failed($send, $chatId, $e);
        }
        if (! isset($result['message'])) {
            $this->settle($send->id, $chatId, $result + ['state' => BulkSend::SKIPPED]);

            return 0;
        }
        $done = ['state' => BulkSend::SENT, 'message' => $result['message'], 'missing' => $result['missing'] === [] ? null : $result['missing']];
        $steps = $send->reply['steps'] ?? [];
        try {
            $this->assign->quietly(fn (AssignConversation $assign) => $this->settle($send->id, $chatId, $done,
                $steps === [] ? null : fn (): array => $this->andThen($send, $chatId, $steps, $result['missing'], $assign)));
        } catch (Throwable $e) {
            // El mensaje ya salió: se anota, y se dice lo que faltó en vez de repetirlo.
            report($e);
            $this->settle($send->id, $chatId, ['missing' => [...$result['missing'], self::handmade()]] + $done);
        }

        return $result['count'];
    }

    /**
     * El mensaje de ese chat, si todavía se le puede escribir.
     *
     * @return array{message: string, count: int, missing: list<string>}|array{reason: string, detail?: string}
     */
    private function write(BulkSend $send, string $chatId): array
    {
        $workspace = $this->current->get();
        $clientId = 'bulk-'.$send->id;
        $c = Conversation::query()->find($chatId);
        if ($c === null) {
            return ['reason' => 'gone'];
        }
        $reply = $send->quickReply();
        $account = ChannelAccount::query()->find($c->channel_account_id);
        $before = self::written($send, $chatId);
        if (! $before && ($why = $this->why($send, $c, $account, $reply)) !== null) {
            return ['reason' => $why];
        }
        $made = $this->use->compose($workspace, Contact::query()->find($c->contact_id), $account, $reply);
        $common = ['client_id' => $clientId, 'text' => $made['text'], 'many' => true];
        if ($made['file'] !== null) {
            $upload = $before ? null : InboxMedia::stageQuickReplyFile($workspace->id, $c->id, $made['file']);
            if ($upload === null && ! $before) {
                return ['reason' => 'file_gone'];
            }
            $result = $this->send->handle($c, ['type' => 'media', 'upload_id' => $upload['id'] ?? ''] + $common, $send->user_id);
        } elseif ($made['text'] !== '') {
            $result = $this->send->handle($c, ['type' => 'text'] + $common, $send->user_id);
        } elseif ($made['location'] !== null) {
            $result = $this->send->handle($c, ['type' => 'location', 'location' => $made['location']] + $common, $send->user_id);
            $made['location'] = null;
        } else {
            return ['reason' => 'empty'];
        }
        $message = PrefixedId::decode(Message::ID_PREFIX, $result['message_id']);
        if ($message === null) {
            return ['reason' => 'denied', 'detail' => (string) $result['reason']];
        }
        $missing = isset($result['rest']) ? [(string) __('Salió solo el comienzo del mensaje')] : [];
        $place = $made['location'] !== null ? $this->send->handle($c->refresh(), ['type' => 'location', 'location' => $made['location'], 'client_id' => $clientId.'-place', 'many' => true], $send->user_id) : null;
        if ($place !== null && ! in_array($place['status'], [DispatchResult::QUEUED, DispatchResult::DUPLICATE], true)) {
            $missing[] = (string) __('No salió la ubicación');
        }

        return ['message' => $message, 'count' => self::count($this->parts, $account, $made) + ($place !== null ? 1 : 0), 'missing' => $missing];
    }

    /**
     * Los mensajes que son el texto y el archivo de una respuesta en ese canal.
     *
     * @param  array{text: string, file: array<string, mixed>|null, blocked?: string|null, location?: array<string, mixed>|null}  $made
     */
    public static function count(SendTextParts $parts, ?ChannelAccount $account, array $made): int
    {
        return 1 + count($parts->split($account, $made['text'], isset($made['file']['kind']) ? (string) $made['file']['kind'] : null)[1]);
    }

    /** Por qué ya no se le escribe: quien lo manda ya no lo ve, o cambió algo desde que lo eligió. */
    private function why(BulkSend $send, Conversation $c, ?ChannelAccount $account, QuickReply $reply): ?string
    {
        // Con el permiso que tiene ahora, también si entra por la agencia o por soporte.
        $user = User::query()->find($send->user_id);
        $role = $user !== null ? ResolveWorkspace::roleFor($user, $this->current->get()) : null;
        if ($role === null || ! $role->can('useInbox')) {
            return 'gone';
        }
        $seen = $send->items[$c->id]['seen'] ?? null;

        return $this->recipients->sort($send->user_id, $role->can('viewAllContacts'), $reply, [$c->publicId()], $seen === null ? [] : [$c->publicId() => $seen === '' ? null : $seen])['why'][$c->publicId()] ?? null;
    }

    /**
     * Lo que dice «Y además», en la misma transacción que anota el chat: o quedan las dos cosas o ninguna.
     *
     * @param  list<array<string, mixed>>  $steps
     * @param  list<string>  $missing
     * @return array<string, mixed>
     */
    private function andThen(BulkSend $send, string $chatId, array $steps, array $missing, AssignConversation $assign): array
    {
        $c = Conversation::query()->whereKey($chatId)->lockForUpdate()->firstOrFail();
        $before = [$c->assignee_id, $c->team_id];
        $result = $this->steps->handle(new QuickReplySteps($this->current->get()), $c, $steps, $send->user_id, $assign);
        $missing = [...$missing, ...$result['missing']];
        $moved = $before !== [$c->assignee_id, $c->team_id];

        return ['missing' => $missing === [] ? null : $missing, 'to' => $moved && $c->assignee_id !== $before[0] ? $c->assignee_id : null, 'queued' => $moved && $c->assignee_id === null ? true : null];
    }

    /**
     * Anota cómo quedó un chat que se estaba enviando; si otro trabajo ya lo anotó, no toca nada (ni corre `$then`).
     *
     * @param  array<string, mixed>  $change
     * @param  (Closure(): array<string, mixed>)|null  $then
     */
    private function settle(string $sendId, string $chat, array $change, ?Closure $then = null): void
    {
        $this->change($sendId, function (BulkSend $send) use ($chat, $change, $then): void {
            if (($send->items[$chat]['state'] ?? null) !== BulkSend::SENDING) {
                return;
            }
            if ($change['state'] === BulkSend::WAITING) {
                // Se intenta otra vez, al final: los demás no esperan por él.
                $items = $send->items;
                $item = $items[$chat];
                unset($items[$chat]);
                $send->items = [...$items, $chat => $item];
                $send->mark($chat, $change);

                return;
            }
            $send->mark($chat, [...$change, 'seen' => null, 'attempts' => null, ...($then !== null ? $then() : [])]);
        });
    }

    /** @return array{state?: string, reason?: string} lo que falló sin razón conocida se intenta otra vez, `MAX_ATTEMPTS` en total */
    private function failed(BulkSend $send, string $chatId, Throwable $e): array
    {
        report($e);

        return ($send->items[$chatId]['attempts'] ?? 1) < self::MAX_ATTEMPTS && $send->status === BulkSend::RUNNING ? ['state' => BulkSend::WAITING] : ['reason' => 'failed'];
    }

    /** Una fila por cada número con chats que faltan. */
    private function launch(BulkSend $send): void
    {
        $accounts = array_unique(array_map(fn (string $chat): string => (string) ($send->items[$chat]['account'] ?? ''), [...$send->in(BulkSend::SENDING), ...$send->in(BulkSend::WAITING)]));
        foreach ($accounts as $account) {
            $chain = (string) Str::uuid();
            Cache::put(self::chainKey($send->workspace_id, $send->id, $account), $chain, self::REMEMBER_SECONDS);
            $this->push($send, $account, $chain);
        }
        if ($accounts === []) {
            $this->finish($send->id);
        }
    }

    /** @param  int  $messages  los que acaban de salir por ese número */
    private function push(BulkSend $send, string $account, string $chain, int $messages = 0): void
    {
        $wait = self::turn($send, $account, $messages);
        BulkSend::query()->whereKey($send->id)->whereNull('finished_at')->update(['next_at' => now()->addSeconds($wait + self::LEASE_SECONDS)]);
        SendToNextChat::dispatch($send->workspace_id, $send->id, $account, $chain)->delay($wait)->afterCommit();
    }

    /**
     * En cuántos segundos le toca el siguiente chat por ese número: un mensaje por segundo, entre todos los envíos que van por él.
     */
    private static function turn(BulkSend $send, string $account, int $messages): int
    {
        $key = RedisKey::for($send->workspace_id, 'inbox:bulk-pace:'.$account);
        $each = 1 + (is_array($send->reply['location'] ?? null) ? 1 : 0);
        try {
            return Cache::lock($key.':lock', 5)->block(2, function () use ($key, $each, $messages): int {
                $now = now()->getTimestampMs() / 1000;
                $slot = max((float) Cache::get($key, 0), $now + $messages);
                Cache::put($key, $slot + $each, self::REMEMBER_SECONDS);

                return (int) ceil(round($slot - $now, 3));
            });
        } catch (LockTimeoutException) {
            return max(1, $messages);
        }
    }

    /** No pudo seguir: a quien le falta ya no se le escribe, y se le dice a quien lo mandó. */
    private function giveUp(string $sendId): void
    {
        $send = $this->change($sendId, function (BulkSend $send): void {
            foreach ($send->in(BulkSend::SENDING) as $chat) {
                $message = self::message($send, $chat);
                $send->mark($chat, $message !== null ? ['state' => BulkSend::SENT, 'message' => $message, 'missing' => ($send->reply['steps'] ?? []) === [] ? null : [self::handmade()]]
                    : ['state' => BulkSend::SKIPPED, 'reason' => 'late']);
            }
            self::skipWaiting($send, 'late');
        });
        $this->finish($sendId);
        if ($send === null || $send->status !== BulkSend::RUNNING || ! in_array('late', array_column($send->items, 'reason'), true)) {
            return;
        }
        DeliverTeamNotice::for($this->current->get(), new TeamNotice(
            kind: 'conversation.bulk_interrupted', group: 'conversations',
            title: __('Se interrumpió «:title»: salió a :sent de :total chats', ['title' => $send->reply['title'], 'sent' => count($send->in(BulkSend::SENT)), 'total' => $send->total]),
            body: __('Mira a quién le falta y vuelve a enviárselo.'), path: 'bandeja?envio='.$send->publicId(), dedupe: 'inbox-bulk:'.$send->id.':late', userIds: [$send->user_id],
        ));
    }

    /** Si ya no falta ninguno, queda terminado y cada persona que recibió chats tiene un solo aviso. */
    private function finish(string $sendId): void
    {
        $now = false;
        $send = $this->change($sendId, function (BulkSend $send) use (&$now): void {
            $now = $send->finished_at === null && $send->in(BulkSend::WAITING) === [] && $send->in(BulkSend::SENDING) === [];
            if ($now) {
                $send->fill(['status' => $send->status === BulkSend::RUNNING ? BulkSend::DONE : $send->status, 'finished_at' => now(), 'next_at' => null]);
            }
        });
        if ($send === null || ! $now) {
            return;
        }
        [$workspace, $given] = [$this->current->get(), []];
        foreach ($send->items as $chat => $item) {
            if (isset($item['to'])) {
                $given[$item['to']][] = (string) $chat;
            }
        }
        ManyChats::assigned($workspace, $given, $send->user_id, 'send-'.$send->id);
        $team = QuickReplySteps::team($send->reply['steps'] ?? []);
        if ($team !== null) {
            ManyChats::queued($workspace, $team, array_values(array_map('strval', array_keys(array_filter($send->items, fn (array $i): bool => ($i['queued'] ?? false) === true)))), 'send-'.$send->id);
        }
        if (($send->reply['steps'] ?? []) !== []) {
            InboxNow::forget($workspace->id);
        }
    }

    /** Cambia el envío con su fila bloqueada: dos números van a la vez. @param  Closure(BulkSend): void  $change */
    private function change(string $sendId, Closure $change): ?BulkSend
    {
        return DB::transaction(function () use ($sendId, $change): ?BulkSend {
            $send = BulkSend::query()->whereKey($sendId)->lockForUpdate()->first();
            if ($send !== null) {
                $change($send);
                $send->save();
            }

            return $send;
        }, 3);
    }

    private static function skipWaiting(BulkSend $send, string $reason): void
    {
        foreach ($send->in(BulkSend::WAITING) as $chat) {
            $send->mark($chat, ['state' => BulkSend::SKIPPED, 'reason' => $reason, 'seen' => null]);
        }
    }

    private static function tooLate(BulkSend $send): bool
    {
        return $send->created_at === null || $send->created_at->addMinutes(self::GIVE_UP_MINUTES)->isPast();
    }

    /** ¿El mensaje de ese chat ya salió antes de un corte? */
    private static function written(BulkSend $send, string $chat): bool
    {
        return self::message($send, $chat) !== null;
    }

    private static function message(BulkSend $send, string $chat): ?string
    {
        $id = Message::query()->where('idempotency_key', 'inbox:'.$chat.':bulk-'.$send->id)->value('id');

        return is_string($id) ? $id : null;
    }

    private static function handmade(): string
    {
        return (string) __('No pudimos hacer lo que sigue después del mensaje: hazlo a mano');
    }

    private static function chainKey(string $workspaceId, string $sendId, string $account): string
    {
        return RedisKey::for($workspaceId, 'inbox:bulk-chain:'.$sendId.':'.$account);
    }
}
