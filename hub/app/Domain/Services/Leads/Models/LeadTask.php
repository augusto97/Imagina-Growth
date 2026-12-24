<?php

declare(strict_types=1);

namespace App\Domain\Services\Leads\Models;

use App\Support\Ids\HasPrefixedUlid;
use App\Support\Tenancy\BelongsToWorkspace;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * Una tarea o llamada del vendedor (M18, «Hoy»): la crea una persona desde el lead
 * o un flujo con el paso «Crear tarea» (`crm_task`). La nota va cifrada.
 *
 * @property string $id
 * @property string $workspace_id
 * @property string|null $lead_id
 * @property string|null $contact_id
 * @property string|null $owner_id
 * @property string $kind task | call
 * @property string $title
 * @property string|null $note
 * @property Carbon $due_at
 * @property string $status open | done
 * @property string $source user | flow | call (0.92.0: la llamada de WhatsApp que se hizo desde la app)
 * @property string|null $source_ref
 * @property string|null $created_by
 * @property Carbon|null $done_at
 * @property string|null $done_by
 * @property string|null $outcome cómo le fue (0.92.0): answered | no_answer | will_tell | other
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 */
class LeadTask extends Model
{
    use BelongsToWorkspace, HasPrefixedUlid;

    public const ID_PREFIX = 'ltk';

    public const KINDS = ['task', 'call'];

    /** «¿Cómo te fue?» (0.92.0): contestó, no contestó, quedó de avisar u otra cosa. */
    public const OUTCOMES = ['answered', 'no_answer', 'will_tell', 'other'];

    protected $fillable = ['workspace_id', 'lead_id', 'contact_id', 'owner_id', 'kind', 'title', 'note', 'due_at', 'status', 'source', 'source_ref', 'created_by', 'done_at', 'done_by', 'outcome'];

    protected $hidden = ['note'];

    protected function casts(): array
    {
        return ['note' => 'encrypted', 'due_at' => 'datetime', 'done_at' => 'datetime'];
    }
}
