<?php

declare(strict_types=1);

namespace App\Domain\Messaging\Calls\Models;

use App\Support\Ids\HasPrefixedUlid;
use App\Support\Tenancy\BelongsToWorkspace;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Model;

/**
 * Una llamada de WhatsApp de un número oficial (0.35.0, docs/diseno/llamadas-whatsapp.md §4). Solo los datos de la
 * llamada: **sin audio ni texto** (el hub manda siempre `recording` y `transcription` en `DISABLED`) y sin la oferta
 * SDP, que vive cifrada en la caché mientras suena (`CallOffer`).
 *
 * @property string $id
 * @property string $workspace_id
 * @property string $channel_account_id
 * @property string|null $conversation_id
 * @property string|null $contact_id
 * @property string $provider_call_id
 * @property string $direction in | out
 * @property string $status ringing | answered | completed | missed | rejected | failed
 * @property string|null $answered_by
 * @property string|null $rejected_by
 * @property CarbonInterface $started_at
 * @property CarbonInterface|null $answered_at
 * @property CarbonInterface|null $ended_at
 * @property int|null $duration_seconds
 * @property int|null $cost_minor
 * @property string|null $currency
 * @property string|null $end_reason
 * @property CarbonInterface|null $created_at
 * @property CarbonInterface|null $updated_at
 */
class Call extends Model
{
    use BelongsToWorkspace, HasPrefixedUlid;

    public const ID_PREFIX = 'call';

    public const RINGING = 'ringing';

    public const ANSWERED = 'answered';

    public const COMPLETED = 'completed';

    public const MISSED = 'missed';

    public const REJECTED = 'rejected';

    public const FAILED = 'failed';

    /** Los estados de una llamada que ya terminó. */
    public const ENDED = [self::COMPLETED, self::MISSED, self::REJECTED, self::FAILED];

    /** Por qué terminó (o por qué el hub la rechazó). */
    public const REASONS = ['no_one_available', 'out_of_hours', 'timeout', 'rejected', 'customer', 'agent', 'failed', 'unknown_caller', 'disabled'];

    protected $guarded = [];

    protected function casts(): array
    {
        return [
            'started_at' => 'datetime',
            'answered_at' => 'datetime',
            'ended_at' => 'datetime',
            'duration_seconds' => 'integer',
            'cost_minor' => 'integer',
        ];
    }

    public function isRinging(): bool
    {
        return $this->status === self::RINGING;
    }

    public function isEnded(): bool
    {
        return in_array($this->status, self::ENDED, true);
    }
}
