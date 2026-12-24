<?php

declare(strict_types=1);

namespace App\Domain\Inbox\Http;

use App\Domain\Inbox\Models\ConversationNote;
use App\Domain\Inbox\Premium\InboxAccess;
use App\Domain\Inbox\Search\ChatSearch;
use App\Domain\Inbox\Search\ChatStretch;
use App\Domain\Inbox\Search\SearchTerm;
use App\Domain\Inbox\Support\InboxCursor;
use App\Domain\Messaging\Models\Message;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** «Buscar en este chat» (0.88.0, `ChatSearch`) y llegar de una vez al mensaje que se encontró (`ChatStretch`). Con los permisos del chat. */
final class ChatSearchController
{
    public function __construct(private readonly InboxAccess $access) {}

    /**
     * POST inbox/conversations/{id}/search {q, before?}: `{hits, until, next}`, los identificadores de lo más nuevo a lo más viejo. Por POST y
     * sin caché: lo que se busca no queda en la dirección ni en los registros.
     */
    public function search(Request $request, string $conversation, ChatSearch $search): JsonResponse
    {
        $c = $this->access->open($request, $conversation);
        $data = $request->validate(['q' => ['required', 'string', 'max:'.SearchTerm::MAX], 'before' => ['nullable', 'string', 'max:'.InboxCursor::MAX_LENGTH]]);
        $term = SearchTerm::of((string) $data['q']);

        return response()->json(['data' => $term !== null ? $search->find($c, $term, InboxCursor::decode($data['before'] ?? null, Message::ID_PREFIX))
            : ['hits' => [], 'until' => null, 'next' => null]])->header('Cache-Control', 'no-store');
    }

    /** GET inbox/conversations/{id}/stretch?item=msg_…|cnn_… o ?after=, con `before` (lo más viejo que ya se ve). */
    public function stretch(Request $request, string $conversation, ChatStretch $stretch): JsonResponse
    {
        $c = $this->access->open($request, $conversation);
        $data = $request->validate([
            'item' => ['required_without:after', 'string', 'regex:/^('.Message::ID_PREFIX.'|'.ConversationNote::ID_PREFIX.')_[0-9A-Z]{26}$/'],
            'after' => ['required_without:item', 'string', 'max:'.InboxCursor::MAX_LENGTH],
            'before' => ['nullable', 'string', 'max:'.InboxCursor::MAX_LENGTH],
        ]);
        $before = InboxCursor::decode($data['before'] ?? null, Message::ID_PREFIX);
        if (isset($data['item'])) {
            $found = $stretch->around($c, (string) $data['item'], $before);
        } else {
            $after = InboxCursor::decode((string) $data['after'], Message::ID_PREFIX);
            $found = $after !== null ? $stretch->after($c, $after, $before) : null;
        }
        abort_if($found === null, 404);

        return response()->json($found);
    }
}
