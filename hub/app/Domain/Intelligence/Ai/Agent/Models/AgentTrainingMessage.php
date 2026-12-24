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
 * Los que corrigen una respuesta desde el chat (0.87.0, `CorrectReply`) guardan además cómo estaba todo antes (`undo`, con las filas del
 * antes y el después en `undo.rows` y lo que decía el turno en `undo.turn`), la prueba (`test_case_id`) y la corrida que lo comprobó
 * (`test_run_id`). Deshecho, queda `undone`.
 *
 * @property string $id
 * @property string $workspace_id
 * @property string $training_id
 * @property string $role agent | owner
 * @property string $text
 * @property array{kind?: string, key?: string, question?: string}|null $ask
 * @property list<array<string, string>>|null $changes
 * @property array<string, string>|null $versions
 * @property array<string, mixed>|null $undo
 * @property string|null $change_status pending | applied | sent | dismissed | stale | undone
 * @property string|null $origin ai | rules
 * @property string|null $proposal_id
 * @property string|null $test_case_id
 * @property string|null $test_run_id
 * @property string|null $resolved_by
 * @property Carbon|null $resolved_at
 * @property string|null $undone_by
 * @property Carbon|null $undone_at
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 */
class AgentTrainingMessage extends Model
{
    use BelongsToWorkspace, HasPrefixedUlid;

    public const ID_PREFIX = 'atm';

    public const ROLES = ['agent', 'owner'];

    public const CHANGE_STATUSES = ['pending', 'applied', 'sent', 'dismissed', 'stale', 'undone'];

    protected $table = 'ai_agent_training_messages';

    protected $fillable = ['workspace_id', 'training_id', 'role', 'text', 'ask', 'changes', 'versions', 'change_status', 'origin',
        'proposal_id', 'resolved_by', 'resolved_at', 'undo', 'test_case_id', 'test_run_id', 'undone_by', 'undone_at'];

    protected $hidden = ['undo'];

    protected function casts(): array
    {
        return [
            'text' => 'encrypted', 'ask' => 'array', 'changes' => 'encrypted:array', 'versions' => 'array', 'resolved_at' => 'datetime',
            'undo' => 'encrypted:array', 'undone_at' => 'datetime',
        ];
    }
}
