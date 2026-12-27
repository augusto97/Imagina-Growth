<?php

declare(strict_types=1);

namespace App\Domain\Inbox\Http;

use App\Domain\Inbox\Media\InboxMedia;
use App\Domain\Inbox\Models\MessageAttachment;
use App\Domain\Inbox\Support\ChatAccess;
use App\Domain\Inbox\Understanding\Actions\RetryMediaUnderstanding;
use App\Domain\Messaging\Models\ChannelAccount;
use App\Domain\Messaging\Models\Conversation;
use App\Domain\Messaging\Models\Message;
use App\Support\Ids\PrefixedId;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Storage;
use InvalidArgumentException;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Symfony\Component\HttpFoundation\Response;

/**
 * Archivos de la bandeja (0.9.0) dentro de /api/w/{workspace}, con los mismos permisos que el chat (`useInbox`; el rol
 * agente, los de los chats que puede abrir, `Support\ChatAccess`):
 *
 * - `POST inbox/conversations/{id}/attachments`: sube una imagen, un PDF, un video o un audio para enviarlo (queda una
 *   hora a la espera; se envía con `type = media` y su `upload_id`). `voice=1`: una nota de voz grabada en la bandeja
 *   (0.37.0, `InboxMedia::upload`).
 * - `GET inbox/attachments/{id}`: el archivo de un mensaje (lo que mandó el cliente o el equipo), para verlo en el chat.
 *   Un audio o un video del disco local (los archivos de la bandeja no van cifrados) sale como `BinaryFileResponse`, que
 *   responde a `Range` (206): el navegador adelanta la nota de voz o el video sin bajarlo entero; lo demás, como antes.
 *   Lo que mandó el cliente se puede borrar (0.88.0, `EraseClientFile`): el navegador pregunta cada vez si sigue ahí y quien
 *   puede verlo (`ETag`, 304 sin volver a bajarlo), en lugar de mostrar un día lo que ya se borró.
 */
final class InboxMediaController
{
    public function upload(Request $request, string $conversation): JsonResponse
    {
        $c = $this->conversation($request, $conversation);
        $request->validate(['file' => ['required', 'file', 'max:'.(InboxMedia::MAX_BYTES / 1024)]]);
        try {
            $upload = InboxMedia::upload($c->workspace_id, $c->id, $request->file('file'), $request->boolean('voice'),
                own: ChannelAccount::query()->find($c->channel_account_id)?->isMailbox() === true);
        } catch (InvalidArgumentException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }

        return response()->json($upload, 201);
    }

    public function show(Request $request, string $attachment): Response
    {
        Gate::authorize('ws.useInbox');
        $id = PrefixedId::decode(MessageAttachment::ID_PREFIX, $attachment);
        $row = $id !== null ? MessageAttachment::query()->find($id) : null;
        $message = $row !== null ? Message::query()->whereKey($row->message_id)->first(['id', 'conversation_id', 'direction']) : null;
        $conversationId = $message?->conversation_id;
        $visible = $conversationId !== null && ChatAccess::scope(Conversation::query(), $this->userId($request), Gate::allows('ws.viewAllContacts'))
            ->whereKey($conversationId)->exists();
        $path = $row?->getAttribute('disk_path');
        abort_if(! $visible || ! is_string($path) || ! Storage::disk(InboxMedia::DISK)->exists($path), 404);
        $name = self::fileName($row);
        $inline = $request->boolean('download') ? 'attachment' : 'inline';
        $type = InboxMedia::bare($row->mime) ?: 'application/octet-stream';
        $headers = [
            'Content-Type' => $type,
            'Cache-Control' => 'private, max-age=86400',
            'X-Content-Type-Options' => 'nosniff',
            'Content-Security-Policy' => "default-src 'none'; img-src 'self'; media-src 'self'; style-src 'unsafe-inline'",
        ];
        if ($message->direction === 'in') {
            $headers = ['Cache-Control' => 'private, no-cache', 'ETag' => '"'.$row->publicId().'"'] + $headers;
            if (in_array($headers['ETag'], $request->getETags(), true)) {
                return response('', 304, $headers);
            }
        }
        if (self::rangeable($type)) {
            // Sin `public` (el cuarto argumento): la respuesta sigue siendo `private`, como la de antes.
            $file = new BinaryFileResponse(Storage::disk(InboxMedia::DISK)->path($path), 200, $headers, false);
            $file->setContentDisposition($inline, $name);

            return $file;
        }

        return Storage::disk(InboxMedia::DISK)->response($path, $name, $headers, $inline);
    }

    /** Como se llama, si se sabe (0.96.0: los de un correo), sin rutas ni letras que rompan la descarga; si no, uno corto. */
    private static function fileName(MessageAttachment $file): string
    {
        $name = trim((string) preg_replace('/[\/\\\\:*?"<>|%\x00-\x1F\x7F]+/u', ' ', (string) $file->name), " .\t\n");

        return $name !== '' ? mb_substr($name, -150) : 'archivo-'.strtolower(substr((string) $file->id, -8)).InboxMedia::extension($file->mime);
    }

    /** Audio o video en el disco local: se sirve con `Range` (los de un disco remoto siguen por `Storage::response`). */
    private static function rangeable(string $type): bool
    {
        return (str_starts_with($type, 'audio/') || str_starts_with($type, 'video/'))
            && config('filesystems.disks.'.InboxMedia::DISK.'.driver') === 'local';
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
        $visible = $conversationId !== null && ChatAccess::scope(Conversation::query(), $this->userId($request), Gate::allows('ws.viewAllContacts'))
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
        $c = $id !== null ? ChatAccess::scope(Conversation::query(), $this->userId($request), Gate::allows('ws.viewAllContacts'))->find($id) : null;
        abort_if($c === null, 404);

        return $c;
    }

    private function userId(Request $request): string
    {
        return (string) $request->user()?->getAuthIdentifier();
    }
}
