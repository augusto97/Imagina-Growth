<?php

declare(strict_types=1);

namespace App\Domain\Inbox\Http;

use App\Domain\Inbox\Actions\AskIdentity;
use App\Domain\Inbox\Premium\InboxAccess;
use App\Domain\Messaging\Models\ChannelAccount;
use App\Support\Tenancy\CurrentWorkspace;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use InvalidArgumentException;

/** «Comprobar quién es» en un chat de la web (0.90.0). El chat pasa por la puerta de siempre (`InboxAccess`: lo que no se ve es 404). */
final class ChatIdentityController
{
    public function __construct(private readonly CurrentWorkspace $current, private readonly InboxAccess $access) {}

    /** POST inbox/conversations/{id}/identity {client_id?} */
    public function store(Request $request, string $conversation, AskIdentity $ask): JsonResponse
    {
        $chat = $this->access->find($request, $conversation);
        $data = $request->validate(['client_id' => ['nullable', 'string', 'max:64']]);
        $workspace = $this->current->get();
        $reason = AskIdentity::blocked($workspace, $chat, ChannelAccount::query()->find($chat->channel_account_id));
        if ($reason !== null) {
            return response()->json(['error' => $reason, 'message' => AskIdentity::because($reason)], 422);
        }
        try {
            $ask->handle($workspace, $chat, InboxAccess::userId($request), (string) ($data['client_id'] ?? Str::uuid()));
        } catch (InvalidArgumentException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }

        return response()->json(['ok' => true], 201);
    }
}
