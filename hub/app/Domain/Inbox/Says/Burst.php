<?php

declare(strict_types=1);

namespace App\Domain\Inbox\Says;

use App\Domain\Contacts\Models\Contact;
use App\Domain\Intelligence\Ai\Support\PiiScrubber;
use App\Domain\Intelligence\Ai\Support\UntrustedText;
use App\Domain\Messaging\Models\Message;
use App\Domain\Messaging\Support\SharedContent;
use Carbon\CarbonInterface;

/**
 * Los mensajes seguidos de una persona, leídos juntos como los lee el agente (0.93.0): «hola», «compré ayer», «y llegó roto». Los corta una
 * respuesta del negocio o más de diez minutos sin escribir.
 */
final class Burst
{
    public const GAP_MINUTES = 10;

    private const MAX_MESSAGES = 12;

    /** Lo que se lee de una vez: alcanza para el mensaje más largo que deja mandar WhatsApp (4.096 letras) y lo de antes. */
    private const MAX_CHARS = 6000;

    private const CONTEXT_LINES = 3;

    private const CONTEXT_CHARS = 240;

    /**
     * @param  non-empty-list<Message>  $messages  todos, del más viejo al más nuevo
     * @param  list<array{id: string, text: string}>  $items  los que dicen algo
     */
    private function __construct(public readonly array $messages, public readonly array $items) {}

    /** Los mensajes seguidos entre los que está este: lo que escribió antes y lo que escribió después. */
    public static function around(Message $message): self
    {
        $chat = fn () => Message::query()->where('conversation_id', $message->conversation_id);
        $before = self::run($chat()->where('id', '<', $message->id)->orderByDesc('id')->limit(self::MAX_MESSAGES)->get()->all(), $message);
        $after = self::run($chat()->where('id', '>', $message->id)->orderBy('id')->limit(self::MAX_MESSAGES)->get()->all(), $message);
        $messages = [...array_reverse($before), $message, ...$after];
        $items = [];
        $letters = 0;
        foreach (array_reverse($messages) as $m) {
            $text = SaidText::of($m);
            if ($text === '' || ! Worth::says($text)) {
                continue;
            }
            $text = mb_substr($text, 0, self::MAX_CHARS);
            $letters += mb_strlen($text);
            if ($items !== [] && $letters > self::MAX_CHARS) {
                break;
            }
            $items[] = ['id' => $m->id, 'text' => $text];
        }

        return new self($messages, array_reverse($items));
    }

    /** Lo último que escribió una persona en cualquiera de sus chats desde esa hora; null si no ha escrito. */
    public static function lastOf(string $contactId, CarbonInterface $since): ?self
    {
        $last = Message::query()->where('contact_id', $contactId)->where('direction', 'in')->whereNotNull('conversation_id')
            ->where('created_at', '>=', $since)->orderByDesc('id')->first();

        return $last === null ? null : self::around($last);
    }

    /** El último que dice algo: con él se guarda lo que se leyó. */
    public function key(): ?string
    {
        return $this->items === [] ? null : $this->items[count($this->items) - 1]['id'];
    }

    public function newest(): Message
    {
        return $this->messages[count($this->messages) - 1];
    }

    /** @return list<string> */
    public function ids(): array
    {
        return array_map(fn (Message $m): string => $m->id, $this->messages);
    }

    /** ¿Hay una nota de voz o una foto que todavía se está entendiendo? */
    public function waiting(): bool
    {
        foreach ($this->messages as $m) {
            if (SaidText::waiting($m)) {
                return true;
            }
        }

        return false;
    }

    /** Lo que se le muestra a la IA, un mensaje por renglón y sin datos de contacto. */
    public function forAi(?Contact $contact): string
    {
        $lines = [];
        foreach ($this->items as $i => $item) {
            $lines[] = ($i + 1).'. '.self::line($item['text'], self::MAX_CHARS, $contact);
        }

        return implode("\n", $lines);
    }

    /** Lo último que se dijeron antes, para entender de qué habla («sí, ese»). '' si es lo primero. */
    public function before(?Contact $contact): string
    {
        $lines = [];
        $first = $this->messages[0];
        foreach (Message::query()->where('conversation_id', $first->conversation_id)->where('id', '<', $first->id)->where('created_at', '>=', $first->created_at?->copy()->subDay())
            ->orderByDesc('id')->limit(self::CONTEXT_LINES)->get()->reverse() as $m) {
            $text = $m->direction === 'in' ? SaidText::of($m) : SharedContent::forAi((array) $m->payload);
            if (trim($text) !== '') {
                $lines[] = ($m->direction === 'in' ? 'Cliente: ' : 'Negocio: ').self::line($text, self::CONTEXT_CHARS, $contact);
            }
        }

        return implode("\n", $lines);
    }

    private static function line(string $text, int $max, ?Contact $contact): string
    {
        $text = PiiScrubber::chat(UntrustedText::clean(mb_substr($text, 0, $max)), $contact);

        return trim((string) preg_replace('/\s+/u', ' ', $text));
    }

    /**
     * Los que siguen a ese mensaje sin que el negocio haya contestado en medio.
     *
     * @param  array<int, Message>  $rows
     * @return list<Message>
     */
    private static function run(array $rows, Message $from): array
    {
        $out = [];
        $at = $from->created_at;
        foreach ($rows as $row) {
            if ($row->direction !== 'in' || $row->created_at === null || $at === null || abs($row->created_at->diffInSeconds($at)) > self::GAP_MINUTES * 60) {
                break;
            }
            $out[] = $row;
            $at = $row->created_at;
        }

        return $out;
    }
}
