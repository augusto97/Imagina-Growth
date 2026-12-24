<?php

declare(strict_types=1);

namespace App\Domain\Inbox\Http;

use App\Domain\Inbox\Erase\EraseClientFile;
use App\Domain\Inbox\Erase\ErasedFile;
use App\Domain\Inbox\Erase\FileNotErased;
use App\Domain\Inbox\Premium\InboxAccess;
use App\Domain\Inbox\Queries\InboxQuery;
use App\Domain\Messaging\Models\Conversation;
use App\Domain\Messaging\Models\Message;
use App\Support\Ids\PrefixedId;
use App\Support\Tenancy\CurrentWorkspace;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/**
 * «Borrar este archivo» (0.88.0, `EraseClientFile`): una foto o un documento del cliente que el negocio no debe guardar. Puede hacerlo
 * quien ve el chat; si no administra la bandeja, a quienes la administran les llega un aviso.
 */
final class EraseFileController
{
    public function __construct(private readonly InboxAccess $access, private readonly EraseClientFile $erase, private readonly CurrentWorkspace $current) {}

    /** GET inbox/conversations/{id}/messages/{message}/erase: qué es y si se puede (`EraseClientFile::preview`). */
    public function show(Request $request, string $conversation, string $message): JsonResponse
    {
        [$c, $m] = $this->find($request, $conversation, $message);
        try {
            return response()->json(['data' => $this->erase->preview($this->current->get(), $c, $m)]);
        } catch (FileNotErased $e) {
            return self::refused($e);
        }
    }

    /** POST inbox/conversations/{id}/messages/{message}/erase {reason, note?, text?, reviewed?}: devuelve el mensaje como queda en el chat. */
    public function store(Request $request, string $conversation, string $message, InboxQuery $query): JsonResponse
    {
        [$c, $m] = $this->find($request, $conversation, $message);
        $data = $request->validate([
            'reason' => ['required', Rule::in(ErasedFile::REASONS)],
            'note' => ['nullable', 'string', 'max:'.ErasedFile::NOTE_MAX],
            'text' => ['sometimes', 'boolean'],
            'reviewed' => ['sometimes', 'boolean'],
        ]);
        try {
            $erased = $this->erase->handle($this->current->get(), $c, $m, InboxAccess::userId($request), $data['reason'], $data['note'] ?? null,
                (bool) ($data['text'] ?? false), (bool) ($data['reviewed'] ?? false));
        } catch (FileNotErased $e) {
            return self::refused($e);
        }

        return response()->json(['data' => $query->message($c, $erased)]);
    }

    /** @return array{Conversation, Message} */
    private function find(Request $request, string $conversation, string $message): array
    {
        $c = $this->access->find($request, $conversation);
        $id = PrefixedId::decode(Message::ID_PREFIX, $message);
        $m = $id !== null ? Message::query()->where('conversation_id', $c->id)->where('direction', 'in')->find($id) : null;
        abort_if($m === null, 404);

        return [$c, $m];
    }

    private static function refused(FileNotErased $e): JsonResponse
    {
        return response()->json(['message' => $e->getMessage(), 'code' => 'erase_'.$e->why], $e->why === 'disk' ? 503 : 409);
    }
}
