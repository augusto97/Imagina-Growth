<?php

declare(strict_types=1);

namespace App\Domain\Platform\Legal\Models;

use App\Support\Ids\HasPrefixedUlid;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Model;

/**
 * Un pedido de borrado de datos que llegó de Meta (la devolución de llamada de borrado de la app). Es de la plataforma:
 * no lleva `workspace_id`. `subject_hash` es el HMAC del identificador de Facebook con la clave de la app (nunca el
 * identificador); `confirmation_code` es lo que Meta le muestra a la persona para consultar el estado en
 * `/legal/borrado-de-datos?codigo=`.
 *
 * @property string $id
 * @property string $provider
 * @property string $subject_hash
 * @property string $confirmation_code
 * @property string $status received | completed
 * @property int $connections conexiones que se desconectaron y borraron
 * @property CarbonInterface|null $completed_at
 * @property CarbonInterface $created_at
 */
class PlatformDeletionRequest extends Model
{
    use HasPrefixedUlid;

    public const ID_PREFIX = 'pdr';

    public const RECEIVED = 'received';

    public const COMPLETED = 'completed';

    protected $table = 'platform_deletion_requests';

    protected $fillable = ['provider', 'subject_hash', 'confirmation_code', 'status', 'connections', 'completed_at'];

    protected function casts(): array
    {
        return ['connections' => 'integer', 'completed_at' => 'datetime'];
    }
}
