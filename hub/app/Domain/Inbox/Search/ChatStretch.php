<?php

declare(strict_types=1);

namespace App\Domain\Inbox\Search;

use App\Domain\Inbox\Models\ConversationNote;
use App\Domain\Inbox\Queries\InboxQuery;
use App\Domain\Inbox\Support\InboxCursor;
use App\Domain\Messaging\Models\Conversation;
use App\Domain\Messaging\Models\Message;
use App\Support\Ids\PrefixedId;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;

/**
 * Ir de una vez a un mensaje viejo (0.88.0, docs/diseno/equipo-en-orden.md §8.3), al que se llega buscando o tocando una cita: lo de
 * alrededor, sin cargar todo lo que hay en medio. Si está cerca de lo que ya se ve, trae también lo que falta para que quede unido
 * (`joined`); si está lejos, unos cuantos antes y después, y desde dónde seguir hacia lo más nuevo (`next_after`).
 *
 * @phpstan-type Cursor array{at: CarbonImmutable|null, id: string|null}
 * @phpstan-type Stretch array{messages: list<array<string, mixed>>, notes: list<array<string, mixed>>, events: list<array<string, mixed>>, has_more: bool, next_before: string|null, joined: bool, next_after: string|null}
 */
final class ChatStretch
{
    /** Cuántos se ven antes y después del que se buscaba. */
    public const SIDE = 25;

    /** Hasta cuántos se traen de una vez para que quede unido a lo que ya se ve. */
    public const JOIN = 150;

    /** Cuántos trae seguir hacia lo más nuevo. */
    public const PAGE = 50;

    /** Después de cualquier mensaje del mismo segundo: una nota no tiene lugar entre ellos. */
    private const LAST_ID = 'ZZZZZZZZZZZZZZZZZZZZZZZZZZ';

    public function __construct(private readonly InboxQuery $inbox) {}

    /**
     * Alrededor de un mensaje (`msg_…`) o de una nota (`cnn_…`) de ese chat.
     *
     * @param  Cursor|null  $before  el más viejo que ya se ve
     * @return Stretch|null null: ya no está
     */
    public function around(Conversation $c, string $item, ?array $before): ?array
    {
        $place = self::place($c, $item);
        if ($place === null) {
            return null;
        }
        [$at, $id] = $place;
        $older = Message::query()->where('conversation_id', $c->id)
            ->where(fn (Builder $q) => $q->where('created_at', '<', $at)->orWhere(fn (Builder $q) => $q->where('created_at', $at)->where('id', '<=', $id)))
            ->orderByDesc('created_at')->orderByDesc('id')->limit(self::SIDE + 2)->get();
        $more = $older->count() > self::SIDE + 1;
        [$newer, $joined] = self::newer($c, $at, $id, $before, self::JOIN, self::SIDE);

        return $this->present($c, $older->take(self::SIDE + 1)->reverse()->values()->concat($newer), $more, null, $joined, $before);
    }

    /**
     * Lo que sigue hacia lo más nuevo, hasta lo que ya se ve.
     *
     * @param  Cursor  $after  el `next_after` del tramo
     * @param  Cursor|null  $before
     * @return Stretch
     */
    public function after(Conversation $c, array $after, ?array $before): array
    {
        $at = $after['at'] ?? CarbonImmutable::now();
        [$newer, $joined] = self::newer($c, $at, $after['id'] ?? self::LAST_ID, $before, self::PAGE, self::PAGE);

        return $this->present($c, $newer, false, $at, $joined, $before);
    }

    /** @return array{CarbonImmutable, string}|null */
    private static function place(Conversation $c, string $item): ?array
    {
        if (($id = PrefixedId::decode(Message::ID_PREFIX, $item)) !== null) {
            $at = Message::query()->where('conversation_id', $c->id)->whereKey($id)->first(['id', 'created_at'])?->created_at;

            return $at !== null ? [$at->toImmutable(), $id] : null;
        }
        $id = PrefixedId::decode(ConversationNote::ID_PREFIX, $item);
        $at = $id !== null ? ConversationNote::query()->where('conversation_id', $c->id)->whereKey($id)->first(['id', 'created_at'])?->created_at : null;

        return $at !== null ? [$at->toImmutable(), self::LAST_ID] : null;
    }

    /**
     * Los más nuevos que ese, en orden, hasta lo que ya se ve. Si son más de `$join`, solo los primeros `$take`.
     *
     * @param  Cursor|null  $before
     * @return array{Collection<int, Message>, bool}
     */
    private static function newer(Conversation $c, CarbonImmutable $at, string $id, ?array $before, int $join, int $take): array
    {
        $query = Message::query()->where('conversation_id', $c->id)
            ->where(fn (Builder $q) => $q->where('created_at', '>', $at)->orWhere(fn (Builder $q) => $q->where('created_at', $at)->where('id', '>', $id)));
        if ($before !== null) {
            InboxCursor::after($query, $before, 'created_at');
        }
        $rows = $query->orderBy('created_at')->orderBy('id')->limit($join + 1)->get();
        $joined = $rows->count() <= $join;

        return [$joined ? $rows : $rows->take($take), $joined];
    }

    /**
     * @param  Collection<int, Message>  $messages
     * @param  Cursor|null  $before
     * @return Stretch
     */
    private function present(Conversation $c, Collection $messages, bool $more, ?CarbonImmutable $from, bool $joined, ?array $before): array
    {
        $first = $messages->first();
        $last = $messages->last();
        // Las notas y lo que pasó en ese rato: desde el primero (o desde siempre, si no hay nada más viejo) hasta donde empieza lo que sigue.
        $from ??= $more ? $first?->created_at : null;
        $to = $joined ? ($before['at'] ?? null) : $last?->created_at;

        return $this->inbox->stretch($c, $messages, $from, $to) + [
            'has_more' => $more, 'next_before' => $more && $first !== null ? InboxCursor::encode($first->created_at, $first->publicId()) : null,
            'joined' => $joined, 'next_after' => ! $joined && $last !== null ? InboxCursor::encode($last->created_at, $last->publicId()) : null,
        ];
    }
}
