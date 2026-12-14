<?php

declare(strict_types=1);

namespace App\Domain\Boards\Http;

use App\Domain\Boards\Actions\PlaceCard;
use App\Domain\Boards\Models\ContactBoardCard;
use App\Domain\Boards\Queries\BoardView;
use App\Domain\Inbox\Premium\InboxAccess;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Los tableros desde el chat (0.43.0, modulos.md M11): quien puede abrir el chat (`InboxAccess`) ve en qué columna de
 * cada tablero está la persona y la cambia con un desplegable (agregarla, moverla o sacarla). Cada cambio queda en la
 * historia del chat.
 */
final class ChatBoardController
{
    public function __construct(
        private readonly InboxAccess $access,
        private readonly BoardView $view,
        private readonly PlaceCard $place,
    ) {}

    /** GET inbox/conversations/{id}/boards */
    public function index(Request $request, string $conversation): JsonResponse
    {
        $c = $this->access->find($request, $conversation);

        return response()->json(['data' => $this->view->forContact($c->contact_id, InboxAccess::userId($request))]);
    }

    /** POST inbox/conversations/{id}/boards/{board} {column|null}: null la saca del tablero. */
    public function set(Request $request, string $conversation, string $board): JsonResponse
    {
        $c = $this->access->find($request, $conversation);
        $model = BoardController::visible($request, $board);
        $data = $request->validate(['column' => ['present', 'nullable', 'string', 'max:16']]);
        $userId = InboxAccess::userId($request);
        $column = $data['column'] ?? null;
        if ($column === null) {
            $card = ContactBoardCard::query()->where('board_id', $model->id)->where('contact_id', $c->contact_id)->first();
            if ($card !== null) {
                $this->place->remove($model, $card, $userId, $c);
            }
        } else {
            $this->place->handle($model, $c->contact_id, (string) $column, null, $userId, $c);
        }

        return response()->json(['data' => $this->view->forContact($c->contact_id, $userId)]);
    }
}
