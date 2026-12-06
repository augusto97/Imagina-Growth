<?php

declare(strict_types=1);

namespace App\Domain\Intelligence\Ai\Agent\Models;

use App\Support\Ids\HasPrefixedUlid;
use App\Support\Tenancy\BelongsToWorkspace;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * El resultado de un caso en una corrida (0.18.0): la conversación simulada, el veredicto de cada frase con su motivo
 * (cifrados), lo que se verificó sin IA y el resumen del turno (procedimientos, herramientas, traspaso).
 *
 * @property string $id
 * @property string $workspace_id
 * @property string $run_id
 * @property string $case_id
 * @property string $target draft | published
 * @property string $status pass | fail | error
 * @property list<array{role: string, content: string}>|null $transcript
 * @property list<array{kind: string, text: string, pass: bool, reason: string}>|null $verdicts
 * @property list<array{check: string, expected: mixed, actual: mixed, pass: bool}>|null $checks
 * @property array<string, mixed>|null $summary
 * @property string|null $error
 * @property string|null $cost_usd
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 */
class AgentTestResult extends Model
{
    use BelongsToWorkspace, HasPrefixedUlid;

    public const ID_PREFIX = 'atx';

    protected $table = 'ai_agent_test_results';

    protected $fillable = ['workspace_id', 'run_id', 'case_id', 'target', 'status', 'transcript', 'verdicts', 'checks', 'summary', 'error', 'cost_usd'];

    protected function casts(): array
    {
        return ['transcript' => 'encrypted:array', 'verdicts' => 'encrypted:array', 'checks' => 'array', 'summary' => 'array'];
    }
}
