<?php

declare(strict_types=1);

namespace App\Domain\Inbox\Http;

use App\Domain\Inbox\Media\InboxMedia;
use App\Domain\Inbox\Models\MessageAttachment;
use App\Domain\Inbox\Queries\InboxQuery;
use App\Domain\Inbox\Understanding\Actions\RetryMediaUnderstanding;
use App\Domain\Messaging\Models\Conversation;
use App\Domain\Messaging\Models\Message;
use App\Support\Ids\PrefixedId;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Storage;
use InvalidArgumentException;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Archivos de la bandeja (0.9.0) dentro de /api/w/{workspace}, con los mismos permisos que el chat (`useInbox`; el rol
 * agente solo los de sus conversaciones):
 *
 * - `POST inbox/conversations/{id}/attachments`: sube una imagen, un PDF, un video o un audio para enviarlo (queda una
 *   hora a la espera; se envía con `type = media` y su `upload_id`). `voice=1`: una nota de voz grabada en la bandeja
 *   (0.37.0, `InboxMedia::upload`).
 * - `GET inbox/attachments/{id}`: el archivo de un mensaje (lo que mandó el cliente o el equipo), para verlo en el chat.
 */
final class InboxMediaController
{
    public function __construct(private readonly InboxQuery $query) {}

    public function upload(Request $request, string $conversation): JsonResponse
    {
        $c = $this->conversation($request, $conversation);
        $request->validate(['file' => ['required', 'file', 'max:'.(InboxMedia::MAX_BYTES / 1024)]]);
        try {
            $upload = InboxMedia::upload($c->workspace_id, $c->id, $request->file('file'), $request->boolean('voice'));
        } catch (InvalidArgumentException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }

        return response()->json($upload, 201);
    }

    public function show(Request $request, string $attachment): StreamedResponse
    {
        Gate::authorize('ws.useInbox');
        $id = PrefixedId::decode(MessageAttachment::ID_PREFIX, $attachment);
        $row = $id !== null ? MessageAttachment::query()->find($id) : null;
        $conversationId = $row !== null ? Message::query()->whereKey($row->message_id)->value('conversation_id') : null;
        $visible = $conversationId !== null && $this->query->visible(Conversation::query(), $this->userId($request), Gate::allows('ws.viewAllContacts'))
            ->whereKey($conversationId)->exists();
        $path = $row?->getAttribute('disk_path');
        abort_if(! $visible || ! is_string($path) || ! Storage::disk(InboxMedia::DISK)->exists($path), 404);
        $name = 'archivo-'.strtolower(substr((string) $row->id, -8)).InboxMedia::extension($row->mime);
        $inline = $request->boolean('download') ? 'attachment' : 'inline';

        return Storage::disk(InboxMedia::DISK)->response($path, $name, [
            'Content-Type' => InboxMedia::bare($row->mime) ?: 'application/octet-stream',
            'Cache-Control' => 'private, max-age=86400',
            'X-Content-Type-Options' => 'nosniff',
            'Content-Security-Policy' => "default-src 'none'; img-src 'self'; media-src 'self'; style-src 'unsafe-inline'",
        ], $inline);
    }

    /**
     * POST inbox/attachments/{id}/understand: «Transcribir» o «Volver a mirar» lo que mandó el cliente (0.16.0), con los
     * permisos del chat.
     */
    public function understand(Request $request, string $attachment, RetryMediaUnderstanding $retry): JsonResponse
    {
        Gate::authorize('ws.useInbox');
        $id = PrefixedId::decode(MessageAttachment::ID_PREFIX, $attachment);
        $row = $id !== null ? MessageAttachment::query()->find($id) : null;
        $conversationId = $row !== null ? Message::query()->whereKey($row->message_id)->value('conversation_id') : null;
        $visible = $conversationId !== null && $this->query->visible(Conversation::query(), $this->userId($request), Gate::allows('ws.viewAllContacts'))
            ->whereKey($conversationId)->exists();
        abort_if(! $visible || $row === null, 404);
        try {
            $key = $retry->handle($row);
        } catch (InvalidArgumentException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }

        return response()->json(['ok' => true, 'key' => $key], 202);
    }

    private function conversation(Request $request, string $publicId): Conversation
    {
        Gate::authorize('ws.useInbox');
        $id = PrefixedId::decode(Conversation::ID_PREFIX, $publicId);
        $c = $id !== null ? $this->query->visible(Conversation::query(), $this->userId($request), Gate::allows('ws.viewAllContacts'))->find($id) : null;
        abort_if($c === null, 404);

        return $c;
    }

    private function userId(Request $request): string
    {
        return (string) $request->user()?->getAuthIdentifier();
    }
}
