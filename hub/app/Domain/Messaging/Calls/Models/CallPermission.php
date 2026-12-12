<?php

declare(strict_types=1);

namespace App\Domain\Messaging\Calls\Models;

use App\Support\Ids\HasPrefixedUlid;
use App\Support\Tenancy\BelongsToWorkspace;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Model;

/**
 * El permiso de una persona para que un número oficial la llame por WhatsApp (0.36.0, docs/diseno/llamadas-whatsapp.md
 * §3.2 y §4): uno por par (número, contacto), **sin datos personales** (solo el contacto, el tipo, el origen, cuándo
 * vence y las llamadas seguidas sin contestar). La regla vive en `Support\CallPermissions`.
 *
 * @property string $id
 * @property string $workspace_id
 * @property string $channel_account_id
 * @property string $contact_id
 * @property string $status granted | denied | none
 * @property string|null $kind temporary | permanent
 * @property string|null $source callback | request | profile
 * @property CarbonInterface|null $granted_at
 * @property CarbonInterface|null $expires_at
 * @property int $unanswered_streak
 * @property string|null $ended_reason customer | unanswered | meta
 * @property CarbonInterface|null $created_at
 * @property CarbonInterface|null $updated_at
 */
class CallPermission extends Model
{
    use BelongsToWorkspace, HasPrefixedUlid;

    public const ID_PREFIX = 'cpm';

    public const GRANTED = 'granted';

    public const DENIED = 'denied';

    public const NONE = 'none';

    public const TEMPORARY = 'temporary';

    public const PERMANENT = 'permanent';

    /** De dónde salió: la llamada de la persona (`callback`), «¿Te podemos llamar?» (`request`) o el perfil del negocio. */
    public const SOURCES = ['callback', 'request', 'profile'];

    protected $guarded = [];

    protected function casts(): array
    {
        return [
            'granted_at' => 'datetime',
            'expires_at' => 'datetime',
            'unanswered_streak' => 'integer',
        ];
    }
}
