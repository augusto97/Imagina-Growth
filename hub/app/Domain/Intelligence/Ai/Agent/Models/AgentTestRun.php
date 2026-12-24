<?php

declare(strict_types=1);

namespace App\Domain\Intelligence\Ai\Agent\Models;

use App\Support\Ids\HasPrefixedUlid;
use App\Support\Tenancy\BelongsToWorkspace;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * Una corrida de los casos de prueba (0.18.0): contra el borrador, lo publicado o los dos («Probar antes de publicar»,
 * `compare`). La hace `Jobs\RunAgentTests` en la cola `ai`; los resultados de cada caso quedan en `AgentTestResult`.
 *
 * @property string $id
 * @property string $workspace_id
 * @property string $target draft | published | compare
 * @property string $purpose manual | before_publish | correction | friction
 * @property string $status queued | running | done | failed
 * @property list<string> $case_ids
 * @property array<string, array{status: string, at: string|null}>|null $baseline cómo salió cada caso la última vez, tomado al empezar (0.87.0)
 * @property int $cases_total
 * @property int $passed
 * @property int $failed
 * @property int $errors
 * @property int $regressions
 * @property int|null $version_number
 * @property int $draft_changes
 * @property string|null $cost_usd
 * @property string|null $started_by
 * @property Carbon|null $started_at
 * @property Carbon|null $finished_at
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 */
class AgentTestRun extends Model
{
    use BelongsToWorkspace, HasPrefixedUlid;

    public const ID_PREFIX = 'atr';

    public const TARGETS = ['draft', 'published', 'compare'];

    /** `correction` (0.87.0): comprueba que corregir una respuesta desde el chat no empeoró nada. */
    public const PURPOSES = ['manual', 'before_publish', self::CORRECTION, self::FRICTION];

    public const CORRECTION = 'correction';

    /** Prueba con unos chats la respuesta a lo que más frena al agente (0.89.0, `CheckFriction`): no sale entre las corridas del negocio. */
    public const FRICTION = 'friction';

    protected $table = 'ai_agent_test_runs';

    protected $fillable = ['workspace_id', 'target', 'purpose', 'status', 'case_ids', 'baseline', 'cases_total', 'passed', 'failed', 'errors', 'regressions',
        'version_number', 'draft_changes', 'cost_usd', 'started_by', 'started_at', 'finished_at'];

    protected function casts(): array
    {
        return ['case_ids' => 'array', 'baseline' => 'array', 'cases_total' => 'integer', 'passed' => 'integer', 'failed' => 'integer', 'errors' => 'integer',
            'regressions' => 'integer', 'version_number' => 'integer', 'draft_changes' => 'integer', 'started_at' => 'datetime', 'finished_at' => 'datetime'];
    }

    public function finished(): bool
    {
        return in_array($this->status, ['done', 'failed'], true);
    }

    /** @return list<string> lo que se prueba en esta corrida, en orden: lo publicado primero */
    public function targets(): array
    {
        return $this->target === 'compare' ? ['published', 'draft'] : [$this->target];
    }
}
