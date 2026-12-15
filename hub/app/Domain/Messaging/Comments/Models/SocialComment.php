<?php

declare(strict_types=1);

namespace App\Domain\Messaging\Comments\Models;

use App\Domain\Messaging\Comments\CommentReplies;
use App\Support\Ids\HasPrefixedUlid;
use App\Support\Tenancy\BelongsToWorkspace;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Model;

/**
 * Un comentario de Instagram o Facebook en una cuenta conectada (0.53.0): lo guarda `MetaCommentWebhook` y se atiende en
 * «Comentarios» (`CommentInboxController`). El nombre de quien comenta, el texto y la respuesta pública van cifrados.
 *
 * @property string $id
 * @property string $workspace_id
 * @property string $channel_account_id
 * @property string $network facebook | instagram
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

    public const NETWORKS = ['facebook', 'instagram'];

    protected $fillable = ['workspace_id', 'channel_account_id', 'network', 'external_id', 'post_id', 'parent_external_id', 'author_id', 'author_name',
        'body', 'status', 'hidden', 'keyword', 'private_replied_at', 'private_replied_by', 'contact_id', 'conversation_id', 'reply_body',
        'reply_external_id', 'replied_by', 'replied_at', 'post', 'commented_at'];

    protected $hidden = ['author_name', 'body', 'reply_body'];

    protected function casts(): array
    {
        return [
            'author_name' => 'encrypted', 'body' => 'encrypted', 'reply_body' => 'encrypted', 'hidden' => 'boolean', 'post' => 'array',
            'private_replied_at' => 'datetime', 'replied_at' => 'datetime', 'commented_at' => 'datetime',
        ];
    }

    /** ¿Todavía se le puede escribir por privado? Meta deja una respuesta por comentario y solo hasta 7 días después. */
    public function canReplyPrivately(): bool
    {
        return $this->private_replied_at === null && $this->status !== self::REMOVED
            && $this->commented_at->gt(now()->subDays(CommentReplies::REPLY_DAYS));
    }
}
