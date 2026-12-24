<?php

declare(strict_types=1);

namespace App\Domain\Intelligence\Ai\Agent\Models;

use App\Domain\Intelligence\Ai\Agent\Support\FrictionReplies;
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
 * Desde la 0.89.0 es también la lista de **lo que más frena** al agente (docs/diseno/se-mantiene-solo.md §6): `theme` es el nombre corto del
 * asunto y los chats en los que no lo supo son los turnos con `friction_id` = esta pregunta (`AgentFrictions`). De ellos guarda, sin datos de
 * nadie y cada uno con su turno, cómo lo preguntaron (`context.samples`) y qué respondió el equipo (`context.replies`).
 *
 * @property string $id
 * @property string $workspace_id
 * @property string $question
 * @property string|null $theme el nombre corto del asunto (0.89.0): se pone una vez y no cambia
 * @property array{why?: string, situation?: string, examples?: list<string>, team?: string, samples?: list<array{turn: string, text: string}>, replies?: list<array{turn: string, text: string}>}|null $context
 * @property string $kind
 * @property string $target
 * @property string|null $proposed_answer
 * @property string $status
 * @property string|null $answer
 * @property string|null $saved_as
 * @property string|null $result_id
 * @property string|null $check_run_id la última vez que se probó la respuesta con esos chats (0.89.0, `ai_agent_test_runs`)
 * @property array{gaps?: list<string>, turns?: list<string>, looked?: list<string>}|null $refs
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

    /** Cuántas preguntas de clientes y respuestas del equipo guarda de sus chats. */
    private const KEPT_TEXTS = 8;

    protected $table = 'ai_agent_questions';

    protected $fillable = ['workspace_id', 'question', 'theme', 'context', 'kind', 'target', 'proposed_answer', 'status', 'answer', 'saved_as', 'result_id',
        'refs', 'asks', 'origin', 'question_hash', 'answered_by', 'answered_at', 'check_run_id'];

    protected function casts(): array
    {
        return [
            'question' => 'encrypted', 'theme' => 'encrypted', 'context' => 'encrypted:array', 'proposed_answer' => 'encrypted', 'answer' => 'encrypted',
            'refs' => 'array', 'asks' => 'integer', 'answered_at' => 'datetime',
        ];
    }

    /**
     * Al borrar los datos de un contacto: las preguntas que salieron de sus turnos pierden cómo lo preguntó, lo que le
     * respondió el equipo y la respuesta sugerida (la pregunta y la respuesta del dueño quedan). Lo que se guardó con su turno (0.89.0) sale
     * solo, y la sugerencia se vuelve a armar con lo que respondió el equipo a los demás. Devuelve cuántas cambió.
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
                $changed += $q->forget($gone) ? 1 : 0;
            }
        });

        return $changed;
    }

    /** La pregunta como la hace un cliente («¿Cuánto se demora el envío?»), si la tiene. */
    public function situation(): string
    {
        return trim((string) (($this->context ?? [])['situation'] ?? ''));
    }

    /**
     * Lo que guarda de sus chats (0.89.0): cómo lo preguntaron (`samples`) o lo que respondió el equipo (`replies`).
     *
     * @return array<string, string> por turno
     */
    public function textsOf(string $key): array
    {
        $out = [];
        foreach ((array) (($this->context ?? [])[$key] ?? []) as $row) {
            if (is_array($row)) {
                $out[(string) ($row['turn'] ?? '')] = (string) ($row['text'] ?? '');
            }
        }

        return $out;
    }

    /**
     * Guarda los más nuevos, cada uno con el turno del que salió: al borrar los datos de esa persona se va con él (`forgetTurns`).
     *
     * @param  array<string, string>  $texts  por turno
     */
    public function keepTexts(string $key, array $texts): void
    {
        krsort($texts);
        $rows = [];
        foreach (array_slice($texts, 0, self::KEPT_TEXTS, true) as $turn => $text) {
            $rows[] = ['turn' => (string) $turn, 'text' => $text];
        }
        $this->forceFill(['context' => [$key => $rows] + (array) ($this->context ?? [])]);
    }

    /** @param array<string, int> $gone turnos que se borraron */
    private function forget(array $gone): bool
    {
        $context = (array) ($this->context ?? []);
        $refs = (array) ($this->refs ?? []);
        $lost = [];
        foreach (['samples', 'replies'] as $key) {
            $rows = (array) ($context[$key] ?? []);
            $kept = array_values(array_filter($rows, fn (mixed $row): bool => is_array($row) && ! isset($gone[(string) ($row['turn'] ?? '')])));
            if (count($kept) !== count($rows)) {
                $context[$key] = $kept;
                $lost[$key] = true;
            }
        }
        foreach (['turns', 'looked'] as $key) {
            $ids = array_values(array_map('strval', (array) ($refs[$key] ?? [])));
            $kept = array_values(array_filter($ids, fn (string $id): bool => ! isset($gone[$id])));
            if (count($kept) !== count($ids)) {
                $refs[$key] = $kept;
                $lost[$key] = true;
            }
        }
        if ($lost === []) {
            return false;
        }
        if (isset($lost['turns'])) {
            unset($context['examples'], $context['team']);
        }
        $this->forceFill(['context' => $context !== [] ? $context : null, 'refs' => $refs]);
        // La sugerencia salía de lo que se borró: se arma otra vez con lo que respondió el equipo a los demás.
        if (isset($lost['turns']) || isset($lost['replies'])) {
            $this->proposed_answer = null;
            $this->suggestFromReplies();
        }

        return $this->save();
    }

    /**
     * Las respuestas distintas que dio el equipo en esos chats (0.89.0), con cuántas veces.
     *
     * @return list<array{text: string, times: int}>
     */
    public function replyGroups(): array
    {
        return FrictionReplies::groups(array_values($this->textsOf('replies')));
    }

    /** La respuesta sugerida sale de lo que respondió el equipo: si dijo cosas distintas, ninguna; una que ya traía la pregunta se queda si nadie la contradice. */
    public function suggestFromReplies(): void
    {
        $groups = $this->replyGroups();
        if ($groups !== []) {
            $this->proposed_answer = count($groups) > 1 ? null : ($this->origin !== 'friction' ? $this->proposed_answer : null) ?? $groups[0]['text'];
        }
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
