<?php

declare(strict_types=1);

namespace App\Domain\Intelligence\Ai\Agent\Models;

use App\Support\Ids\HasPrefixedUlid;
use App\Support\Tenancy\BelongsToWorkspace;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * Un mensaje de «Entrenar» (0.38.0, inteligencia.md §6.20). Los del agente pueden traer cambios en lo que sabe con la
 * misma forma de las propuestas de «Por revisar» (`op` edit|delete|create, `ref`, `target` faq|rule|profile, `key`,
 * `question`, `text`) y las huellas de lo que tocan: si algo cambió antes de aplicarlos, quedan `stale`.
 *
 * @property string $id
 * @property string $workspace_id
 * @property string $training_id
 * @property string $role agent | owner
 * @property string $text
 * @property array{kind?: string, key?: string, question?: string}|null $ask
 * @property list<array<string, string>>|null $changes
 * @property array<string, string>|null $versions
 * @property string|null $change_status pending | applied | sent | dismissed | stale
 * @property string|null $origin ai | rules
 * @property string|null $proposal_id
 * @property string|null $resolved_by
 * @property Carbon|null $resolved_at
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 */
class AgentTrainingMessage extends Model
{
    use BelongsToWorkspace, HasPrefixedUlid;

    public const ID_PREFIX = 'atm';

    public const ROLES = ['agent', 'owner'];

    public const CHANGE_STATUSES = ['pending', 'applied', 'sent', 'dismissed', 'stale'];

    protected $table = 'ai_agent_training_messages';

    protected $fillable = ['workspace_id', 'training_id', 'role', 'text', 'ask', 'changes', 'versions', 'change_status', 'origin',
        'proposal_id', 'resolved_by', 'resolved_at'];

    protected function casts(): array
    {
        return [
            'text' => 'encrypted', 'ask' => 'array', 'changes' => 'encrypted:array', 'versions' => 'array', 'resolved_at' => 'datetime',
        ];
    }
}
