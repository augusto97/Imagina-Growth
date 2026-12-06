<?php

declare(strict_types=1);

namespace App\Domain\Inbox\Support;

use App\Domain\Inbox\Models\ConversationNote;
use App\Domain\Messaging\Models\Conversation;
use Illuminate\Support\Collection;

/**
 * «Instrucción para la IA» en un chat (0.16.0, inteligencia.md §6.13): una nota del equipo marcada `for_ai` que el agente
 * lee en el contexto del turno de ese chat (nunca en el system en caché). Manda sobre las instrucciones generales y nunca
 * sobre las reglas que no se rompen; sus cifras cuentan como hechos de `ReplyGuard`. Vale hasta que alguien la quita o se
 * cierra el chat (`ai_cleared_at`); la nota sigue en la historia.
 */
final class ChatInstructions
{
    public const MAX_CHARS = 500;

    /** Las que valen a la vez (las más nuevas). */
    public const MAX_ACTIVE = 3;

    /** @return Collection<int, ConversationNote> las activas, de la más vieja a la más nueva */
    public static function active(Conversation $conversation): Collection
    {
        return ConversationNote::query()->where('conversation_id', $conversation->id)->where('for_ai', true)->whereNull('ai_cleared_at')
            ->orderByDesc('created_at')->orderByDesc('id')->limit(self::MAX_ACTIVE)->get()->reverse()->values();
    }

    /** @return list<string> */
    public static function texts(Conversation $conversation): array
    {
        return array_values(self::active($conversation)->map(fn (ConversationNote $n) => mb_substr(trim((string) $n->body), 0, self::MAX_CHARS))
            ->filter(fn (string $t) => $t !== '')->all());
    }

    /** Deja de valer: una (la que se quitó) o todas (al cerrar el chat). Devuelve cuántas quitó. */
    public static function clear(Conversation $conversation, ?string $noteId = null): int
    {
        return ConversationNote::query()->where('conversation_id', $conversation->id)->where('for_ai', true)->whereNull('ai_cleared_at')
            ->when($noteId !== null, fn ($q) => $q->whereKey($noteId))
            ->update(['ai_cleared_at' => now()]);
    }

    /**
     * Al cerrar el chat dejan de valer todas; devuelve los ids de las que quitó para que «Deshacer» las devuelva
     * (`restore`) y el chat quede como estaba (0.20.0).
     *
     * @return list<string>
     */
    public static function clearOnClose(Conversation $conversation): array
    {
        $ids = array_values(ConversationNote::query()->where('conversation_id', $conversation->id)->where('for_ai', true)->whereNull('ai_cleared_at')
            ->pluck('id')->map(fn ($id) => (string) $id)->all());
        if ($ids !== []) {
            ConversationNote::query()->whereIn('id', $ids)->update(['ai_cleared_at' => now()]);
        }

        return $ids;
    }

    /**
     * Vuelven a valer las que quitó el cierre que se deshizo, solo de este chat y solo las que siguen quitadas.
     *
     * @param  array<int|string, mixed>  $ids
     */
    public static function restore(Conversation $conversation, array $ids): int
    {
        $ids = array_values(array_filter($ids, fn ($id) => is_string($id) && $id !== ''));
        if ($ids === []) {
            return 0;
        }

        return ConversationNote::query()->where('conversation_id', $conversation->id)->where('for_ai', true)->whereNotNull('ai_cleared_at')
            ->whereIn('id', $ids)->update(['ai_cleared_at' => null]);
    }
}
