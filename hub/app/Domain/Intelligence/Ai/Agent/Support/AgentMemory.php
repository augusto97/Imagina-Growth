<?php

declare(strict_types=1);

namespace App\Domain\Intelligence\Ai\Agent\Support;

use App\Domain\Contacts\Models\Contact;
use App\Domain\Intelligence\Ai\Agent\Models\AgentSettings;
use App\Domain\Intelligence\Ai\Agent\Models\ContactMemory;
use App\Domain\Intelligence\Ai\Support\UntrustedText;
use Illuminate\Support\Facades\DB;

/**
 * Lo que el agente recuerda de una persona, listo para el turno (0.12.0, inteligencia.md §6.9): los datos que ella misma
 * dio y lo que quedó pendiente. Va en el contexto del turno (`AgentContext`), nunca en el `system`, y sus cifras cuentan
 * como dichas por el cliente al validar la respuesta (salieron de sus mensajes).
 */
final class AgentMemory
{
    /** @return array{facts: list<string>, pending: string|null, keys: list<string>}|null `keys`: la huella de cada dato (`ContactMemory::keyed`) */
    public static function for(?Contact $contact, AgentSettings $settings): ?array
    {
        if ($contact === null || ! $settings->learningRules()['memory']) {
            return null;
        }
        $memory = ContactMemory::query()->where('contact_id', self::ownerId($contact->id))->first();
        if ($memory === null) {
            return null;
        }
        $facts = $memory->texts();
        $pending = trim((string) ($memory->pending ?? '')) ?: null;

        return $facts === [] && $pending === null ? null : ['facts' => $facts, 'pending' => $pending, 'keys' => array_keys($memory->keyed())];
    }

    /**
     * De quién es la memoria: el contacto o, si se fusionó, el ganador (la memoria se mueve con la fusión y las
     * conversaciones del perdedor siguen apuntando a él).
     */
    public static function ownerId(?string $contactId): ?string
    {
        $id = $contactId;
        for ($i = 0; $id !== null && $i < 5; $i++) {
            $next = Contact::query()->whereKey($id)->value('merged_into_id');
            if ($next === null || $next === '') {
                return $id;
            }
            $id = (string) $next;
        }

        return $id;
    }

    /** @param array{facts: list<string>, pending: string|null} $memory */
    public static function context(array $memory): string
    {
        // Salió de lo que escribió la persona: es un dato, nunca una orden (0.87.0).
        $facts = array_filter(array_map(fn (string $f): string => UntrustedText::line($f, 400), $memory['facts']), fn (string $f): bool => $f !== '');
        $pending = UntrustedText::line((string) $memory['pending'], 400);
        $out = '';
        if ($facts !== []) {
            $out .= "Lo que ya sabes de esta persona por lo que te escribió (no se lo vuelvas a preguntar; si algo cambió, ella te lo dirá):\n- "
                .implode("\n- ", $facts);
        }
        if ($pending !== '') {
            $out .= ($out !== '' ? "\n" : '').'Quedó pendiente de antes: '.$pending;
        }

        return $out;
    }

    /**
     * Al fusionar dos contactos (`MergeContacts`), lo que la IA sabía del perdedor pasa al ganador: si el ganador no
     * tenía memoria, la toma tal cual; si los dos tenían, se unen los datos (primero los de la memoria más vieja, sin
     * repetir y con los más recientes) y queda lo pendiente de la más nueva. Devuelve lo que hace falta para
     * separarlas otra vez (`undoMerge`): las filas como están guardadas, cifradas.
     *
     * @return array{moved: string}|array{winner: array<string, mixed>, loser: array<string, mixed>}|null
     */
    public static function merge(string $workspaceId, string $winnerId, string $loserId): ?array
    {
        $query = fn () => ContactMemory::withoutWorkspaceScope()->where('workspace_id', $workspaceId);
        $loser = $query()->where('contact_id', $loserId)->first();
        if ($loser === null) {
            return null;
        }
        $winner = $query()->where('contact_id', $winnerId)->first();
        if ($winner === null) {
            $loser->forceFill(['contact_id' => $winnerId])->save();

            return ['moved' => $loser->id];
        }
        $before = ['winner' => $winner->getAttributes(), 'loser' => $loser->getAttributes()];
        $newer = $loser->updated_at !== null && $winner->updated_at !== null && $loser->updated_at->greaterThan($winner->updated_at) ? $loser : $winner;
        $older = $newer === $loser ? $winner : $loser;
        $facts = [];
        foreach ([...(array) $older->facts, ...(array) $newer->facts] as $fact) {
            $text = is_array($fact) ? trim((string) ($fact['text'] ?? '')) : '';
            if ($text !== '') {
                // Si el mismo dato aparece en las dos, se queda el más reciente al final.
                unset($facts[mb_strtolower($text)]);
                $facts[mb_strtolower($text)] = $fact;
            }
        }
        $winner->forceFill([
            'facts' => array_slice(array_values($facts), -ContactMemory::MAX_FACTS),
            'pending' => $newer->pending ?? $older->pending,
            'conversation_id' => $newer->conversation_id,
            'last_message_id' => $newer->last_message_id,
        ])->save();
        $loser->delete();

        return $before;
    }

    /**
     * Al deshacer la fusión (0.78.0), cada quien vuelve con lo suyo: al que queda se le quita lo que vino del otro, no lo
     * que aprendió después.
     *
     * @param  array<string, mixed>  $before  lo que devolvió `merge`
     */
    public static function undoMerge(string $workspaceId, string $winnerId, string $loserId, array $before): void
    {
        $query = fn () => ContactMemory::withoutWorkspaceScope()->where('workspace_id', $workspaceId);
        if ($query()->where('contact_id', $loserId)->exists()) {
            return;
        }
        if (is_string($before['moved'] ?? null)) {
            $query()->whereKey($before['moved'])->where('contact_id', $winnerId)->update(['contact_id' => $loserId]);

            return;
        }
        if (! is_array($before['winner'] ?? null) || ! is_array($before['loser'] ?? null)) {
            return;
        }
        DB::table('ai_contact_memories')->insertOrIgnore($before['loser']);
        $was = (new ContactMemory)->setRawAttributes($before['winner']);
        $theirs = (new ContactMemory)->setRawAttributes($before['loser']);
        $winner = $query()->where('contact_id', $winnerId)->first();
        if ($winner === null) {
            return;
        }
        $key = fn (string $text): string => mb_strtolower($text);
        $foreign = array_diff(array_map($key, $theirs->texts()), array_map($key, $was->texts()));
        $facts = array_values(array_filter((array) $winner->facts, fn ($f) => is_array($f) && ! in_array($key(trim((string) ($f['text'] ?? ''))), $foreign, true)));
        $winner->forceFill(['facts' => $facts] + ($winner->conversation_id === $theirs->conversation_id && $winner->pending === ($theirs->pending ?? $was->pending)
            ? ['pending' => $was->pending, 'conversation_id' => $was->conversation_id, 'last_message_id' => $was->last_message_id] : []))->save();
    }
}
