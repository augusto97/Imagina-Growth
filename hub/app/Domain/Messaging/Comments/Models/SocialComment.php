<?php

declare(strict_types=1);

namespace App\Domain\Messaging\Comments\Models;

use App\Domain\Messaging\Comments\CommentReplies;
use App\Domain\Messaging\Comments\Support\CommentApi;
use App\Support\Ids\HasPrefixedUlid;
use App\Support\Tenancy\BelongsToWorkspace;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Model;

/**
 * Un comentario de Instagram o Facebook en una cuenta conectada (0.53.0) o de la página de LinkedIn (0.66.0): lo guardan
 * `MetaCommentWebhook` y `PollLinkedInComments` y se atiende en «Comentarios» (`CommentInboxController`). El nombre de
 * quien comenta, el texto y la respuesta pública van cifrados.
 *
 * @property string $id
 * @property string $workspace_id
 * @property string $channel_account_id
 * @property string $network facebook | instagram | linkedin
 * @property string $external_id
 * @property string|null $post_id
 * @property string|null $parent_external_id
 * @property string $author_id
 * @property string|null $author_name
 * @property string|null $body
 * @property string $status open | done | removed
 * @property bool $hidden
 * @property string|null $keyword
 * @property CarbonInterface|null $private_replied_at
 * @property string|null $private_replied_by
 * @property string|null $contact_id
 * @property string|null $conversation_id
 * @property string|null $reply_body
 * @property string|null $reply_external_id
 * @property string|null $replied_by
 * @property CarbonInterface|null $replied_at
 * @property string|null $ai_status answered | review | team | hidden | skipped | dismissed | working (0.65.0)
 * @property string|null $ai_reason
 * @property string|null $ai_intent
 * @property string|null $ai_topic el tema que el negocio no trata en público (0.86.0)
 * @property string|null $ai_public_draft
 * @property string|null $ai_private_draft
 * @property CarbonInterface|null $ai_at
 * @property bool $reply_by_ai
 * @property bool $private_by_ai
 * @property array{url?: string|null, text?: string|null, image?: string|null}|null $post
 * @property CarbonInterface $commented_at
 * @property CarbonInterface|null $created_at
 */
class SocialComment extends Model
{
    use BelongsToWorkspace, HasPrefixedUlid;

    public const ID_PREFIX = 'smc';

    public const OPEN = 'open';

    public const DONE = 'done';

    public const REMOVED = 'removed';

    public const STATUSES = [self::OPEN, self::DONE, self::REMOVED];

    public const NETWORKS = CommentApi::NETWORKS;

    /** Lo que hizo la IA con el comentario (0.65.0, `AnswerComment`). */
    public const AI_STATUSES = ['answered', 'review', 'team', 'hidden', 'skipped', 'dismissed'];

    protected $fillable = ['workspace_id', 'channel_account_id', 'network', 'external_id', 'post_id', 'parent_external_id', 'author_id', 'author_name',
        'body', 'status', 'hidden', 'keyword', 'private_replied_at', 'private_replied_by', 'contact_id', 'conversation_id', 'reply_body',
        'reply_external_id', 'replied_by', 'replied_at', 'post', 'commented_at', 'ai_status', 'ai_reason', 'ai_intent', 'ai_topic', 'ai_public_draft',
        'ai_private_draft', 'ai_at', 'reply_by_ai', 'private_by_ai'];

    protected $hidden = ['author_name', 'body', 'reply_body', 'ai_public_draft', 'ai_private_draft'];

    protected function casts(): array
    {
        return [
            'author_name' => 'encrypted', 'body' => 'encrypted', 'reply_body' => 'encrypted', 'hidden' => 'boolean', 'post' => 'array',
            'private_replied_at' => 'datetime', 'replied_at' => 'datetime', 'commented_at' => 'datetime',
            'ai_topic' => 'encrypted', 'ai_public_draft' => 'encrypted', 'ai_private_draft' => 'encrypted', 'ai_at' => 'datetime', 'reply_by_ai' => 'boolean', 'private_by_ai' => 'boolean',
        ];
    }

    /**
     * ¿Todavía se le puede escribir por privado? Meta deja una respuesta por comentario y solo hasta 7 días después;
     * LinkedIn no deja escribirle por privado a quien comentó.
     */
    public function canReplyPrivately(): bool
    {
        return CommentApi::canReplyPrivately($this->network) && $this->private_replied_at === null && $this->status !== self::REMOVED
            && $this->commented_at->gt(now()->subDays(CommentReplies::REPLY_DAYS));
    }

    /**
     * Una persona del equipo respondió lo que la IA había dejado para aprobar (en público o por privado): esa propuesta
     * sale de la fila y, si ya no queda ninguna, el comentario queda «respondido». Solo cambia los atributos; quien llama
     * guarda.
     *
     * @return array<string, mixed>
     */
    public function aiAfterTeamReply(string $which): array
    {
        $changes = [$which === 'public' ? 'ai_public_draft' : 'ai_private_draft' => null];
        $left = $which === 'public' ? $this->ai_private_draft : $this->ai_public_draft;
        if ($this->ai_status === 'review' && $left === null) {
            $changes['ai_status'] = 'answered';
        }

        return $changes;
    }
}
