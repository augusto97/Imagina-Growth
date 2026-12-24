<?php

declare(strict_types=1);

namespace App\Domain\Inbox\Models;

use App\Support\Ids\HasPrefixedUlid;
use App\Support\Tenancy\BelongsToWorkspace;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Model;

/**
 * Nota interna de una conversación (no la ve el cliente). El texto va cifrado.
 *
 * @property string $id
 * @property string $workspace_id
 * @property string $conversation_id
 * @property string|null $user_id quién la escribió; sin persona, la IA o la automatización de `flow_id`
 * @property string|null $flow_id la automatización que la dejó (0.93.0)
 * @property string $body
 * @property bool $for_ai instrucción para la IA en este chat (0.16.0, `ChatInstructions`)
 * @property CarbonInterface|null $ai_cleared_at cuándo dejó de valer (la quitaron o se cerró el chat)
 * @property list<array{label: string, user?: string, team?: string}>|null $mentions a quiénes nombra con «@» (0.88.0, `NoteMentions`), como quedó escrito
 */
class ConversationNote extends Model
{
    use BelongsToWorkspace, HasPrefixedUlid;

    public const ID_PREFIX = 'cnn';

    protected $fillable = ['workspace_id', 'conversation_id', 'user_id', 'flow_id', 'body', 'for_ai', 'ai_cleared_at', 'mentions'];

    protected function casts(): array
    {
        return ['body' => 'encrypted', 'for_ai' => 'boolean', 'ai_cleared_at' => 'datetime', 'mentions' => 'array'];
    }
}
