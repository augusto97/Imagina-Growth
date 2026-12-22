<?php

declare(strict_types=1);

namespace App\Domain\Inbox\Tasks;

use App\Domain\Bookings\Chat\ChatBookingIds;
use App\Domain\Inbox\Models\ChatTask;
use App\Domain\Messaging\Models\Message;
use App\Domain\Messaging\Support\SharedContent;

/**
 * Lo que respondió la persona, junto (0.79.0): dos mensajes seguidos son una respuesta. Una opción tocada manda sobre lo
 * escrito; de una nota de voz vale su transcripción.
 */
final readonly class TaskReply
{
    /**
     * @param  Message  $last  el último mensaje
     * @param  array{step: string, option: string}|null  $tap  la opción de esta acción que tocó
     * @param  string|null  $shared  lo que mandó sin texto: «Mandó una foto»
     * @param  bool  $unheard  solo mandó una nota de voz que no se pudo escuchar
     */
    private function __construct(public Message $last, public ?array $tap, public string $text, public ?string $shared, public bool $unheard) {}

    /** @param non-empty-list<Message> $messages del más viejo al más nuevo */
    public static function of(ChatTask $task, array $messages): self
    {
        $tap = null;
        $texts = [];
        $shared = null;
        $unheard = false;
        foreach ($messages as $message) {
            $payload = (array) $message->payload;
            $button = is_string($payload['button_payload'] ?? null) ? $payload['button_payload'] : null;
            if ($button !== null) {
                $choice = ChatBookingIds::parseTask($button);
                $tap = $choice !== null && $choice['task'] === $task->id ? ['step' => $choice['step'], 'option' => $choice['option']] : $tap;

                continue;
            }
            $text = trim(is_string($payload['text'] ?? null) ? $payload['text'] : '');
            $text = $text !== '' ? $text : trim((string) SharedContent::heard($payload));
            if ($text !== '') {
                $texts[] = $text;

                continue;
            }
            $type = (string) ($payload['type'] ?? '');
            $unheard = $unheard || $type === 'audio';
            $shared = match ($type) {
                'image' => (string) __('Mandó una foto'),
                'video' => (string) __('Mandó un video'),
                'document' => (string) __('Mandó un archivo'),
                'location', 'contacts', 'order' => trim(SharedContent::describe($payload), '[]'),
                default => $shared,
            };
        }

        return new self($messages[count($messages) - 1], $tap, mb_substr(implode("\n", $texts), 0, 2000), $shared, $unheard && $texts === [] && $shared === null && $tap === null);
    }
}
