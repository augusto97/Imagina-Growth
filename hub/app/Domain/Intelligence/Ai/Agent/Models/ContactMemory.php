<?php

declare(strict_types=1);

namespace App\Domain\Intelligence\Ai\Agent\Models;

use App\Support\Ids\HasPrefixedUlid;
use App\Support\Tenancy\BelongsToWorkspace;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * Lo que el agente con IA sabe de una persona por lo que ella misma escribió (0.12.0, inteligencia.md §6.9): qué
 * necesita, qué ya respondió, sus preferencias, y lo que quedó pendiente en la conversación. Lo llena
 * `UpdateContactMemory` después de que la IA conversa y lo lee `AgentContext` en cada turno, también en otra conversación
 * días después: así no vuelve a preguntar lo que ya le dijeron. Cifrado; uno por contacto.
 *
 * @property string $id
 * @property string $workspace_id
 * @property string $contact_id
 * @property list<array{text: string, quote: string}> $facts
 * @property string|null $pending
 * @property string|null $conversation_id
 * @property string|null $last_message_id
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 */
class ContactMemory extends Model
{
    use BelongsToWorkspace, HasPrefixedUlid;

    public const ID_PREFIX = 'acm';

    /** Cuántos datos recuerda de una persona (los más recientes ganan). */
    public const MAX_FACTS = 12;

    /** El largo de cada dato y de lo pendiente. */
    public const FACT_CHARS = 160;

    protected $table = 'ai_contact_memories';

    protected $fillable = ['workspace_id', 'contact_id', 'facts', 'pending', 'conversation_id', 'last_message_id'];

    protected function casts(): array
    {
        return ['facts' => 'encrypted:array', 'pending' => 'encrypted'];
    }

    /** @return list<string> los datos, en orden */
    public function texts(): array
    {
        return array_values(array_filter(array_map(fn ($f) => is_array($f) ? trim((string) ($f['text'] ?? '')) : '', (array) $this->facts), fn (string $t) => $t !== ''));
    }

    /**
     * Cada dato con una huella que no dice nada (0.87.0, `ReplyBasis`): sale de la frase que lo respalda, que no cambia cuando la IA
     * vuelve a ordenar lo que sabe.
     *
     * @return array<string, string> huella → dato
     */
    public function keyed(): array
    {
        $out = [];
        foreach ((array) $this->facts as $fact) {
            $text = is_array($fact) ? trim((string) ($fact['text'] ?? '')) : '';
            if ($text !== '') {
                $out['m'.substr(hash('sha256', $this->workspace_id.'|'.mb_strtolower(trim((string) ($fact['quote'] ?? '')) ?: $text)), 0, 15)] = $text;
            }
        }

        return $out;
    }
}
