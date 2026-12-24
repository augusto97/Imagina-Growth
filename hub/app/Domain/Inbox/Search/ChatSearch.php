<?php

declare(strict_types=1);

namespace App\Domain\Inbox\Search;

use App\Domain\Inbox\Erase\ErasedFile;
use App\Domain\Inbox\Models\ConversationNote;
use App\Domain\Inbox\Support\InboxCursor;
use App\Domain\Messaging\Models\Conversation;
use App\Domain\Messaging\Models\Message;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;

/**
 * «Buscar en este chat» (0.88.0, docs/diseno/equipo-en-orden.md §8.3): los mensajes, las notas, los nombres de los archivos y lo que se
 * entendió de audios y fotos que tienen lo que se busca, de lo más nuevo a lo más viejo.
 *
 * Los mensajes van cifrados, así que la base no puede buscar en ellos: se leen por tandas y se comparan aquí, sin guardar ni registrar lo
 * que se busca ni lo que se lee. Para no demorarse en un chat de años, para en `MESSAGES` mensajes (o antes, si va lento) y dice hasta qué
 * fecha buscó y desde dónde seguir. Devuelve solo los identificadores: el texto ya lo tiene la pantalla o lo pide con los permisos del chat.
 */
final class ChatSearch
{
    public const MESSAGES = 5000;

    public const BATCH = 500;

    /** Con tantos resultados nadie los recorre uno por uno: el resto, con «Buscar más atrás». */
    private const HITS = 500;

    private const NOTES = 1000;

    private const SECONDS = 3.0;

    public function __construct(private readonly int $messages = self::MESSAGES, private readonly int $batch = self::BATCH) {}

    /**
     * @param  array{at: CarbonImmutable|null, id: string|null}|null  $before  desde dónde seguir (`next` de la vez anterior)
     * @return array{hits: list<string>, until: string|null, next: string|null} `until` y `next`, si queda algo más viejo sin leer
     */
    public function find(Conversation $c, SearchTerm $term, ?array $before = null): array
    {
        $started = microtime(true);
        $found = [];
        $read = 0;
        $last = null;
        $cursor = $before;
        do {
            $query = Message::query()->where('conversation_id', $c->id);
            if ($cursor !== null) {
                InboxCursor::after($query, $cursor, 'created_at');
            }
            $rows = $query->orderByDesc('created_at')->orderByDesc('id')->limit($this->batch + 1)->get(['id', 'workspace_id', 'payload', 'created_at']);
            $more = $rows->count() > $this->batch;
            foreach ($rows->take($this->batch) as $message) {
                $last = $message;
                $read++;
                // Uno que no se pueda leer no tumba la búsqueda.
                if ($term->in(rescue(fn (): string => self::readable((array) $message->payload), '', false))) {
                    $found[] = [$message->created_at, $message->publicId()];
                }
            }
            $cursor = $last !== null ? ['at' => $last->created_at?->toImmutable(), 'id' => $last->id] : null;
        } while ($more && $read < $this->messages && count($found) < self::HITS && microtime(true) - $started < self::SECONDS);

        // Las notas de ese mismo tramo.
        $notes = ConversationNote::query()->where('conversation_id', $c->id)
            ->when($more && $last !== null, fn ($q) => $q->where('created_at', '>=', $last?->created_at))
            ->when($before !== null, fn ($q) => $q->where('created_at', '<', $before['at'] ?? null))
            ->latest()->orderByDesc('id')->limit(self::NOTES)->get(['id', 'workspace_id', 'body', 'created_at']);
        foreach ($notes as $note) {
            if ($term->in(rescue(fn (): string => (string) $note->body, '', false))) {
                $found[] = [$note->created_at, $note->publicId()];
            }
        }
        usort($found, fn (array $a, array $b): int => self::time($b[0]) <=> self::time($a[0]));

        return ['hits' => array_column($found, 1), 'until' => $more ? $last?->created_at?->toIso8601String() : null,
            'next' => $more && $last !== null ? InboxCursor::encode($last->created_at, $last->publicId()) : null];
    }

    /**
     * Lo que se lee en la burbuja de un mensaje, en un solo texto. Lo que el cliente eliminó o el equipo borró no está.
     *
     * @param  array<string, mixed>  $payload
     */
    private static function readable(array $payload): string
    {
        if (! empty($payload['revoked'])) {
            return '';
        }
        $texts = [$payload['text'] ?? null];
        if (! ErasedFile::gone($payload)) {
            $texts[] = $payload['media']['filename'] ?? null;
            $texts[] = $payload['transcript']['text'] ?? null;
            $texts[] = $payload['vision']['description'] ?? null;
            array_push($texts, ...self::fields($payload['vision']['receipt'] ?? null, ['amount', 'reference', 'bank']));
        }
        array_push($texts, ...self::fields($payload['location'] ?? null, ['name', 'address']));
        foreach (is_array($payload['contacts'] ?? null) ? $payload['contacts'] : [] as $contact) {
            array_push($texts, ...self::fields($contact, ['name', 'company', 'email']), ...array_values(is_array($contact['phones'] ?? null) ? $contact['phones'] : []));
        }
        foreach (is_array($payload['order']['items'] ?? null) ? $payload['order']['items'] : [] as $item) {
            array_push($texts, ...self::fields($item, ['name']));
        }

        // El punto separa: dos números seguidos de sitios distintos no se leen como uno.
        return implode(' · ', array_filter($texts, fn (mixed $v): bool => is_string($v) && $v !== ''));
    }

    /**
     * @param  list<string>  $keys
     * @return list<mixed>
     */
    private static function fields(mixed $values, array $keys): array
    {
        return is_array($values) ? array_map(fn (string $key): mixed => $values[$key] ?? null, $keys) : [];
    }

    private static function time(?CarbonInterface $at): int
    {
        return $at?->getTimestamp() ?? 0;
    }
}
