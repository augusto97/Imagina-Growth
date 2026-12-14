<?php

declare(strict_types=1);

namespace App\Domain\Messaging\Comments;

use App\Domain\Inbox\Models\ConversationEvent;
use App\Domain\Inbox\Realtime\InboxUpdated;
use App\Domain\Messaging\Channels\DriverRegistry;
use App\Domain\Messaging\Channels\Drivers\MetaSocialDriver;
use App\Domain\Messaging\Enums\MessageKind;
use App\Domain\Messaging\Inbound\InboundHandler;
use App\Domain\Messaging\Models\ChannelAccount;
use App\Domain\Messaging\Models\Conversation;
use App\Domain\Messaging\Models\Message;
use App\Domain\Workspaces\Models\Workspace;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * El mensaje privado a quien comentó una palabra de las reglas (0.32.0, C12), dentro del contexto del espacio de trabajo
 * (`ReplyToCommentJob`). No pasa por el despachador: el destinatario es el comentario, no un contacto, Meta no abre una
 * ventana de 24 h para esto (deja una respuesta por comentario y hasta 7 días después) y nunca es marketing: responde lo
 * que la persona pidió en público. Al salir:
 *
 * - el contacto se busca o se crea con el PSID o IGSID que devuelve Meta (`InboundHandler::socialContact`);
 * - la conversación queda abierta en la bandeja con el mensaje (`source_type = comment_reply`, servicio, clave
 *   `comment:{id}`) y el evento `comment_reply` (la palabra y la red), así cuando la persona responda por privado la
 *   atiende el agente con ese contexto;
 * - una falla de Meta que no se reintenta queda en `config.comment_replies.last_error` (la ve el dueño en la regla) y en
 *   el log `igr.messaging.comment_reply_failed` con el código, nunca con el texto ni el token.
 *
 * Una sola vez por comentario (la clave en la caché y en `messages`) y un mensaje por persona y publicación cada
 * `CommentReplies::PER_PERSON_HOURS`.
 */
final class ReplyToComment
{
    public const SOURCE = 'comment_reply';

    public function __construct(private readonly DriverRegistry $drivers, private readonly InboundHandler $inbound) {}

    /** @return 'sent'|'duplicate'|'repeat'|'stale'|'inactive'|'failed'|'retry' */
    public function handle(ChannelAccount $account, string $commentId, string $postId, string $fromId, string $keyword, string $text, ?CarbonImmutable $at = null): string
    {
        $driver = in_array($account->provider, CommentReplies::PROVIDERS, true) ? $this->drivers->for($account->provider) : null;
        if (! $driver instanceof MetaSocialDriver || ! $account->isActive() || ! CommentReplies::of($account)['enabled']) {
            return 'inactive';
        }
        if ($at !== null && $at->lt(now()->subDays(CommentReplies::REPLY_DAYS))) {
            return 'stale';
        }
        $key = 'comment:'.$commentId;
        if (Message::query()->where('idempotency_key', $key)->exists()) {
            return 'duplicate';
        }
        $once = "ws:{$account->workspace_id}:cmtreply:{$commentId}";
        $person = "ws:{$account->workspace_id}:cmtperson:{$account->id}:{$fromId}:".sha1($postId);
        if (! Cache::add($once, 1, now()->addDays(CommentReplies::REPLY_DAYS + 1))) {
            return 'duplicate';
        }
        if (! Cache::add($person, 1, now()->addHours(CommentReplies::PER_PERSON_HOURS))) {
            return 'repeat';
        }

        ['result' => $result, 'recipient' => $recipient] = $driver->privateReply($account, $commentId, $text);
        if (! $result->ok) {
            if ($result->retryable) {
                Cache::forget($once);
                Cache::forget($person);

                return 'retry';
            }
            Log::warning('igr.messaging.comment_reply_failed', ['provider' => $account->provider, 'account' => $account->id, 'code' => $result->errorCode]);
            $this->remember($account, ['code' => (string) $result->errorCode, 'message' => mb_substr((string) $result->error, 0, 300), 'at' => now()->toIso8601String()]);

            return 'failed';
        }
        $this->remember($account, null);
        $workspace = Workspace::query()->findOrFail($account->workspace_id);
        $contact = $this->inbound->socialContact($workspace, $account, $recipient ?? $fromId);
        if ($contact === null) {
            return 'sent';
        }
        $conversation = DB::transaction(function () use ($account, $contact, $result, $key, $text, $commentId, $postId, $keyword): Conversation {
            $conversation = Conversation::query()->firstOrNew(['channel_account_id' => $account->id, 'contact_id' => $contact->id]);
            // `last_message_at` ordena la bandeja: sin él, el chat que nace del comentario queda al final de la lista (0.44.1).
            $conversation->fill(['workspace_id' => $account->workspace_id, 'status' => 'open', 'last_outbound_at' => now(), 'last_message_at' => now()])->save();
            Message::query()->create([
                'workspace_id' => $account->workspace_id, 'contact_id' => $contact->id, 'channel_account_id' => $account->id,
                'channel' => $account->channel, 'provider' => $account->provider, 'provider_message_id' => $result->providerMessageId,
                'direction' => 'out', 'kind' => MessageKind::Service, 'source_type' => self::SOURCE, 'idempotency_key' => $key,
                'status' => 'sent', 'queued_at' => now(), 'sent_at' => now(), 'conversation_id' => $conversation->id,
                'payload' => ['type' => 'text', 'text' => $text, 'comment' => ['id' => $commentId, 'post_id' => $postId, 'keyword' => $keyword]],
            ]);
            ConversationEvent::record($account->workspace_id, $conversation->id, 'comment_reply', 'contact', [
                'keyword' => mb_substr($keyword, 0, CommentReplies::KEYWORD_MAX), 'network' => $account->provider === 'meta_instagram' ? 'instagram' : 'facebook',
            ]);

            return $conversation;
        });
        event(new InboxUpdated($account->workspace_id, $conversation->publicId(), 'message', $conversation->assignee_id));

        return 'sent';
    }

    /** @param array{code: string, message: string, at: string}|null $error */
    private function remember(ChannelAccount $account, ?array $error): void
    {
        $current = is_array($account->config['comment_replies'] ?? null) ? $account->config['comment_replies'] : [];
        if ($error === null && ($current['last_error'] ?? null) === null) {
            return;
        }
        $account->mergeConfig(['comment_replies' => array_replace($current, ['last_error' => $error])]);
        $account->save();
    }
}
