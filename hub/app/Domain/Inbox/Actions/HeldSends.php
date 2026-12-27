<?php

declare(strict_types=1);

namespace App\Domain\Inbox\Actions;

use App\Domain\Inbox\Jobs\ReleaseHeldSend;
use App\Domain\Inbox\Jobs\RunConversationAgent;
use App\Domain\Inbox\Media\InboxMedia;
use App\Domain\Inbox\Models\HeldSend;
use App\Domain\Inbox\Models\MessageAttachment;
use App\Domain\Inbox\Models\QuickReply;
use App\Domain\Inbox\Realtime\ChatPulse;
use App\Domain\Inbox\Realtime\InboxUpdated;
use App\Domain\Inbox\Support\ChatPreview;
use App\Domain\Inbox\Support\SentAnswer;
use App\Domain\Inbox\Support\TeamStepsIn;
use App\Domain\Messaging\Data\DispatchResult;
use App\Domain\Messaging\Email\Mailbox\MailDraft;
use App\Domain\Messaging\Jobs\SendMessageJob;
use App\Domain\Messaging\Models\Conversation;
use App\Domain\Messaging\Models\Message;
use App\Domain\Notices\Data\TeamNotice;
use App\Domain\Notices\Jobs\DeliverTeamNotice;
use App\Domain\Workspaces\Models\Workspace;
use App\Support\Ids\PrefixedId;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use InvalidArgumentException;
use Symfony\Component\Uid\Ulid;
use Throwable;

/**
 * «Deshacer un envío» (0.88.0, docs/diseno/equipo-en-orden.md §8): lo que alguien del equipo manda desde el editor espera 5 o 10
 * segundos en el hub antes de salir. Lo suelta la pantalla a su hora; si se cerró la pestaña o se fue la señal, el hub `GRACE_SECONDS`
 * después (`ReleaseHeldSend`) y, si hasta eso se perdió, `igr:inbox:held` cada minuto.
 *
 * **Nunca se pierde.** Un error pasajero lo devuelve a la espera y se intenta otra vez, `GIVE_UP_MINUTES` como mucho. Lo que de verdad
 * no puede salir queda `failed` con el motivo y el texto: la pantalla lo muestra en el chat y, si lo soltó el hub, le avisa a quien lo
 * escribió.
 *
 * **Nunca sale dos veces y, si se deshizo, nunca sale.** Soltar y deshacer lo toman con un `UPDATE` condicionado: gana uno. Quien lo
 * suelta tiene un alquiler (`locked_until`): si su proceso se cae, otro termina, y lo que ya había salido no se repite porque cada parte
 * va con su propia clave (`inbox:{chat}:{client_id}`). Deshacer algo que todavía no llegó deja la marca `undone`: si llega, no entra.
 *
 * **Queda como si hubiera salido al hacer clic**: `SendInboxMessage` recibe esa hora. Los del mismo chat salen en el orden de los
 * clics, de a uno (candado por chat), y ninguno antes de que venza la espera del anterior. Mientras tanto la IA y lo que sale solo
 * esperan (`pending`, `ahead`), y otra cosa que haga una persona en el chat lo hace salir antes (`flush`).
 *
 * **«Y además» de una respuesta rápida** (§2.3: etiquetar, pasar el chat, cerrarlo) se hace cuando todo salió, una vez por envío
 * (`RunQuickReplySteps::afterSend`, `after`). Siempre **sin** el candado del chat: cerrar lo vuelve a pedir para sacar lo que falte.
 *
 * Solo lo que se escribe en el editor: texto, archivos, notas de voz y la ubicación de una respuesta rápida. Una plantilla, un cobro,
 * un cupón, productos o una llamada tienen su propia ventana para revisar antes de mandar.
 */
final class HeldSends
{
    /** Lo que se puede elegir en «Preferencias»; con «No esperar», el envío no pasa por aquí. */
    public const SECONDS = [5, 10];

    /** El texto, los 10 archivos y la ubicación de un solo clic. */
    public const MAX_ITEMS = 12;

    /** Lo que separa las partes de un envío: con ese orden quedan en el chat y salen (un texto largo usa una por mensaje). */
    private const PART_MS = 20;

    /** Lo que se le da a la pantalla para soltarlo antes de que lo haga el hub. */
    public const GRACE_SECONDS = 5;

    /** Quien espera a saber si sale (la IA, una acción del chat, los que vigilan la demora) vuelve a mirar cada tanto, `LOOKS` veces como mucho. */
    public const LOOK_SECONDS = 3;

    public const LOOKS = 8;

    private const LEASE_SECONDS = 30;

    /** Lo que se espera a otro proceso que está soltando los de este chat. */
    private const TURN_SECONDS = 3;

    /** Uno que no logra salir deja de detener a los demás. */
    private const STUCK_SECONDS = 60;

    private const GIVE_UP_MINUTES = 15;

    private const KEEP_DAYS = 1;

    private const KEEP_FAILED_DAYS = 7;

    public function __construct(private readonly SendInboxMessage $send, private readonly RunQuickReplySteps $steps) {}

    /**
     * Guarda lo que se mandó con un clic. Repetir el pedido devuelve el que ya estaba.
     *
     * @param  list<array<string, mixed>>  $items  cada parte como en `SendInboxMessage::handle`: type (text | media | location), client_id y lo suyo
     * @param  string|null  $replyId  la respuesta rápida que se usó (`qr_…`): lo que hace con el chat, cuando salga
     * @return HeldSend|array{status: string, message_id: null, until: string|null, reason: string|null, text: null} lo guardado, o lo que respondería el envío si ahora no puede salir
     *
     * @throws InvalidArgumentException si el texto, un archivo o la cita no sirven: no queda nada guardado
     */
    public function hold(Conversation $c, string $userId, string $clientId, int $seconds, array $items, bool $keepAi = false, ?string $replyId = null): HeldSend|array
    {
        $known = self::find($clientId, $userId);
        if ($known !== null) {
            return $known;
        }
        $blocked = $this->send->check($c, $items, $userId);
        if ($blocked !== null) {
            return $blocked;
        }
        [$clicked, $release] = self::times($c->id, $seconds);
        try {
            $row = HeldSend::query()->create([
                'workspace_id' => $c->workspace_id, 'conversation_id' => $c->id, 'user_id' => $userId, 'client_id' => $clientId,
                'items' => self::kept($c, $items), 'keep_ai' => $keepAi, 'quick_reply_id' => $replyId !== null ? PrefixedId::decode(QuickReply::ID_PREFIX, $replyId) : null,
                'status' => 'held', 'clicked_at' => $clicked, 'release_at' => $release,
            ]);
        } catch (UniqueConstraintViolationException) {
            // El mismo pedido dos veces, o se deshizo antes de llegar.
            return self::find($clientId, $userId) ?? throw new InvalidArgumentException(__('No se pudo enviar. Inténtalo de nuevo.'));
        }
        try {
            ReleaseHeldSend::dispatch($c->workspace_id, $row->id)->delay($release->addSeconds(self::GRACE_SECONDS))->afterCommit();
        } catch (Throwable $e) {
            report($e); // la fila de trabajos no está: lo suelta la pantalla o `igr:inbox:held`
        }

        return $row;
    }

    /** Uno de esa persona, por el `client_id` que le puso su pantalla. */
    public static function find(string $clientId, string $userId): ?HeldSend
    {
        return HeldSend::query()->where('client_id', $clientId)->where('user_id', $userId)->first();
    }

    /**
     * Lo suelta y, antes, los del mismo chat que van primero: los de esa persona y los de otra a los que ya se les acabó el tiempo. Si otro
     * proceso los está soltando, queda como estaba: quien llama vuelve a mirar.
     *
     * @param  string|null  $screen  la persona que lo está viendo en su pantalla: a ella no se le avisa si no sale, porque lo ve
     * @param  bool  $again  «Volver a enviar» uno que no pudo salir
     */
    public function release(HeldSend $row, ?string $screen = null, bool $again = false): HeldSend
    {
        /** @var list<HeldSend> $sent */
        $sent = []; // los que salieron en esta vuelta
        try {
            $row = Cache::lock('igr-held:'.$row->conversation_id, self::LEASE_SECONDS)->block(self::TURN_SECONDS, function () use ($row, $screen, $again, &$sent): HeldSend {
                if (in_array($row->refresh()->status, $again ? ['sent', 'undone'] : ['sent', 'undone', 'failed'], true)) {
                    return $row;
                }
                $before = self::open($row->conversation_id)->where('clicked_at', '<', self::stamp($row->clicked_at))
                    ->where(fn (Builder $q) => $q->where('user_id', $row->user_id)->orWhere('release_at', '<=', self::stamp(CarbonImmutable::now())));
                foreach ($before->orderBy('clicked_at')->get() as $earlier) {
                    if ($this->deliver($earlier, $screen)->status === 'releasing') {
                        return $row; // un proceso que se cayó lo tiene todavía: este va después
                    }
                    $sent[] = $earlier;
                }

                return $sent[] = $this->deliver($row, $screen, $again);
            });
        } catch (LockTimeoutException) {
            return $row->refresh();
        }
        foreach ($sent as $done) {
            $this->after($done, $screen, true);
        }

        return $sent === [] ? $this->after($row, $screen) : $row;
    }

    /**
     * Lo que la respuesta rápida hace además con el chat, si ya salió todo. Se puede llamar otra vez (la pantalla no alcanzó a oír la
     * respuesta, el proceso se cayó justo después de enviar): se hace una sola y devuelve lo mismo (`HeldSend::$did`).
     *
     * @param  bool  $now  salió en esta vuelta: si algo de eso ya no se puede y nadie lo está viendo, se le avisa a quien lo escribió
     */
    private function after(HeldSend $row, ?string $screen, bool $now = false): HeldSend
    {
        $c = $row->status === 'sent' && $row->quick_reply_id !== null ? Conversation::query()->find($row->conversation_id) : null;
        if ($c === null) {
            return $row;
        }
        $workspace = Workspace::query()->findOrFail($row->workspace_id);
        $row->did = $this->steps->afterSend($workspace, $c, PrefixedId::encode(QuickReply::ID_PREFIX, (string) $row->quick_reply_id), $row->client_id, DispatchResult::QUEUED, $row->user_id);
        if ($now && $screen !== $row->user_id && ($row->did['missing'] ?? []) !== []) {
            DeliverTeamNotice::for($workspace, new TeamNotice(
                kind: 'conversation.held_failed', group: 'conversations', title: __('Salió tu mensaje para :name, pero faltó algo', ['name' => ChatPreview::name($c)]),
                body: implode('. ', $row->did['missing']).'.', path: 'bandeja/'.$c->publicId(), dedupe: 'held:'.$row->id.':steps',
                subjectType: 'conversation', subjectId: $c->id, userIds: [$row->user_id], contactId: $c->contact_id,
            ));
        }

        return $row;
    }

    /** Lo que nadie soltó a su hora, o lo que un proceso dejó a medias. Null si ya no hay nada que hacer. */
    public function releaseDue(string $id): ?HeldSend
    {
        $row = HeldSend::query()->find($id);
        $now = CarbonImmutable::now();
        if ($row?->status === 'sent') {
            $this->after($row, null); // por si se cayó antes de lo que sigue; si ya se hizo, no pasa nada

            return null;
        }

        return $row !== null && (($row->status === 'held' && $row->release_at->lessThanOrEqualTo($now)) || ($row->status === 'releasing' && $row->locked_until?->lessThan($now)))
            ? $this->release($row) : null;
    }

    /**
     * «Deshacer», o quitar uno que no pudo salir. Lo devuelve como quedó: `undone` con lo que había escrito, o `sent` o `releasing` si ya
     * iba en camino. Si todavía no había llegado, queda la marca para que no entre; con `$c` null (el chat ya no se ve), null.
     */
    public function undo(string $clientId, string $userId, ?Conversation $c): ?HeldSend
    {
        for ($try = 1; $try <= 3; $try++) {
            $row = self::find($clientId, $userId);
            if ($row !== null) {
                $mine = HeldSend::query()->whereKey($row->id)->whereIn('status', ['held', 'failed'])->update(['status' => 'undone', 'locked_until' => null, 'problem' => null]) === 1;
                $row->refresh();
                if ($row->status === 'undone') {
                    self::restoreFiles($row);
                }
                if ($mine) {
                    self::wakeAi($row);
                }

                return $row;
            }
            if ($c === null) {
                return null;
            }
            $now = CarbonImmutable::now();
            try {
                return HeldSend::query()->create(['workspace_id' => $c->workspace_id, 'conversation_id' => $c->id, 'user_id' => $userId, 'client_id' => $clientId,
                    'items' => null, 'status' => 'undone', 'clicked_at' => $now, 'release_at' => $now]);
            } catch (UniqueConstraintViolationException) {
                // Llegó justo ahora: se deshace esa.
            }
        }

        return null;
    }

    /**
     * Antes de otra cosa que hace una persona en el chat (mandar algo que no espera, cerrarlo, cambiar la IA), sale lo que todavía se
     * podía deshacer: así queda en su orden. Lo que hace la IA o el sistema no apura a nadie.
     *
     * @param  bool  $everyone  también lo de otras personas: cerrar el chat o cambiar la IA vale para todos
     */
    public static function flush(Conversation $c, string $actor, bool $everyone = false): void
    {
        if (! PrefixedId::isUlid($actor)) {
            return;
        }
        // También lo que otro proceso está mandando ahora: se espera a que termine.
        $rows = self::open($c->id)->when(! $everyone, fn (Builder $q) => $q->where('user_id', $actor))->orderBy('clicked_at')->get();
        foreach ($rows as $row) {
            try {
                app(self::class)->release($row, $actor);
            } catch (Throwable $e) {
                report($e); // sigue a la espera y sale en el siguiente intento
            }
        }
        if ($rows->isNotEmpty()) {
            $c->refresh();
        }
    }

    /** ¿Alguien del equipo ya escribió en este chat y todavía lo puede deshacer? Entonces ni la IA ni nada automático contesta. */
    public static function pending(string $conversationId): bool
    {
        return self::open($conversationId)->exists();
    }

    /**
     * Lo mismo para varios chats, en una consulta.
     *
     * @param  list<string>  $conversationIds
     * @return list<string> los que sí
     */
    public static function pendingAmong(array $conversationIds): array
    {
        return $conversationIds === [] ? [] : array_values(array_map(strval(...), self::open($conversationIds)->distinct()->pluck('conversation_id')->all()));
    }

    /** Lo mismo dentro de una consulta de chats (0.93.0): deja por fuera los que alguien ya está contestando. */
    public static function without(QueryBuilder $chats, string $workspaceId, string $column = 'conversations.id'): QueryBuilder
    {
        return $chats->whereNotExists(fn (QueryBuilder $q) => $q->select(DB::raw(1))->from('inbox_held_sends as held')->where('held.workspace_id', $workspaceId)->whereColumn('held.conversation_id', $column)
            ->whereIn('held.status', ['held', 'releasing'])->where('held.release_at', '>', self::stamp(CarbonImmutable::now()->subSeconds(self::STUCK_SECONDS))));
    }

    /**
     * ¿Este mensaje, que ya está en la fila, tiene que esperar? Lo que escribió la IA, siempre: si la persona no lo deshace, su respuesta
     * sobra (`TeamStepsIn::whileQueued`). Lo demás, si se escribió después de algo que todavía se puede deshacer, para que al cliente le
     * lleguen en el orden de los clics.
     */
    public static function ahead(Message $message): bool
    {
        $chat = $message->conversation_id ?? $message->source_id;
        if ($chat === null || ! in_array($message->source_type, ChatPulse::LIVE_SOURCES, true)) {
            return false;
        }
        // Uno que también esperó solo le da el paso a lo de otra persona: lo suyo ya se está mandando.
        $waited = isset(((array) $message->payload)['clicked_at']);
        $first = self::open($chat)->when($waited, fn (Builder $q) => $q->where('status', 'held'))->orderBy('clicked_at')->first(['id', 'workspace_id', 'clicked_at']);
        if ($first === null) {
            return false;
        }
        // Por el ULID, que tiene milisegundos; uno que se volvió a enviar conserva el suyo y cambia la hora de la fila.
        $written = CarbonImmutable::instance(Ulid::fromString($message->id)->getDateTime())->max($message->queued_at ?? '1970-01-01');

        return TeamStepsIn::fromAgent($message) || $written->greaterThan($first->clicked_at);
    }

    /**
     * Lo que esa persona todavía puede deshacer en el chat, y lo suyo que no pudo salir: para volver a pintarlo al abrirlo.
     *
     * @return list<array<string, mixed>>
     */
    public static function of(Conversation $c, string $userId): array
    {
        return array_values(HeldSend::query()->where('conversation_id', $c->id)->where('user_id', $userId)->whereIn('status', ['held', 'releasing', 'failed'])
            ->orderBy('clicked_at')->get()->map(self::present(...))->all());
    }

    /**
     * Cómo va un envío, para la pantalla de quien lo escribió.
     *
     * @return array<string, mixed>
     */
    public static function present(HeldSend $row): array
    {
        return [
            'client_id' => $row->client_id, 'status' => $row->status, 'at' => $row->clicked_at->format('Y-m-d\TH:i:s.vP'), 'keep_ai' => $row->keep_ai,
            // Los milisegundos que le quedan: la hora del aparato puede estar mal.
            'release_in' => $row->status === 'held' ? max(0, (int) CarbonImmutable::now()->diffInMilliseconds($row->release_at)) : 0,
            // La respuesta rápida que se usó, para volver a ponerla al deshacer.
            'quick_reply_id' => $row->quick_reply_id !== null ? PrefixedId::encode(QuickReply::ID_PREFIX, $row->quick_reply_id) : null,
            'items' => $row->status === 'sent' ? [] : array_map(fn (array $item): array => [
                'type' => $item['type'], 'client_id' => $item['client_id'], 'text' => $item['text'] ?? null, 'reply_to' => $item['reply_to'] ?? null, 'location' => $item['location'] ?? null,
                'upload' => is_array($item['upload'] ?? null) ? array_diff_key($item['upload'], ['path' => true]) : null,
            ] + (isset($item['uploads']) ? ['uploads' => array_map(fn (array $u): array => array_diff_key($u, ['path' => true]), $item['uploads'])] : []) + (isset($item['cc']) ? ['cc' => $item['cc']] : []), array_values($row->items ?? [])),
            'problem' => $row->status === 'failed' ? $row->problem : null,
        ];
    }

    /**
     * Borra los que ya cumplieron: un día después de salir o deshacerse, y una semana después de no poder salir (con su archivo, si
     * ningún mensaje lo usa). De todos los negocios.
     */
    public static function prune(int $limit = 500): int
    {
        $done = 0;
        $now = CarbonImmutable::now();
        $rows = HeldSend::withoutWorkspaceScope()
            ->where(fn (Builder $q) => $q->whereIn('status', ['sent', 'undone'])->where('updated_at', '<', $now->subDays(self::KEEP_DAYS)))
            ->orWhere(fn (Builder $q) => $q->where('status', 'failed')->where('updated_at', '<', $now->subDays(self::KEEP_FAILED_DAYS)))
            ->limit($limit)->get();
        foreach ($rows->groupBy('workspace_id') as $workspaceId => $mine) {
            self::deleteFiles((string) $workspaceId, array_values($mine->where('status', 'failed')->flatMap(fn (HeldSend $r): array => self::paths($r->items ?? []))->all()));
            $done += HeldSend::withoutWorkspaceScope()->where('workspace_id', $workspaceId)->whereIn('id', $mine->pluck('id'))->delete();
        }

        return $done;
    }

    /**
     * Borra los de esos chats y los archivos que ningún mensaje usa (privacidad: `DeleteContactData`). Sin el espacio de trabajo activo:
     * lee las filas directo.
     *
     * @param  list<string>  $conversationIds
     */
    public static function purge(string $workspaceId, array $conversationIds): int
    {
        $rows = DB::table('inbox_held_sends')->where('workspace_id', $workspaceId)->whereIn('conversation_id', $conversationIds);
        $paths = [];
        foreach ((clone $rows)->whereNotNull('items')->pluck('items') as $items) {
            $list = rescue(fn () => json_decode(Crypt::decryptString((string) $items), true), report: false);
            $paths = [...$paths, ...self::paths(is_array($list) ? $list : [])];
        }
        self::deleteFiles($workspaceId, $paths);

        return $rows->delete();
    }

    /**
     * La hora del clic, siempre después de la del anterior del chat, y cuándo sale: nunca antes que el anterior, que todavía se puede
     * deshacer.
     *
     * @return array{0: CarbonImmutable, 1: CarbonImmutable}
     */
    private static function times(string $conversationId, int $seconds): array
    {
        $now = CarbonImmutable::now();
        $recent = HeldSend::query()->where('conversation_id', $conversationId)->where('clicked_at', '>=', self::stamp($now->subSeconds(self::STUCK_SECONDS)))
            ->get(['id', 'workspace_id', 'clicked_at', 'release_at', 'status']);
        $last = $recent->max('clicked_at');
        $clicked = $last !== null ? $now->max($last->addMilliseconds(self::PART_MS * self::MAX_ITEMS)) : $now;
        $release = $clicked->addSeconds($seconds);
        $before = $recent->where('status', 'held')->max('release_at');

        return [$clicked, $before !== null ? $release->max($before) : $release];
    }

    /**
     * Lo que se guarda de cada parte, con los datos del archivo: aunque se vacíe la caché, el mensaje sale.
     *
     * @param  list<array<string, mixed>>  $items
     * @return list<array<string, mixed>>
     */
    private static function kept(Conversation $c, array $items): array
    {
        $out = [];
        foreach ($items as $n => $item) {
            $upload = $item['type'] === 'media' ? InboxMedia::pending($c->workspace_id, $c->id, (string) ($item['upload_id'] ?? '')) : null;
            // Un correo (0.96.0) lleva varios en la misma parte, y su copia.
            $more = array_values(array_filter(array_map(fn (string $id): ?array => InboxMedia::pending($c->workspace_id, $c->id, $id), array_slice(MailDraft::ids($item), $upload !== null ? 1 : 0))));
            $out[] = ['n' => $n, 'type' => $item['type'], 'client_id' => (string) $item['client_id']] + array_filter([
                'text' => $item['text'] ?? null, 'reply_to' => $item['reply_to'] ?? null, 'location' => $item['type'] === 'location' ? $item['location'] ?? null : null, 'upload' => $upload,
                'uploads' => $more, 'cc' => $item['cc'] ?? null,
            ], fn ($v) => $v !== null && $v !== '' && $v !== []);
        }

        return $out;
    }

    /**
     * Los del chat (o de varios) que todavía pueden salir. Uno que lleva un minuto sin lograrlo ya no detiene a nadie: sale cuando pueda.
     *
     * @param  string|list<string>  $conversations
     * @return Builder<HeldSend>
     */
    private static function open(string|array $conversations): Builder
    {
        return HeldSend::query()->whereIn('conversation_id', (array) $conversations)->whereIn('status', ['held', 'releasing'])
            ->where('release_at', '>', self::stamp(CarbonImmutable::now()->subSeconds(self::STUCK_SECONDS)));
    }

    /** Manda lo que falta de un envío, si nadie más lo tomó. */
    private function deliver(HeldSend $row, ?string $screen, bool $again = false): HeldSend
    {
        $now = CarbonImmutable::now();
        $took = HeldSend::query()->whereKey($row->id)->where(fn (Builder $q) => $q->whereIn('status', $again ? ['held', 'failed'] : ['held'])
            ->orWhere(fn (Builder $q) => $q->where('status', 'releasing')->where('locked_until', '<', self::stamp($now))))
            ->update(['status' => 'releasing', 'locked_until' => self::stamp($now->addSeconds(self::LEASE_SECONDS))]) === 1;
        $failed = $row->status === 'failed';
        $row->refresh();
        if (! $took) {
            return $row;
        }
        $c = Conversation::query()->find($row->conversation_id);
        if ($c === null) {
            $row->delete(); // borraron los datos de la persona

            return $row->forceFill(['status' => 'undone', 'items' => null]);
        }
        try {
            if ($failed) {
                // «Volver a enviar»: cuenta desde ahora, después de lo que se haya escrito mientras tanto.
                $row->forceFill(['clicked_at' => $now, 'release_at' => $now, 'problem' => null])->save();
            }
            for ($items = array_values($row->items ?? []); $items !== []; array_shift($items)) {
                $refused = $this->sendPart($c, $row, $items[0]);
                if ($refused !== null) {
                    return $this->refuse($row, $c, $items, $refused, $screen);
                }
                // Lo que ya salió se quita: si algo falla después, solo falta lo demás.
                $row->forceFill(['items' => array_slice($items, 1), 'locked_until' => CarbonImmutable::now()->addSeconds(self::LEASE_SECONDS)])->save();
            }
            $row->forceFill(['status' => 'sent', 'items' => null, 'locked_until' => null, 'problem' => null])->save();
        } catch (Throwable $e) {
            $this->giveBack($row, $c, $screen);

            throw $e;
        }

        return $row;
    }

    /**
     * Manda una parte con la hora del clic. Null si salió (o ya había salido), o por qué no puede.
     *
     * @param  array<string, mixed>  $item
     * @return array<string, mixed>|null
     */
    private function sendPart(Conversation $c, HeldSend $row, array $item): ?array
    {
        $upload = is_array($item['upload'] ?? null) ? $item['upload'] : null;
        foreach (self::uploads($item) as $one) {
            InboxMedia::restore($c->workspace_id, $c->id, $one);
        }
        $input = array_diff_key($item, ['n' => true, 'upload' => true, 'uploads' => true]) + ['keep_ai' => $row->keep_ai] + ($upload !== null ? ['upload_id' => (string) $upload['id']] : [])
            + (isset($item['uploads']) ? ['files' => array_column($item['uploads'], 'id')] : []);
        try {
            $result = $this->send->handle($c, $input, $row->user_id, $row->clicked_at->addMilliseconds(self::PART_MS * (int) ($item['n'] ?? 0)));
        } catch (InvalidArgumentException $e) {
            return ['status' => 'invalid', 'reason' => null, 'until' => null, 'message' => $e->getMessage()];
        }

        if ($result['status'] === DispatchResult::DUPLICATE) {
            self::requeue($c, (string) $item['client_id']);
        }

        return in_array($result['status'], [DispatchResult::QUEUED, DispatchResult::DUPLICATE], true) ? null
            : SentAnswer::of(Workspace::query()->findOrFail($c->workspace_id), $c, $result)[0];
    }

    /**
     * Ya estaba escrito: si el proceso de antes se cayó justo antes de ponerlo en la fila, se pone ahora. Si ya estaba, no pasa nada: lo
     * toma uno solo (`SendMessageJob`).
     */
    private static function requeue(Conversation $c, string $clientId): void
    {
        $key = 'inbox:'.$c->id.':'.$clientId;
        foreach (Message::query()->where(fn (Builder $q) => $q->where('idempotency_key', $key)->orWhere('idempotency_key', 'like', $key.':%'))->where('status', 'queued')->get() as $message) {
            SendMessageJob::dispatch($message->workspace_id, $message->id)->onQueue(SendMessageJob::queueFor($message->channel->value, $message->source_type))->afterCommit();
        }
    }

    /**
     * No puede salir: queda con el motivo y lo que faltó. Si nadie lo está viendo, se le avisa a quien lo escribió.
     *
     * @param  list<array<string, mixed>>  $items  lo que faltó, empezando por la parte que no pudo
     * @param  array<string, mixed>  $why
     */
    private function refuse(HeldSend $row, Conversation $c, array $items, array $why, ?string $screen): HeldSend
    {
        $rest = is_string($why['rest'] ?? null) && $why['rest'] !== '' ? $why['rest'] : null;
        if ($rest !== null) {
            // De un texto largo ya salieron unos mensajes: falta lo demás, como uno nuevo.
            $items[0] = ['n' => $items[0]['n'] ?? 0, 'type' => 'text', 'client_id' => (string) Str::uuid(), 'text' => $rest];
        }
        $row->forceFill(['status' => 'failed', 'items' => $items, 'locked_until' => null, 'problem' => array_intersect_key($why, array_flip(['status', 'reason', 'until', 'message', 'until_local']))
            + ['partly' => $rest !== null || (int) ($items[0]['n'] ?? 0) > 0]])->save();
        if ($screen !== $row->user_id) {
            event(new InboxUpdated($c->workspace_id, $c->publicId(), 'held', $c->assignee_id));
            DeliverTeamNotice::for(Workspace::query()->findOrFail($c->workspace_id), new TeamNotice(
                kind: 'conversation.held_failed', group: 'conversations', title: __('No salió tu mensaje para :name', ['name' => ChatPreview::name($c)]),
                body: (string) ($why['message'] ?? ''), path: 'bandeja/'.$c->publicId(), dedupe: 'held:'.$row->id.':failed',
                subjectType: 'conversation', subjectId: $c->id, userIds: [$row->user_id], contactId: $c->contact_id,
            ));
        }

        return $row;
    }

    /** Falló algo que no depende del mensaje (la base de datos, la fila de trabajos): vuelve a la espera y se intenta otra vez, un rato como mucho. */
    private function giveBack(HeldSend $row, Conversation $c, ?string $screen): void
    {
        try {
            if ($row->clicked_at->lessThan(CarbonImmutable::now()->subMinutes(self::GIVE_UP_MINUTES))) {
                $this->refuse($row, $c, array_values($row->items ?? []), ['status' => 'error', 'reason' => null, 'until' => null, 'message' => __('No se pudo enviar después de varios intentos. Inténtalo de nuevo.')], $screen);
            } else {
                HeldSend::query()->whereKey($row->id)->where('status', 'releasing')->update(['status' => 'held', 'locked_until' => null]);
            }
        } catch (Throwable $e) {
            report($e); // queda con su alquiler: cuando venza, lo retoma `igr:inbox:held`
        }
    }

    /** La IA se había hecho a un lado porque el equipo contestaba (`TeamStepsIn`): si se deshizo y el cliente sigue sin respuesta, le toca a ella. */
    private static function wakeAi(HeldSend $row): void
    {
        $c = Conversation::query()->find($row->conversation_id);
        $waiting = $c !== null && $c->ai_mode !== 'off' ? RunConversationAgent::waiting($c) : null;
        if ($c !== null && $waiting !== null && DB::table('ai_agent_turns')->where('workspace_id', $c->workspace_id)->where('conversation_id', $c->id)
            ->where('inbound_message_id', $waiting->id)->where('handoff_reason', TeamStepsIn::REASON)->exists()) {
            RunConversationAgent::dispatch($c->workspace_id, $c->id, $waiting->id)->afterCommit();
        }
    }

    /** Sus archivos vuelven a quedar listos para adjuntar, una hora más. */
    private static function restoreFiles(HeldSend $row): void
    {
        foreach ($row->items ?? [] as $item) {
            foreach (self::uploads($item) as $one) {
                InboxMedia::restore($row->workspace_id, $row->conversation_id, $one);
            }
        }
    }

    /**
     * @param  array<array-key, mixed>  $items
     * @return list<string>
     */
    private static function paths(array $items): array
    {
        return array_values(array_filter(array_column(array_merge(...array_values(array_map(fn ($item): array => is_array($item) ? self::uploads($item) : [], $items))), 'path'), 'is_string'));
    }

    /**
     * Los archivos de una parte: el de siempre y, en un correo, los demás.
     *
     * @param  array<array-key, mixed>  $item
     * @return list<array<string, mixed>>
     */
    private static function uploads(array $item): array
    {
        return array_values(array_filter([$item['upload'] ?? null, ...(is_array($item['uploads'] ?? null) ? $item['uploads'] : [])], 'is_array'));
    }

    /** @param list<string> $paths */
    private static function deleteFiles(string $workspaceId, array $paths): void
    {
        $paths = array_values(array_filter($paths, fn (string $p): bool => str_starts_with($p, 'inbox/'.$workspaceId.'/out/')));
        if ($paths !== []) {
            $used = MessageAttachment::withoutWorkspaceScope()->where('workspace_id', $workspaceId)->whereIn('disk_path', $paths)->pluck('disk_path')->all();
            Storage::disk(InboxMedia::DISK)->delete(array_values(array_diff($paths, $used)));
        }
    }

    /** La hora con milisegundos: las consultas solo mandan segundos. */
    private static function stamp(CarbonInterface $at): string
    {
        return $at->format('Y-m-d H:i:s.v');
    }
}
