<?php

declare(strict_types=1);

namespace App\Domain\Intelligence\Ai\Agent\Models;

use App\Domain\Sheets\Models\SheetLink;
use App\Support\Tenancy\BelongsToWorkspace;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * Algo que el agente anotó en una hoja del negocio (0.90.0, docs/diseno/conexiones-abiertas.md §2.4), sin lo que dice: para no anotarlo dos
 * veces y para encontrarlo por su código. Lleva el id de su ejecución (`AgentActionRun`). Las pruebas no quedan aquí.
 *
 * @property string $id
 * @property string $workspace_id
 * @property string $action_id
 * @property string $sheet_link_id
 * @property string|null $contact_id
 * @property string|null $conversation_id
 * @property string $code el que se ve en la hoja
 * @property string $digest quién lo pidió y con qué datos, en huella
 * @property string $status writing | written | unknown (no se supo si quedó)
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 * @property-read SheetLink|null $sheetLink
 */
final class AgentSheetRow extends Model
{
    use BelongsToWorkspace;

    protected $table = 'ai_agent_sheet_rows';

    public $incrementing = false;

    protected $keyType = 'string';

    protected $fillable = ['id', 'workspace_id', 'action_id', 'sheet_link_id', 'contact_id', 'conversation_id', 'code', 'digest', 'status'];

    /** @return BelongsTo<SheetLink, $this> */
    public function sheetLink(): BelongsTo
    {
        return $this->belongsTo(SheetLink::class);
    }
}
