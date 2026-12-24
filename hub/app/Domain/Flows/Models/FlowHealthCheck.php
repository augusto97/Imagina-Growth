<?php

declare(strict_types=1);

namespace App\Domain\Flows\Models;

use App\Support\Tenancy\BelongsToWorkspace;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Model;

/**
 * Lo que encontró la última revisión de una automatización activa (0.89.0, `Health\ReviewFlowHealth`; modelo-de-datos.md §5). Una fila por
 * automatización. Quien la muestra es `Health\FlowHealth`, que además mira lo que se sabe al momento (el canal, la plantilla, otra entrada).
 *
 * @property string $flow_id
 * @property string $workspace_id
 * @property string $state working | review | stopped | waiting (`FlowHealth::STATES`)
 * @property string|null $cause una de `FlowSilence` o `FlowDelivery`
 * @property array<string, mixed>|null $facts cifras y nombres de cosas del negocio; nunca datos de personas
 * @property string|null $shared_key lo que tienen en común las que pararon por lo mismo
 * @property bool $alarm se rompió su ritmo: se avisa al equipo y sale en «Para hoy»
 * @property CarbonInterface|null $since desde cuándo no entra nadie: la última entrada o, si es después, cuando se volvió a encender o a publicar
 * @property CarbonInterface|null $checked_at
 * @property CarbonInterface|null $noticed_at cuándo se avisó al equipo
 * @property string|null $notice_id el aviso en el que salió (`notices.subject_id`)
 * @property CarbonInterface|null $normal_since «Es normal»: la última entrada cuando alguien lo dijo. Con otra entrada deja de valer
 * @property string|null $normal_by
 */
class FlowHealthCheck extends Model
{
    use BelongsToWorkspace;

    public $timestamps = false;

    public $incrementing = false;

    protected $table = 'flow_health';

    protected $primaryKey = 'flow_id';

    protected $keyType = 'string';

    protected $fillable = ['flow_id', 'workspace_id', 'state', 'cause', 'facts', 'shared_key', 'alarm', 'since', 'checked_at', 'noticed_at', 'notice_id', 'normal_since', 'normal_by'];

    protected function casts(): array
    {
        return ['facts' => 'array', 'alarm' => 'boolean', 'since' => 'datetime', 'checked_at' => 'datetime', 'noticed_at' => 'datetime', 'normal_since' => 'datetime'];
    }
}
