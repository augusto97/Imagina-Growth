<?php

declare(strict_types=1);

namespace App\Domain\Messaging\Inbound;

use App\Domain\Inbox\Jobs\StoreInboundMedia;
use App\Domain\Inbox\Models\MessageAttachment;
use App\Domain\Messaging\Models\ChannelAccount;
use App\Domain\Messaging\Models\Conversation;
use App\Domain\Messaging\Models\Message;
use App\Domain\Workspaces\Models\Workspace;
use App\Support\Console\KeepGoing;
use App\Support\Tenancy\CurrentWorkspace;
use App\Support\Tenancy\RedisKey;
use Carbon\CarbonInterface;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

/**
 * Los mensajes que se guardaron y se cortaron antes de quedar en la bandeja (0.84.0, auditoría C2): el equipo no los veía, la IA
 * no los respondía y, si el proveedor no volvía a mandarlos, nadie se enteraba.
 *
 * - `finish` (cada 5 minutos, `igr:inbox:finish-inbound`): los que siguen `InboundHandler::RECEIVING`. Si son de hace poco, hace
 *   todos los pasos, con la IA y los avisos. Si llevan más de `LATE_MINUTES` o fallan cada vez, solo los deja a la vista:
 *   contestar de madrugada lo de ayer confunde, y repetir un paso que falla manda el mismo aviso muchas veces.
 * - `uncounted` (cada hora, `igr:messages:recover-inbound`): los que quedaron así antes de la 0.84.0, cuando no se marcaban: el
 *   chat tiene un mensaje más nuevo que su última actividad. La primera vez revisa todo el negocio; después, los últimos días.
 *
 * Se puede repetir: lo que ya cuenta en su chat no se toca.
 */
final class UnfinishedInbound
{
    /** Lo de hace un momento puede estar entrando todavía. */
    public const AFTER_MINUTES = 3;

    public const LATE_MINUTES = 60;

    public const RECENT_DAYS = 3;

    /** Las veces que se intenta con todos los pasos. */
    private const FULL_TRIES = 2;

    private const BATCH = 500;

    private const FILES = ['image', 'audio', 'video', 'document', 'sticker'];

    public function __construct(private readonly CurrentWorkspace $current, private readonly InboundHandler $inbound) {}

    /** Los de todos los negocios, por el índice (`status`, `updated_at`). Devuelve cuántos terminó. */
    public function finish(): int
    {
        $rows = Message::withoutWorkspaceScope()->where('status', InboundHandler::RECEIVING)->where('updated_at', '<=', now()->subMinutes(self::AFTER_MINUTES))
            ->orderBy('updated_at')->limit(self::BATCH)->get();

        return KeepGoing::each('inbox.finish-inbound', $rows, $this->one(...), fn (Message $m): array => ['workspace' => $m->workspace_id, 'message' => $m->id]);
    }

    private function one(Message $message): void
    {
        // Al final de la fila: si falla otra vez, no frena a los demás ni se repite en la próxima vuelta.
        $row = fn () => Message::withoutWorkspaceScope()->whereKey($message->id)->where('status', InboundHandler::RECEIVING)->toBase();
        $row()->update(['updated_at' => now()]);
        $account = ChannelAccount::withoutWorkspaceScope()->where('workspace_id', $message->workspace_id)->find($message->channel_account_id);
        if ($account === null) {
            $row()->update(['status' => 'received']); // ya no hay canal: no queda nada por hacer

            return;
        }
        $key = RedisKey::for($message->workspace_id, 'inbound:finish:'.$message->id);
        Cache::add($key, 0, now()->addDay());
        $late = $message->created_at === null || $message->created_at->lessThan(now()->subMinutes(self::LATE_MINUTES));
        $this->inbound->resume($account, $message, quiet: $late || (int) Cache::increment($key) > self::FULL_TRIES);
    }

    /** Los que quedaron invisibles antes de que se marcaran. Devuelve cuántos chats aparecieron. */
    public function uncounted(Workspace $workspace): int
    {
        return $this->current->run($workspace, function () use ($workspace): int {
            $mark = RedisKey::for($workspace->id, 'inbound:uncounted');
            $all = Cache::get($mark) === null;
            $found = 0;
            $chats = Conversation::query()->where('status', '!=', 'closed')->whereNull('blocked_at')
                ->where('last_inbound_at', '<=', now()->subMinutes(self::AFTER_MINUTES + 2))
                ->when(! $all, fn ($q) => $q->where('last_inbound_at', '>=', now()->subDays(self::RECENT_DAYS)))
                ->where(fn ($q) => $q->whereNull('last_message_at')->orWhereColumn('last_message_at', '<', 'last_inbound_at'));
            foreach ($chats->lazyById(200) as $chat) {
                $unseen = self::unseen($chat);
                if (self::show($chat, $unseen)) {
                    array_map(self::attach(...), $unseen);
                    $found++;
                }
            }
            if ($all) {
                Cache::forever($mark, 1);
            }

            return $found;
        });
    }

    /**
     * Lo que escribió la persona después de la última actividad del chat. Sin lo que entró mientras estaba bloqueada, que se
     * guarda callado a propósito (`InboundHandler::storeBlocked`), ni el historial copiado al conectar.
     *
     * @return list<Message>
     */
    private static function unseen(Conversation $chat): array
    {
        $rows = Message::query()->where('conversation_id', $chat->id)->where('direction', 'in')->where('source_type', 'inbox')->where('status', 'received')
            ->when($chat->last_message_at !== null, fn ($q) => $q->where('created_at', '>', $chat->last_message_at))
            ->orderBy('created_at')->orderBy('id')->limit(200)->get(['id', 'workspace_id', 'created_at', 'payload']);

        return array_values($rows->reject(function (Message $m): bool {
            $payload = (array) $m->payload;

            return ($payload['quiet'] ?? false) === true && ($payload['no_ai'] ?? false) === true && ($payload['late'] ?? false) !== true;
        })->all());
    }

    /** El archivo del mensaje, si se cortó antes de anotarlo: se baja como los demás y se ve en el chat. */
    public static function attach(Message $message): void
    {
        $payload = (array) $message->payload;
        $media = is_array($payload['media'] ?? null) ? $payload['media'] : [];
        $kind = (string) ($payload['type'] ?? '');
        if ($media === [] || ! in_array($kind, self::FILES, true) || MessageAttachment::query()->where('message_id', $message->id)->exists()) {
            return;
        }
        $text = (string) ($payload['text'] ?? '');
        $attachment = MessageAttachment::query()->create([
            'workspace_id' => $message->workspace_id, 'message_id' => $message->id, 'kind' => $kind, 'mime' => $media['mime'] ?? null,
            'provider_media_id' => $media['id'] ?? null, 'caption' => $text !== '' ? $text : null, 'created_at' => now(),
        ]);
        StoreInboundMedia::dispatch($message->workspace_id, $attachment->id)->afterCommit();
    }

    /**
     * Deja a la vista en su chat lo que entró y el chat no supo: en su lugar de la lista y, si nadie contestó después, sin leer
     * y esperando respuesta. No avisa a nadie. Lo que ya cuenta (el chat tuvo actividad después) no se suma otra vez.
     *
     * @param  list<Message>  $messages  del más viejo al más nuevo
     */
    public static function show(Conversation $chat, array $messages): bool
    {
        return DB::transaction(function () use ($chat, $messages): bool {
            $row = Conversation::query()->lockForUpdate()->find($chat->id);
            if ($row === null || $row->isBlocked()) {
                return false;
            }
            $times = [];
            foreach ($messages as $m) {
                if ($m->created_at !== null && ($row->last_message_at === null || $row->last_message_at->lessThan($m->created_at))) {
                    $times[] = $m->created_at;
                }
            }
            if ($times === []) {
                return false;
            }
            $first = $times[0];
            $latest = $times[count($times) - 1];
            $row->forceFill(['last_message_at' => $latest]);
            $after = fn (?CarbonInterface $at): bool => $at !== null && $at->greaterThanOrEqualTo($latest);
            if ($row->status !== 'closed' && ! $after($row->last_outbound_at) && ! $after($row->resolved_at)) {
                if ($row->resolved_at !== null || $row->opened_at === null) {
                    $row->forceFill(['opened_at' => $first, 'resolved_at' => null, 'first_response_seconds' => null, 'ai_routed_at' => null]);
                }
                $row->forceFill(['unread_count' => (int) $row->unread_count + count($times), 'awaiting_since' => $row->awaiting_since ?? $first]);
            }
            $row->save();

            return true;
        }, 3);
    }
}
