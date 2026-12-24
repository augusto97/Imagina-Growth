<?php

declare(strict_types=1);

namespace App\Domain\Intelligence\Ai\Agent\Support;

use App\Domain\Inbox\Premium\InboxAccess;
use App\Domain\Inbox\Queries\InboxQuery;
use App\Domain\Intelligence\Ai\Agent\Models\AgentTurn;
use App\Domain\Messaging\Models\Conversation;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;

/**
 * La puerta de una respuesta de la IA (0.42.0; una sola pieza desde la 0.87.0, que la usan la revisión, «Entrenar» y el chat): con
 * `ws.viewAllContacts`, cualquiera del espacio de trabajo; si no, las de los chats que esa persona ve en la bandeja
 * (`InboxQuery::visible`) y las pruebas del agente sin chat. Lo demás es 404. Quien llama ya revisó `ws.useInbox`.
 */
final class VisibleTurns
{
    public function __construct(private readonly InboxQuery $inbox) {}

    public function find(Request $request, string $publicId): AgentTurn
    {
        $turn = AgentTurn::findByPublicId($publicId) ?? abort(404);
        if (! InboxAccess::seesAll()) {
            $visible = $turn->conversation_id === null ? (bool) $turn->is_test : $this->chats($request)->whereKey($turn->conversation_id)->exists();
            abort_unless($visible, 404);
        }

        return $turn;
    }

    /**
     * Los chats que esta persona ve en la bandeja (sin `ws.viewAllContacts`), como subconsulta de IDs.
     *
     * @return Builder<Conversation>
     */
    public function chats(Request $request): Builder
    {
        return $this->inbox->visible(Conversation::query()->select('id'), InboxAccess::userId($request), false);
    }
}
