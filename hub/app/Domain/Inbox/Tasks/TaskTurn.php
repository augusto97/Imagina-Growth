<?php

declare(strict_types=1);

namespace App\Domain\Inbox\Tasks;

/**
 * Lo que sigue en una acción del chat (0.79.0): preguntar algo, repetirlo porque no se entendió, o terminar. Lo deciden
 * `BookingTask` y `QuestionsTask`; lo manda y lo guarda `AdvanceChatTask` (el primero, `StartChatTask`).
 */
final readonly class TaskTurn
{
    /**
     * @param  'ask'|'unclear'|'end'|'person'|'quiet'  $kind
     * @param  array<string, mixed>|null  $interactive  botones o lista (WhatsAppInteractive) con el texto como cuerpo
     * @param  array<string, mixed>  $data  lo que lleva la acción
     * @param  string|null  $reason  con `end`, uno de `ChatTask::END_REASONS`
     */
    private function __construct(
        public string $kind,
        public ?string $text,
        public ?array $interactive,
        public ?string $step,
        public array $data,
        public ?string $reason = null,
    ) {}

    /**
     * @param  array<string, mixed>|null  $interactive
     * @param  array<string, mixed>  $data
     */
    public static function ask(string $text, ?array $interactive, string $step, array $data): self
    {
        return new self('ask', $text, $interactive, $step, $data);
    }

    /**
     * No se entendió: se repite una vez. A la segunda seguida, sigue una persona y este texto no sale.
     *
     * @param  array<string, mixed>|null  $interactive
     * @param  array<string, mixed>  $data
     */
    public static function unclear(string $text, ?array $interactive, array $data): self
    {
        return new self('unclear', $text, $interactive, null, $data);
    }

    /**
     * @param  array<string, mixed>  $data
     * @param  string|null  $text  la despedida; null: la que corresponde al motivo
     */
    public static function end(string $reason, array $data, ?string $text = null): self
    {
        return new self('end', $text, null, null, $data, $reason);
    }

    /**
     * No se puede seguir (ya no hay horarios): se le dice y el chat pasa a una persona.
     *
     * @param  array<string, mixed>  $data
     */
    public static function person(string $text, array $data): self
    {
        return new self('person', $text, null, null, $data);
    }

    /**
     * No hay nada que decirle: corrigió una respuesta de antes o ya la atendió otro (un toque en un horario).
     *
     * @param  array<string, mixed>  $data
     */
    public static function quiet(array $data): self
    {
        return new self('quiet', null, null, null, $data);
    }
}
