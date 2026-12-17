<?php

declare(strict_types=1);

namespace App\Domain\Platform\Models;

use App\Support\Ids\HasPrefixedUlid;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * Una entrada de quien administra la plataforma a la cuenta de otra persona (0.68.0, «Entrar como esta persona»).
 * No es de un espacio de trabajo: la persona puede estar en varios. La regla está en `Support\Impersonations`.
 *
 * @property string $id
 * @property string $impersonator_id
 * @property string $user_id
 * @property string $reason
 * @property Carbon $started_at
 * @property Carbon $last_seen_at
 * @property Carbon|null $ended_at
 * @property string|null $end_reason
 * @property string|null $ip_hash
 */
class Impersonation extends Model
{
    use HasPrefixedUlid;

    public const ID_PREFIX = 'imp';

    public $timestamps = false;

    protected $fillable = ['impersonator_id', 'user_id', 'reason', 'started_at', 'last_seen_at', 'ended_at', 'end_reason', 'ip_hash'];

    protected function casts(): array
    {
        return ['started_at' => 'datetime', 'last_seen_at' => 'datetime', 'ended_at' => 'datetime'];
    }
}
