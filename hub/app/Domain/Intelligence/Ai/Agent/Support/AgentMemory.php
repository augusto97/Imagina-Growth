<?php

declare(strict_types=1);

namespace App\Domain\Intelligence\Ai\Agent\Support;

use App\Domain\Contacts\Models\Contact;
use App\Domain\Intelligence\Ai\Agent\Models\AgentSettings;
use App\Domain\Intelligence\Ai\Agent\Models\ContactMemory;

/**
 * Lo que el agente recuerda de una persona, listo para el turno (0.12.0, inteligencia.md §6.9): los datos que ella misma
 * dio y lo que quedó pendiente. Va en el contexto del turno (`AgentContext`), nunca en el `system`, y sus cifras cuentan
 * como dichas por el cliente al validar la respuesta (salieron de sus mensajes).
 */
final class AgentMemory
{
    /** @return array{facts: list<string>, pending: string|null}|null */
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

        return $facts === [] && $pending === null ? null : ['facts' => $facts, 'pending' => $pending];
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
        $out = '';
        if ($memory['facts'] !== []) {
            $out .= "Lo que ya sabes de esta persona por lo que te escribió (no se lo vuelvas a preguntar; si algo cambió, ella te lo dirá):\n- "
                .implode("\n- ", $memory['facts']);
        }
        if ($memory['pending'] !== null) {
            $out .= ($out !== '' ? "\n" : '').'Quedó pendiente de antes: '.$memory['pending'];
        }

        return $out;
    }

    /**
     * Al fusionar dos contactos (`MergeContacts`), lo que la IA sabía del perdedor pasa al ganador: si el ganador no
     * tenía memoria, la toma tal cual; si los dos tenían, se unen los datos (primero los de la memoria más vieja, sin
     * repetir y con los más recientes) y queda lo pendiente de la más nueva. Revertir la fusión no la separa.
     */
    public static function merge(string $workspaceId, string $winnerId, string $loserId): void
    {
        $query = fn () => ContactMemory::withoutWorkspaceScope()->where('workspace_id', $workspaceId);
        $loser = $query()->where('contact_id', $loserId)->first();
        if ($loser === null) {
            return;
        }
        $winner = $query()->where('contact_id', $winnerId)->first();
        if ($winner === null) {
            $loser->forceFill(['contact_id' => $winnerId])->save();

            return;
        }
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
    }
}
