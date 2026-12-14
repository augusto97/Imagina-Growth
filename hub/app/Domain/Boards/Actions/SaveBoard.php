<?php

declare(strict_types=1);

namespace App\Domain\Boards\Actions;

use App\Domain\Boards\Models\ContactBoard;
use App\Domain\Boards\Models\ContactBoardCard;
use App\Domain\Boards\Support\BoardColumns;
use App\Domain\Workspaces\Actions\RecordAuditLog;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Crear, cambiar y borrar un tablero (0.43.0). Las columnas pasan por `BoardColumns::normalize`. Al quitar una columna
 * con personas hay que decir a cuál pasan (`move_to`: clave quitada → clave que queda); sin eso, 422 con cuántas hay.
 * Borrar el tablero borra sus tarjetas (no toca a las personas). Auditoría `board.saved` y `board.deleted` con el nombre
 * y cuántas columnas, nunca personas.
 */
final class SaveBoard
{
    public function __construct(private readonly RecordAuditLog $audit) {}

    /** @param list<array<string, mixed>> $columns */
    public function create(string $workspaceId, string $userId, string $name, array $columns, bool $shared): ContactBoard
    {
        if (ContactBoard::query()->count() >= ContactBoard::MAX_PER_WORKSPACE) {
            throw ValidationException::withMessages(['name' => __('Llegaste al tope de :max tableros. Borra uno que ya no uses.', ['max' => ContactBoard::MAX_PER_WORKSPACE])]);
        }
        $board = ContactBoard::query()->create([
            'workspace_id' => $workspaceId, 'name' => self::name($name), 'columns' => BoardColumns::normalize($columns),
            'shared' => $shared, 'created_by' => $userId,
        ]);
        $this->audit->handle('board.saved', $board, ['name' => $board->name, 'columns' => count($board->columns), 'shared' => $board->shared, 'created' => true],
            $workspaceId, null, $userId);

        return $board;
    }

    /**
     * @param  list<array<string, mixed>>  $columns
     * @param  array<string, string>  $moveTo  clave quitada → clave que queda
     */
    public function update(ContactBoard $board, string $userId, string $name, array $columns, bool $shared, array $moveTo = []): ContactBoard
    {
        return DB::transaction(function () use ($board, $userId, $name, $columns, $shared, $moveTo): ContactBoard {
            $locked = ContactBoard::query()->lockForUpdate()->findOrFail($board->id);
            $next = BoardColumns::normalize($columns, $locked->columnKeys());
            $keep = array_column($next, 'key');
            $counts = ContactBoardCard::query()->where('board_id', $locked->id)->groupBy('column_key')
                ->selectRaw('column_key, COUNT(*) AS n')->pluck('n', 'column_key')->map(fn ($n) => (int) $n)->all();
            foreach ($locked->columnKeys() as $removed) {
                if (in_array($removed, $keep, true) || ($counts[$removed] ?? 0) === 0) {
                    continue;
                }
                $target = $moveTo[$removed] ?? null;
                if (! is_string($target) || ! in_array($target, $keep, true)) {
                    $label = (string) ($locked->column($removed)['label'] ?? $removed);
                    throw ValidationException::withMessages(['move_to' => trans_choice(
                        '{1} Hay una persona en «:column». Elige a qué columna pasa antes de quitarla.|[2,*] Hay :count personas en «:column». Elige a qué columna pasan antes de quitarla.',
                        $counts[$removed], ['column' => $label, 'count' => $counts[$removed]],
                    )]);
                }
                // Al final de la columna que queda, en el orden en que estaban.
                $base = (int) (ContactBoardCard::query()->where('board_id', $locked->id)->where('column_key', $target)->max('position') ?? 0);
                $ids = ContactBoardCard::query()->where('board_id', $locked->id)->where('column_key', $removed)->orderBy('position')->orderBy('id')->pluck('id')->all();
                foreach ($ids as $i => $id) {
                    ContactBoardCard::query()->whereKey($id)->update(['column_key' => $target, 'position' => $base + ($i + 1) * PlaceCard::STEP]);
                }
            }
            $locked->forceFill(['name' => self::name($name), 'columns' => $next, 'shared' => $shared])->save();
            $this->audit->handle('board.saved', $locked, ['name' => $locked->name, 'columns' => count($next), 'shared' => $locked->shared],
                $locked->workspace_id, null, $userId);

            return $locked;
        });
    }

    public function delete(ContactBoard $board, string $userId): void
    {
        DB::transaction(function () use ($board): void {
            ContactBoardCard::query()->where('board_id', $board->id)->delete();
            $board->delete();
        });
        $this->audit->handle('board.deleted', $board, ['name' => $board->name], $board->workspace_id, null, $userId);
    }

    private static function name(string $name): string
    {
        $clean = trim(preg_replace('/\s+/u', ' ', $name) ?? '');
        if ($clean === '') {
            throw ValidationException::withMessages(['name' => __('Ponle nombre al tablero.')]);
        }

        return mb_substr($clean, 0, ContactBoard::NAME_MAX);
    }
}
