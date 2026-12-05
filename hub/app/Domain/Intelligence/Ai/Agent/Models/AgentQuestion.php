<?php

declare(strict_types=1);

namespace App\Domain\Intelligence\Ai\Agent\Models;

use App\Support\Ids\HasPrefixedUlid;
use App\Support\Tenancy\BelongsToWorkspace;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * Algo que el agente con IA le pregunta al dueño para mejorar (0.13.0, inteligencia.md §6.10).
 *
 * - `kind`: `unknown` (los clientes lo preguntan y no lo sabe), `confirm` (lo respondió con duda o lo respondió el
 *   equipo y quiere confirmarlo), `behavior` (cómo actuar en una situación) o `profile` (falta en la ficha).
 * - `target`: dónde queda la respuesta: `faq` (pregunta frecuente de «Lo que sabe»), `lesson` (una regla que sigue
 *   siempre) o `profile:<clave>` (esa parte de la ficha). El dueño puede elegir otro al responder (`saved_as`), o
 *   `handoff`: «que lo atienda mi equipo».
 * - `context`: por qué lo pregunta (`why`), la situación de una regla (`situation`) y cómo lo preguntaron los clientes
 * (`examples`, sin datos de ellos) y lo que respondió el equipo (`team`).
 * - `refs`: las preguntas sin responder (`gaps`) y los turnos (`turns`) de los que salió; no se vuelven a usar.
 *
 * @property string $id
 * @property string $workspace_id
 * @property string $question
 * @property array{why?: string, situation?: string, examples?: list<string>, team?: string}|null $context
 * @property string $kind
 * @property string $target
 * @property string|null $proposed_answer
 * @property string $status
 * @property string|null $answer
 * @property string|null $saved_as
 * @property string|null $result_id
 * @property array{gaps?: list<string>, turns?: list<string>}|null $refs
 * @property int $asks
 * @property string $origin
 * @property string $question_hash
 * @property string|null $answered_by
 * @property Carbon|null $answered_at
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 */
class AgentQuestion extends Model
{
    use BelongsToWorkspace, HasPrefixedUlid;

    public const ID_PREFIX = 'aqs';

    public const KINDS = ['unknown', 'confirm', 'behavior', 'profile'];

    public const STATUSES = ['pending', 'answered', 'dismissed'];

    /** Dónde puede quedar la respuesta. */
    public const SAVE_AS = ['faq', 'lesson', 'profile', 'handoff'];

    public const MAX_CHARS = 300;

    protected $table = 'ai_agent_questions';

    protected $fillable = ['workspace_id', 'question', 'context', 'kind', 'target', 'proposed_answer', 'status', 'answer', 'saved_as', 'result_id',
        'refs', 'asks', 'origin', 'question_hash', 'answered_by', 'answered_at'];

    protected function casts(): array
    {
        return [
            'question' => 'encrypted', 'context' => 'encrypted:array', 'proposed_answer' => 'encrypted', 'answer' => 'encrypted',
            'refs' => 'array', 'asks' => 'integer', 'answered_at' => 'datetime',
        ];
    }

    /**
     * Al borrar los datos de un contacto: las preguntas que salieron de sus turnos pierden cómo lo preguntó, lo que le
     * respondió el equipo y la respuesta sugerida (la pregunta y la respuesta del dueño quedan). Devuelve cuántas cambió.
     *
     * @param  list<string>  $turnIds
     */
    public static function forgetTurns(string $workspaceId, array $turnIds): int
    {
        if ($turnIds === []) {
            return 0;
        }
        $gone = array_flip($turnIds);
        $changed = 0;
        static::withoutWorkspaceScope()->where('workspace_id', $workspaceId)->whereNotNull('refs')->chunkById(200, function ($rows) use ($gone, &$changed): void {
            foreach ($rows as $q) {
                /** @var self $q */
                $turns = array_values(array_map('strval', (array) ($q->refs['turns'] ?? [])));
                $kept = array_values(array_filter($turns, fn (string $id) => ! isset($gone[$id])));
                if (count($kept) === count($turns)) {
                    continue;
                }
                $context = array_diff_key((array) ($q->context ?? []), array_flip(['examples', 'team']));
                $q->forceFill([
                    'context' => $context !== [] ? $context : null, 'proposed_answer' => null,
                    'refs' => array_merge((array) $q->refs, ['turns' => $kept]),
                ])->save();
                $changed++;
            }
        });

        return $changed;
    }

    /** La parte de la ficha a la que apunta (`profile:<clave>`), si apunta a una. */
    public function profileKey(): ?string
    {
        if (! str_starts_with($this->target, 'profile:')) {
            return null;
        }
        $key = substr($this->target, 8);

        return in_array($key, AgentSettings::PROFILE_KEYS, true) ? $key : null;
    }
}
