<?php

declare(strict_types=1);

namespace App\Domain\Boards\Actions;

use App\Domain\Boards\Models\ContactBoard;
use App\Domain\Boards\Models\ContactBoardCard;
use App\Domain\Boards\Queries\BoardView;
use App\Domain\Inbox\Models\ConversationEvent;
use App\Domain\Inbox\Realtime\InboxUpdated;
use App\Domain\Messaging\Models\Conversation;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Poner a una persona en una columna de un tablero (0.43.0): la agrega si no estaba y la mueve si ya estaba (una vez por
 * tablero). `index` es su lugar en la columna de destino (0 = arriba; null = arriba también: lo último que se movió se ve
 * primero). Se cuenta sobre las tarjetas que ve quien la mueve (0.81.0): quien solo ve algunas la suelta entre esas, y queda
 * junto a ellas en el orden de todas. Las posiciones van con huecos de `STEP`; si no queda hueco entre dos tarjetas, la columna se renumera.
 * Desde el chat queda en la historia del chat (`board {board, column}` o `{board, removed}`).
 */
final class PlaceCard
{
    public const STEP = 1024;

    public function handle(ContactBoard $board, string $contactId, string $column, ?int $index, string $userId, ?Conversation $from = null): ContactBoardCard
    {
        if ($board->column($column) === null) {
            throw ValidationException::withMessages(['column' => __('Esa columna ya no está en el tablero.')]);
        }

        return DB::transaction(function () use ($board, $contactId, $column, $index, $userId, $from): ContactBoardCard {
            ContactBoard::query()->lockForUpdate()->findOrFail($board->id);
            $card = ContactBoardCard::query()->where('board_id', $board->id)->where('contact_id', $contactId)->first();
            if ($card === null && ContactBoardCard::query()->where('board_id', $board->id)->count() >= ContactBoardCard::MAX_PER_BOARD) {
                throw ValidationException::withMessages(['column' => __('Este tablero llegó al tope de :max personas. Saca a quienes ya no sigues.', ['max' => ContactBoardCard::MAX_PER_BOARD])]);
            }
            $changed = $card === null || $card->column_key !== $column;
            $position = $this->positionAt($board->id, $column, $index, $card?->id);
            if ($card === null) {
                $card = ContactBoardCard::query()->create([
                    'workspace_id' => $board->workspace_id, 'board_id' => $board->id, 'contact_id' => $contactId, 'column_key' => $column,
                    'position' => $position, 'added_by' => $userId, 'moved_by' => $userId, 'moved_at' => now(),
                ]);
            } else {
                $card->forceFill(['column_key' => $column, 'position' => $position] + ($changed ? ['moved_by' => $userId, 'moved_at' => now()] : []))->save();
            }
            if ($from !== null && $changed) {
                ConversationEvent::record($from->workspace_id, $from->id, 'board', $userId,
                    ['board' => $board->name, 'column' => (string) ($board->column($column)['label'] ?? '')]);
                event(new InboxUpdated($from->workspace_id, $from->publicId(), 'board', $from->assignee_id));
            }

            return $card;
        });
    }

    public function remove(ContactBoard $board, ContactBoardCard $card, string $userId, ?Conversation $from = null): void
    {
        $card->delete();
        if ($from !== null) {
            ConversationEvent::record($from->workspace_id, $from->id, 'board', $userId, ['board' => $board->name, 'removed' => true]);
            event(new InboxUpdated($from->workspace_id, $from->publicId(), 'board', $from->assignee_id));
        }
    }

    /** El valor de `position` para quedar en el lugar `index` de la columna (sin contar la tarjeta que se mueve). */
    private function positionAt(string $boardId, string $column, ?int $index, ?string $except): int
    {
        $list = $this->positions($boardId, $column, $except);
        $n = count($list);
        $index = $index !== null && $n > 0 ? $this->realIndex($boardId, $column, $index, $except) : $index;
        if ($n === 0) {
            return 0;
        }
        if ($index === null || $index <= 0) {
            return $list[0] - self::STEP;
        }
        if ($index >= $n) {
            return $list[$n - 1] + self::STEP;
        }
        if ($list[$index] - $list[$index - 1] < 2) {
            // Sin hueco: la columna se renumera de STEP en STEP, en su orden.
            $ids = ContactBoardCard::query()->where('board_id', $boardId)->where('column_key', $column)
                ->when($except !== null, fn ($q) => $q->whereKeyNot($except))->orderBy('position')->orderBy('id')->pluck('id')->all();
            foreach ($ids as $i => $id) {
                ContactBoardCard::query()->whereKey($id)->update(['position' => ($i + 1) * self::STEP]);
            }
            $list = $this->positions($boardId, $column, $except);
        }

        return intdiv($list[$index - 1] + $list[$index], 2);
    }

    /**
     * El lugar entre todas las tarjetas de la columna, a partir del lugar entre las que ve quien la mueve: antes de la que
     * queda debajo o, al final, después de la última que ve.
     */
    private function realIndex(string $boardId, string $column, int $index, ?string $except): int
    {
        $cards = fn () => ContactBoardCard::query()->where('board_id', $boardId)->where('column_key', $column)
            ->when($except !== null, fn ($q) => $q->whereKeyNot($except))->orderBy('position')->orderBy('id');
        $seen = array_values(BoardView::visibleCards($cards())->pluck('id')->all());
        if ($seen === []) {
            return $index;
        }
        $at = array_search($seen[min($index, count($seen) - 1)], array_values($cards()->pluck('id')->all()), true);

        return $at === false ? $index : $at + ($index >= count($seen) ? 1 : 0);
    }

    /** @return list<int> */
    private function positions(string $boardId, string $column, ?string $except): array
    {
        return array_values(array_map('intval', ContactBoardCard::query()->where('board_id', $boardId)->where('column_key', $column)
            ->when($except !== null, fn ($q) => $q->whereKeyNot($except))->orderBy('position')->orderBy('id')->pluck('position')->all()));
    }
}
