<?php

declare(strict_types=1);

namespace App\Domain\Messaging\Comments;

use App\Domain\Inbox\Models\ConversationEvent;
use App\Domain\Inbox\Realtime\InboxUpdated;
use App\Domain\Messaging\Channels\Data\SendResult;
use App\Domain\Messaging\Channels\DriverRegistry;
use App\Domain\Messaging\Channels\Drivers\MetaSocialDriver;
use App\Domain\Messaging\Comments\Models\SocialComment;
use App\Domain\Messaging\Enums\MessageKind;
use App\Domain\Messaging\Inbound\InboundHandler;
use App\Domain\Messaging\Models\ChannelAccount;
use App\Domain\Messaging\Models\Conversation;
use App\Domain\Messaging\Models\Message;
use App\Domain\Messaging\Support\OpenChat;
use App\Domain\Workspaces\Models\Workspace;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * El mensaje privado a quien comentó (0.32.0, C12; a mano desde «Comentarios» desde la 0.53.0), dentro del contexto del
 * espacio de trabajo. No pasa por el despachador: el destinatario es el comentario, no un contacto, Meta no abre una
 * ventana de 24 h para esto (deja una respuesta por comentario y hasta 7 días después) y nunca es marketing: responde lo
 * que la persona pidió en público. Al salir:
 *
 * - el contacto se busca o se crea con el PSID o IGSID que devuelve Meta (`InboundHandler::socialContact`). Si Meta
 *   no lo devuelve, no se crea ninguno (0.69.9): el ID de quien comentó es otro (en Instagram, el de la cuenta; en
 *   Facebook, uno de la app) y crearía una segunda persona que nunca recibe sus mensajes. El comentario queda atendido
 *   y el chat nace cuando la persona responda por privado;
 * - la conversación queda abierta en la bandeja con el mensaje (`source_type = comment_reply`, servicio, clave
 *   `comment:{id}`) y el evento `comment_reply` (la palabra, si la hubo, y la red), así cuando la persona responda por
 *   privado la atiende el agente con ese contexto; si lo mandó una persona, el mensaje lleva su nombre (evento `message`);
 * - el comentario de «Comentarios» (`SocialComment`) queda atendido y ligado al contacto y al chat;
 * - una falla de Meta que no se reintenta queda en `config.comment_replies.last_error` (la ve el dueño en la regla) y en
 *   el log `igr.messaging.comment_reply_failed` con el código, nunca con el texto ni el token.
 *
 * Una sola vez por comentario (la clave en la caché y en `messages`) y, por la palabra clave, un mensaje por persona y
 * publicación cada `CommentReplies::PER_PERSON_HOURS`. Si no salió (falló, o la automática ya le había escrito por otro
 * comentario), la marca se suelta (0.84.0): el equipo todavía puede escribirle.
 */
final class ReplyToComment
{
    public const SOURCE = 'comment_reply';

    /** Lo que se le da a un envío en curso antes de creer que su marca quedó suelta. */
    private const SENDING_MINUTES = 2;

    public function __construct(private readonly DriverRegistry $drivers, private readonly InboundHandler $inbound) {}

    /**
     * La respuesta automática por la palabra clave de una regla.
     *
     * @return 'sent'|'duplicate'|'repeat'|'stale'|'inactive'|'failed'|'retry'
     */
    public function handle(ChannelAccount $account, string $commentId, string $postId, string $fromId, string $keyword, string $text, ?CarbonImmutable $at = null): string
    {
        $driver = $this->driver($account);
        if ($driver === null || ! CommentReplies::of($account)['enabled']) {
            return 'inactive';
        }
        if ($at !== null && $at->lt(now()->subDays(CommentReplies::REPLY_DAYS))) {
            return 'stale';
        }
        $key = 'comment:'.$commentId;
        if (Message::query()->where('idempotency_key', $key)->exists()) {
            return 'duplicate';
        }
        $once = self::onceKey($account, $commentId);
        $person = self::personKey($account, $fromId, $postId);
        if (! Cache::add($once, now()->getTimestamp(), now()->addDays(CommentReplies::REPLY_DAYS + 1))) {
            return 'duplicate';
        }
        if (! Cache::add($person, 1, now()->addHours(CommentReplies::PER_PERSON_HOURS))) {
            Cache::forget($once);

            return 'repeat';
        }

        ['result' => $result, 'recipient' => $recipient] = $driver->privateReply($account, $commentId, $text);
        if (! $result->ok) {
            Cache::forget($once);
            Cache::forget($person);
            if ($result->retryable) {
                return 'retry';
            }
            Log::warning('igr.messaging.comment_reply_failed', ['provider' => $account->provider, 'account' => $account->id, 'code' => $result->errorCode]);
            $this->remember($account, ['code' => (string) $result->errorCode, 'message' => mb_substr((string) $result->error, 0, 300), 'at' => now()->toIso8601String()]);

            return 'failed';
        }
        $this->remember($account, null);
        $this->record($account, $result, $recipient, $commentId, $postId, $keyword, $text, null);

        return 'sent';
    }

    /**
     * «Escribirle por privado» desde «Comentarios» (0.53.0): lo escribe una persona del equipo (o lo aprueba del borrador de
     * la IA). La misma regla de Meta: una vez por comentario y hasta `CommentReplies::REPLY_DAYS`.
     *
     * @return array{status: 'sent'|'already'|'stale'|'inactive'|'failed', error?: string, conversation?: Conversation|null}
     */
    public function manual(SocialComment $comment, string $text, string $userId): array
    {
        return $this->privately($comment, $text, $userId);
    }

    /**
     * El mensaje privado que escribe la IA sola (0.65.0, `AnswerComment`): la misma regla de Meta y, como la palabra clave,
     * uno por persona y publicación cada `CommentReplies::PER_PERSON_HOURS`. En el chat aparece como de la IA.
     *
     * @return array{status: 'sent'|'already'|'stale'|'inactive'|'failed'|'repeat', error?: string, conversation?: Conversation|null}
     */
    public function ai(SocialComment $comment, string $text): array
    {
        $account = ChannelAccount::query()->find($comment->channel_account_id);
        if ($account === null) {
            return ['status' => 'inactive'];
        }
        $person = self::personKey($account, $comment->author_id, (string) $comment->post_id);
        if (! Cache::add($person, 1, now()->addHours(CommentReplies::PER_PERSON_HOURS))) {
            return ['status' => 'repeat'];
        }
        $result = $this->privately($comment, $text, null);
        if ($result['status'] !== 'sent') {
            Cache::forget($person);
        }

        return $result;
    }

    /** La clave de «una vez por persona y publicación» (la palabra clave y la IA comparten la misma). */
    public static function personKey(ChannelAccount $account, string $fromId, string $postId): string
    {
        return "ws:{$account->workspace_id}:cmtperson:{$account->id}:{$fromId}:".sha1($postId);
    }

    /**
     * @return array{status: 'sent'|'already'|'stale'|'inactive'|'failed', error?: string, conversation?: Conversation|null}
     */
    private function privately(SocialComment $comment, string $text, ?string $userId): array
    {
        $account = ChannelAccount::query()->find($comment->channel_account_id);
        $driver = $account !== null ? $this->driver($account) : null;
        if ($account === null || $driver === null) {
            return ['status' => 'inactive'];
        }
        if (! $comment->canReplyPrivately()) {
            return ['status' => $comment->private_replied_at !== null ? 'already' : 'stale'];
        }
        $once = self::onceKey($account, $comment->external_id);
        if (Message::query()->where('idempotency_key', 'comment:'.$comment->external_id)->exists() || ! self::claim($once)) {
            return ['status' => 'already'];
        }
        ['result' => $result, 'recipient' => $recipient] = $driver->privateReply($account, $comment->external_id, $text);
        if (! $result->ok) {
            Cache::forget($once);
            Log::warning('igr.messaging.comment_reply_failed', ['provider' => $account->provider, 'account' => $account->id, 'code' => $result->errorCode, 'manual' => $userId !== null]);

            return ['status' => 'failed', 'error' => (string) $result->error];
        }
        $conversation = $this->record($account, $result, $recipient, $comment->external_id, (string) $comment->post_id, null, $text, $userId, $userId === null);

        return ['status' => 'sent', 'conversation' => $conversation];
    }

    private function driver(ChannelAccount $account): ?MetaSocialDriver
    {
        $driver = in_array($account->provider, CommentReplies::PROVIDERS, true) ? $this->drivers->for($account->provider) : null;

        return $driver instanceof MetaSocialDriver && $account->isActive() ? $driver : null;
    }

    private static function onceKey(ChannelAccount $account, string $commentId): string
    {
        return "ws:{$account->workspace_id}:cmtreply:{$commentId}";
    }

    /**
     * Aparta el comentario para escribirle. Una marca de hace rato sin mensaje guardado ni comentario atendido es de un envío
     * que no salió (hasta la 0.83.0 se quedaba 8 días): no bloquea. Si alguno sí había salido, Meta rechaza el segundo.
     */
    private static function claim(string $once): bool
    {
        $until = now()->addDays(CommentReplies::REPLY_DAYS + 1);
        if (Cache::add($once, now()->getTimestamp(), $until)) {
            return true;
        }
        if ((int) Cache::get($once) > now()->subMinutes(self::SENDING_MINUTES)->getTimestamp()) {
            return false;
        }

        return Cache::put($once, now()->getTimestamp(), $until);
    }

    /**
     * El contacto, el chat con el mensaje y los eventos, y el comentario atendido. `$recipient` es el PSID o IGSID que
     * devolvió Meta; sin él, solo el comentario queda atendido.
     */
    private function record(ChannelAccount $account, SendResult $result, ?string $recipient, string $commentId, string $postId, ?string $keyword, string $text, ?string $userId, bool $ai = false): ?Conversation
    {
        $workspace = Workspace::query()->findOrFail($account->workspace_id);
        $contact = $recipient !== null && $recipient !== '' ? $this->inbound->socialContact($workspace, $account, $recipient) : null;
        if ($recipient === null || $recipient === '') {
            Log::info('igr.messaging.comment_reply_no_recipient', ['provider' => $account->provider, 'account' => $account->id]);
        }
        $comment = SocialComment::query()->where('channel_account_id', $account->id)->where('external_id', $commentId)->first();
        $done = ['status' => SocialComment::DONE, 'private_replied_at' => now(), 'private_replied_by' => $userId,
            'keyword' => $keyword !== null ? mb_substr($keyword, 0, 40) : null, 'private_by_ai' => $ai];
        if ($comment !== null && $userId !== null) {
            // Lo que la IA había dejado para aprobar ya salió (o una persona escribió otra cosa).
            $done += $comment->aiAfterTeamReply('private');
        }
        if ($comment !== null && $comment->ai_public_draft !== null) {
            // Queda la respuesta pública por aprobar: el comentario sigue pendiente.
            $done['status'] = $comment->status;
        }
        if ($contact === null) {
            $comment?->forceFill($done)->save();

            return null;
        }
        $network = $account->provider === 'meta_instagram' ? 'instagram' : 'facebook';
        $conversation = DB::transaction(function () use ($account, $contact, $result, $commentId, $text, $postId, $keyword, $userId, $ai, $network, $comment, $done): Conversation {
            $conversation = OpenChat::for($account, $contact->id);
            // `last_message_at` ordena la bandeja: sin él, el chat que nace del comentario queda al final de la lista (0.44.1).
            $conversation->fill(['status' => 'open', 'last_outbound_at' => now(), 'last_message_at' => now()])->save();
            $message = Message::query()->create([
                'workspace_id' => $account->workspace_id, 'contact_id' => $contact->id, 'channel_account_id' => $account->id,
                'channel' => $account->channel, 'provider' => $account->provider, 'provider_message_id' => $result->providerMessageId,
                'direction' => 'out', 'kind' => MessageKind::Service, 'source_type' => self::SOURCE, 'idempotency_key' => 'comment:'.$commentId,
                'status' => 'sent', 'queued_at' => now(), 'sent_at' => now(), 'conversation_id' => $conversation->id,
                'payload' => ['type' => 'text', 'text' => $text, 'comment' => array_filter(['id' => $commentId, 'post_id' => $postId, 'keyword' => $keyword], fn ($v) => $v !== null)],
            ]);
            if ($userId !== null || $ai) {
                // Quien lo escribió (una persona o la IA) aparece en la burbuja, como cualquier mensaje de la bandeja.
                ConversationEvent::record($account->workspace_id, $conversation->id, 'message', $userId ?? 'ai', ['message' => $message->publicId(), 'type' => 'text']);
            }
            ConversationEvent::record($account->workspace_id, $conversation->id, 'comment_reply', $userId ?? ($ai ? 'ai' : 'contact'), array_filter([
                'keyword' => $keyword !== null ? mb_substr($keyword, 0, CommentReplies::KEYWORD_MAX) : null, 'network' => $network,
            ], fn ($v) => $v !== null));
            $comment?->forceFill($done + ['contact_id' => $contact->id, 'conversation_id' => $conversation->id])->save();

            return $conversation;
        });
        event(new InboxUpdated($account->workspace_id, $conversation->publicId(), 'message', $conversation->assignee_id));

        return $conversation;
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
