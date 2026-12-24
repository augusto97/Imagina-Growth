<?php

declare(strict_types=1);

namespace App\Domain\Inbox\Http;

use App\Domain\Inbox\Actions\MentionInNote;
use App\Domain\Inbox\Premium\InboxAccess;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Los chats donde te nombraron con «@» (0.88.0, docs/diseno/equipo-en-orden.md §3). Nombrar pasa al dejar la nota
 * (`InboxController::note`) y la vista «Te nombraron» es un filtro de la lista (`view=mentioned`).
 */
final class ChatMentionController
{
    /** POST inbox/conversations/{id}/mentions/seen: la persona tiene el chat a la vista (no vale traerlo por adelantado). */
    public function seen(Request $request, string $conversation, InboxAccess $access, MentionInNote $mention): JsonResponse
    {
        $mention->seen($access->open($request, $conversation), InboxAccess::userId($request));

        return response()->json(['ok' => true]);
    }
}
