<?php

declare(strict_types=1);

namespace App\Domain\Inbox\Http;

use App\Domain\Inbox\Erase\ErasedFile;
use App\Domain\Inbox\Premium\InboxAccess;
use App\Domain\Messaging\Channels\Drivers\MailboxDriver;
use App\Domain\Messaging\Email\Mailbox\MailOriginal;
use App\Domain\Messaging\Email\Mailbox\MailReply;
use App\Domain\Messaging\Enums\Channel;
use App\Domain\Messaging\Models\ChannelAccount;
use App\Domain\Messaging\Models\Message;
use App\Domain\Workspaces\Models\Workspace;
use App\Support\Ids\PrefixedId;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Symfony\Component\HttpFoundation\HeaderUtils;
use Symfony\Component\HttpFoundation\Response;

/**
 * «Ver el correo original» y «Descargar el correo» (0.96.0, docs/diseno/correo-que-entra.md §4), con los permisos del chat. La página va dentro de
 * la respuesta y no en una dirección propia: así nadie la puede abrir suelta en el dominio de la app.
 */
final class MailOriginalController
{
    public function __construct(private readonly InboxAccess $access) {}

    /** GET inbox/conversations/{id}/messages/{message}/original?images=1 */
    public function show(Request $request, string $conversation, string $message): JsonResponse
    {
        $view = MailOriginal::view($this->find($request, $conversation, $message), $request->boolean('images')) ?? abort(404);

        return response()->json(['data' => $view], options: JSON_UNESCAPED_UNICODE)->header('Cache-Control', 'private, no-store');
    }

    /** GET inbox/conversations/{id}/messages/{message}/original.eml */
    public function download(Request $request, string $conversation, string $message): Response
    {
        $found = $this->find($request, $conversation, $message);
        $eml = MailOriginal::eml($found) ?? abort(404);
        $name = trim((string) preg_replace(['/[^\p{L}\p{N} _-]+/u', '/\s+/u'], ' ', (string) (((array) $found->payload)['subject'] ?? '')));
        $name = ($name !== '' ? mb_substr($name, 0, 80) : 'correo').'.eml';

        return response($eml, 200, ['Content-Type' => 'message/rfc822', 'X-Content-Type-Options' => 'nosniff', 'Cache-Control' => 'private, no-store',
            'Content-Disposition' => HeaderUtils::makeDisposition('attachment', $name, Str::ascii($name))]);
    }

    /** POST inbox/conversations/{id}/mail-preview {text, reply_to?}: cómo le va a llegar lo que se está escribiendo, sin mandarlo. */
    public function preview(Request $request, string $conversation): JsonResponse
    {
        $c = $this->access->open($request, $conversation);
        $data = $request->validate(['text' => ['present', 'nullable', 'string', 'max:'.MailboxDriver::MAX_TEXT], 'reply_to' => ['nullable', 'string', 'max:40']]);
        $account = ChannelAccount::query()->find($c->channel_account_id);
        abort_if($account?->isMailbox() !== true, 404);
        $id = PrefixedId::decode(Message::ID_PREFIX, (string) ($data['reply_to'] ?? ''));

        return response()->json(['data' => MailReply::draft(Workspace::query()->findOrFail($c->workspace_id), $c, trim((string) $data['text']), InboxAccess::userId($request), $id)],
            options: JSON_UNESCAPED_UNICODE)->header('Cache-Control', 'private, no-store');
    }

    private function find(Request $request, string $conversation, string $message): Message
    {
        $c = $this->access->find($request, $conversation);
        $id = PrefixedId::decode(Message::ID_PREFIX, $message);
        $m = $id !== null ? Message::query()->where('conversation_id', $c->id)->find($id) : null;
        abort_if($m === null || $m->channel !== Channel::Email || ErasedFile::gone((array) $m->payload), 404);

        return $m;
    }
}
