<?php

declare(strict_types=1);

namespace App\Domain\Approvals\Models;

use App\Domain\Campaigns\Models\Campaign;
use App\Support\Ids\HasPrefixedUlid;
use App\Support\Tenancy\BelongsToWorkspace;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Una campaña dentro de un pedido de aprobación (0.94.0): la copia de lo que esa persona vio (`seen`, `Facts\SeenCopy`), su huella y lo que
 * respondió. La que manda en una campaña es la que tiene `live` (`Support\CurrentApproval`); las demás quedan para la historia.
 *
 * @property string $id
 * @property string $workspace_id
 * @property string $request_id
 * @property string $campaign_id
 * @property int $position
 * @property string $status waiting | approved | changes | outdated | expired | cancelled
 * @property bool $live la que manda en su campaña
 * @property string $fingerprint
 * @property array<string, mixed> $seen
 * @property CarbonInterface|null $due_at hasta cuándo se puede responder: la hora de la campaña o, sin fecha, 30 días
 * @property CarbonInterface|null $remind_at
 * @property CarbonInterface|null $reminded_at
 * @property CarbonInterface|null $answered_at
 * @property string|null $answered_by si respondió con su cuenta: en la app, o en el enlace con su panel abierto en ese navegador
 * @property string|null $answered_name
 * @property string|null $answered_from el aparato y la red recortada
 * @property string|null $comment lo que pidió cambiar
 * @property string|null $outcome scheduled | waiting_meta | notified | held; y `replaced` en la que se cerró porque se pidió otra vez
 * @property string|null $outcome_note por qué no quedó programada
 * @property array<string, mixed>|null $changed qué cambió si dejó de valer: {parts: list<string>} o {grew: {people: [antes, ahora], cost: [antes, ahora]}}
 * @property CarbonInterface|null $closed_at cuándo dejó de valer, venció o se anuló
 * @property string|null $previous_id lo último que esa misma persona vio de esta campaña
 * @property CarbonInterface|null $created_at
 * @property-read ApprovalRequest|null $request
 * @property-read Campaign|null $campaign
 */
class ApprovalItem extends Model
{
    use BelongsToWorkspace, HasPrefixedUlid;

    public const ID_PREFIX = 'aqi';

    public const WAITING = 'waiting';

    public const APPROVED = 'approved';

    public const CHANGES = 'changes';

    public const OUTDATED = 'outdated';

    public const EXPIRED = 'expired';

    public const CANCELLED = 'cancelled';

    /** Qué pasó al aprobarla. */
    public const SCHEDULED = 'scheduled';

    public const WAITING_META = 'waiting_meta';

    public const NOTIFIED = 'notified';

    public const HELD = 'held';

    /** No la anuló nadie: la reemplazó otro pedido. Su enlace lleva al nuevo si es de la misma persona. */
    public const REPLACED = 'replaced';

    protected $fillable = ['workspace_id', 'request_id', 'campaign_id', 'position', 'status', 'live', 'fingerprint', 'seen', 'due_at', 'remind_at', 'reminded_at',
        'answered_at', 'answered_by', 'answered_name', 'answered_from', 'comment', 'outcome', 'outcome_note', 'changed', 'closed_at', 'previous_id'];

    protected $hidden = ['answered_name', 'comment'];

    protected $attributes = ['status' => self::WAITING, 'live' => true];

    protected function casts(): array
    {
        return [
            'position' => 'integer',
            'live' => 'boolean',
            'seen' => 'array',
            'due_at' => 'datetime',
            'remind_at' => 'datetime',
            'reminded_at' => 'datetime',
            'answered_at' => 'datetime',
            'answered_name' => 'encrypted',
            'comment' => 'encrypted',
            'changed' => 'array',
            'closed_at' => 'datetime',
        ];
    }

    /** @return BelongsTo<ApprovalRequest, $this> */
    public function request(): BelongsTo
    {
        return $this->belongsTo(ApprovalRequest::class, 'request_id');
    }

    /** @return BelongsTo<Campaign, $this> */
    public function campaign(): BelongsTo
    {
        return $this->belongsTo(Campaign::class, 'campaign_id');
    }
}
