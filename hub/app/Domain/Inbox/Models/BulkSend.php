<?php

declare(strict_types=1);

namespace App\Domain\Inbox\Models;

use App\Domain\Messaging\Models\Message;
use App\Support\Ids\HasPrefixedUlid;
use App\Support\Tenancy\BelongsToWorkspace;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Model;

/**
 * Una respuesta rápida enviada a varios chats (0.88.0, `Actions\SendToChats`): quién la mandó, cómo era en ese momento y en qué va cada
 * chat. Sin textos ni datos de los clientes: solo los identificadores de sus chats y mensajes. Se borra a los 30 días.
 *
 * @phpstan-type Item array{state: string, account?: string|null, reason?: string, detail?: string, message?: string, seen?: string|null, attempts?: int, to?: string, queued?: bool, missing?: list<string>}
 *
 * @property string $id
 * @property string $workspace_id
 * @property string $user_id quién la mandó: solo esa persona la ve y la para
 * @property string|null $quick_reply_id null si se escribió en el momento para los que escriben por lo mismo (0.93.0)
 * @property string|null $request_key la clave del panel: dos toques son un solo envío
 * @property array{title: string, body: string, attachment: array<string, mixed>|null, location: array<string, mixed>|null, steps: list<array<string, mixed>>|null, incident?: string|null} $reply como se mostró antes de enviar
 * @property string $status running | done | stopped
 * @property array<string, Item> $items por chat (`conversations.id`), en el orden en que salen
 * @property int $total
 * @property CarbonImmutable|null $next_at cuándo tenía que seguir: si pasó, `igr:inbox:later` lo retoma; null al terminar
 * @property CarbonImmutable|null $finished_at
 * @property CarbonImmutable|null $created_at
 * @property CarbonImmutable|null $updated_at
 */
class BulkSend extends Model
{
    use BelongsToWorkspace, HasPrefixedUlid;

    public const ID_PREFIX = 'ibs';

    public const RUNNING = 'running';

    public const DONE = 'done';

    public const STOPPED = 'stopped';

    /** Le toca, está saliendo, ya salió o se quedó como estaba (`reason`). */
    public const WAITING = 'waiting';

    public const SENDING = 'sending';

    public const SENT = 'sent';

    public const SKIPPED = 'skipped';

    protected $table = 'inbox_bulk_sends';

    protected $fillable = ['workspace_id', 'user_id', 'quick_reply_id', 'request_key', 'reply', 'status', 'items', 'total', 'next_at', 'finished_at'];

    protected function casts(): array
    {
        return ['reply' => 'array', 'items' => 'array', 'total' => 'integer', 'next_at' => 'immutable_datetime', 'finished_at' => 'immutable_datetime',
            'created_at' => 'immutable_datetime', 'updated_at' => 'immutable_datetime'];
    }

    /** El envío al que pertenece un mensaje de un chat, o null: sus fallas se avisan una sola vez (`Undelivered`). */
    public static function ofMessage(Message $message): ?self
    {
        return preg_match('/^inbox:[0-9A-Z]{26}:bulk-([0-9A-Z]{26})/', (string) $message->idempotency_key, $m) === 1 ? self::query()->find($m[1]) : null;
    }

    /** La respuesta como era al mandarla, para armar el mensaje de cada chat. */
    public function quickReply(): QuickReply
    {
        $reply = (new QuickReply)->forceFill(['workspace_id' => $this->workspace_id] + array_diff_key($this->reply, ['incident' => 1]));
        $reply->incident = $this->reply['incident'] ?? null;

        return $reply;
    }

    /**
     * Los chats de un número (o de todos) que van en ese estado, en orden.
     *
     * @return list<string>
     */
    public function in(string $state, ?string $account = null): array
    {
        return array_values(array_map('strval', array_keys(array_filter($this->items,
            fn (array $i): bool => $i['state'] === $state && ($account === null || ($i['account'] ?? null) === $account)))));
    }

    /** @param  array<string, mixed>  $change  lo que cambia de ese chat; un valor null se quita */
    public function mark(string $chat, array $change): void
    {
        /** @var Item $item */
        $item = array_filter([...$this->items[$chat] ?? [], ...$change], fn (mixed $v): bool => $v !== null);
        $this->items = [...$this->items, $chat => $item];
    }
}
