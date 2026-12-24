<?php

declare(strict_types=1);

namespace App\Domain\Intelligence\Ai\Agent\Models;

use App\Support\Ids\HasPrefixedUlid;
use App\Support\Tenancy\BelongsToWorkspace;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * Un caso de prueba del agente (0.18.0, inteligencia.md §6.15): lo que escribe el cliente (uno o varios mensajes), la
 * situación en la que se prueba, las frases de éxito en palabras («Debe…» / «No debe…») que juzga la IA y lo que se
 * verifica sin IA (si pasa el chat a una persona, qué procedimiento abre, qué herramientas usa). Los sugeridos por la IA
 * llegan `suggested` y no corren hasta que el dueño los acepta. Mensajes y frases van cifrados.
 *
 * @property string $id
 * @property string $workspace_id
 * @property string $name
 * @property list<string> $messages
 * @property list<array{kind: string, text: string}> $criteria
 * @property array<string, string>|null $situation
 * @property array{handoff?: bool|null, procedure?: string|null, tools?: list<string>}|null $expect
 * @property string $status active | off | suggested | trial
 * @property string $origin own | chat | sandbox | ai
 * @property string|null $source_conversation_id
 * @property string|null $last_result pass | fail | error
 * @property Carbon|null $last_run_at
 * @property string|null $created_by
 * @property string|null $updated_by
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 */
class AgentTestCase extends Model
{
    use BelongsToWorkspace, HasPrefixedUlid;

    public const ID_PREFIX = 'atc';

    public const STATUSES = ['active', 'off', 'suggested'];

    /** Un caso suelto (0.89.0, `CheckFriction`): prueba una respuesta con lo que preguntó un chat. No es una prueba del negocio y se purga con su corrida. */
    public const TRIAL = 'trial';

    public const ORIGINS = ['own', 'chat', 'sandbox', 'ai'];

    public const NAME_MAX = 120;

    /** Mensajes del cliente por caso: cada uno es una respuesta del agente en la corrida. */
    public const MESSAGES_MAX = 5;

    public const MESSAGE_MAX = 1000;

    public const CRITERIA_MAX = 6;

    public const CRITERION_MAX = 300;

    protected $table = 'ai_agent_test_cases';

    protected $fillable = ['workspace_id', 'name', 'messages', 'criteria', 'situation', 'expect', 'status', 'origin', 'source_conversation_id',
        'last_result', 'last_run_at', 'created_by', 'updated_by'];

    protected function casts(): array
    {
        return ['messages' => 'encrypted:array', 'criteria' => 'encrypted:array', 'situation' => 'array', 'expect' => 'array', 'last_run_at' => 'datetime'];
    }

    /**
     * Las pruebas del negocio, sin los casos sueltos.
     *
     * @return Builder<self>
     */
    public static function kept(): Builder
    {
        return self::query()->where('status', '!=', self::TRIAL);
    }

    /**
     * Lo que se verifica sin IA, con los valores por defecto.
     *
     * @return array{handoff: bool|null, procedure: string|null, tools: list<string>}
     */
    public function expectations(): array
    {
        $e = (array) ($this->expect ?? []);

        return [
            'handoff' => is_bool($e['handoff'] ?? null) ? $e['handoff'] : null,
            'procedure' => is_string($e['procedure'] ?? null) && $e['procedure'] !== '' ? $e['procedure'] : null,
            'tools' => array_values(array_filter(array_map('strval', (array) ($e['tools'] ?? [])), fn (string $t) => $t !== '')),
        ];
    }
}
