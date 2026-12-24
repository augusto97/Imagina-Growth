<?php

declare(strict_types=1);

namespace App\Domain\Flows\Models;

use App\Domain\Flows\Graph\Graph;
use App\Domain\Flows\Suggestions\NewMessages;
use App\Support\Ids\HasPrefixedUlid;
use App\Support\Tenancy\BelongsToWorkspace;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Model;

/**
 * La mejora de la semana de una automatización (0.89.0, docs/diseno/se-mantiene-solo.md §4; `Suggestions\*`).
 *
 * @phpstan-import-type Change from NewMessages
 *
 * @property string $id
 * @property string $workspace_id
 * @property string $flow_id
 * @property string $rule la clave de una `Suggestions\Rules\SuggestionRule`
 * @property CarbonInterface $week el lunes de la semana en que se propuso, en la zona del negocio
 * @property string $status open | drafted | waiting | applied | dismissed | expired | reverted
 * @property string $base_version_id la versión que estaba enviando cuando se propuso
 * @property string|null $applied_version_id la que salió de aplicarla (o el borrador de «Ver y ajustar»)
 * @property Change $change
 * @property array<string, mixed>|null $facts cifras y textos del negocio; nunca datos de personas
 * @property float $score
 * @property string|null $problem por qué Meta no dejó publicarla, en palabras
 * @property CarbonInterface|null $applied_at desde cuándo entra la gente con el cambio
 * @property CarbonInterface|null $decided_at la última decisión: aplicarla, ajustarla, descartarla o volver a como estaba
 * @property string|null $decided_by
 * @property array<string, mixed>|null $result cómo le fue (`Suggestions\MeasureSuggestion`)
 * @property CarbonInterface|null $result_at
 * @property CarbonInterface|null $closed_at alguien ya vio el resultado
 * @property CarbonInterface|null $created_at
 */
class FlowSuggestion extends Model
{
    use BelongsToWorkspace, HasPrefixedUlid;

    public const ID_PREFIX = 'fsg';

    /** Propuesta: nadie ha decidido. */
    public const OPEN = 'open';

    /** «Ver y ajustar»: el cambio quedó en el borrador. */
    public const DRAFTED = 'drafted';

    /** Aplicada, pero Meta está revisando un mensaje: se publica cuando lo apruebe. */
    public const WAITING = 'waiting';

    public const APPLIED = 'applied';

    /** «No, gracias»: no se vuelve a proponer. */
    public const DISMISSED = 'dismissed';

    /** La automatización cambió, o pasaron cuatro semanas sin respuesta. */
    public const EXPIRED = 'expired';

    /** Se aplicó y después volvió a como estaba. */
    public const REVERTED = 'reverted';

    protected $fillable = [
        'workspace_id', 'flow_id', 'rule', 'week', 'status', 'base_version_id', 'applied_version_id', 'change', 'facts', 'score', 'problem',
        'applied_at', 'decided_at', 'decided_by', 'result', 'result_at', 'closed_at',
    ];

    protected function casts(): array
    {
        return [
            'week' => 'date', 'change' => 'array', 'facts' => 'array', 'score' => 'float', 'applied_at' => 'datetime', 'decided_at' => 'datetime',
            'result' => 'array', 'result_at' => 'datetime', 'closed_at' => 'datetime',
        ];
    }

    public function flow(): ?Flow
    {
        return Flow::query()->find($this->flow_id);
    }

    /** El recorrido como queda con el cambio. */
    public function graph(): Graph
    {
        return Graph::fromArray((array) ($this->change['graph'] ?? []));
    }

    public function fact(string $key, mixed $default = null): mixed
    {
        return ($this->facts ?? [])[$key] ?? $default;
    }
}
