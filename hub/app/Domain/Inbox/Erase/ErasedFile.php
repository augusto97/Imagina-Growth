<?php

declare(strict_types=1);

namespace App\Domain\Inbox\Erase;

/**
 * La constancia de un archivo del cliente que alguien del equipo borró del chat (0.88.0, docs/diseno/equipo-en-orden.md §8.2). Queda en
 * `messages.payload.erased` en lugar del contenido: qué era, por qué se borró, quién (`by`, el id de la persona) y cuándo; `note`, lo que
 * escribió con «Otro motivo», y `text`, si además se borró lo que el cliente escribió junto al archivo. **La** regla de cómo se dice: la
 * usan la bandeja, los avisos, la API y lo que lee la IA (que así sabe que ya lo mandó y no se lo vuelve a pedir).
 *
 * @phpstan-type Erased array{what: string, reason: string, by: string, at: string, note?: string, text?: true}
 */
final class ErasedFile
{
    /** Por qué se borra, en el orden en que se ofrecen. */
    public const REASONS = ['id_document', 'card', 'private_photo', 'mistake', 'other'];

    public const NOTE_MAX = 80;

    private const KINDS = ['image', 'audio', 'video', 'document', 'sticker'];

    /**
     * @param  array<string, mixed>  $payload
     * @return Erased|null
     */
    public static function of(array $payload): ?array
    {
        $erased = $payload['erased'] ?? null;
        if (! is_array($erased)) {
            return null;
        }
        $line = fn (string $key): string => is_string($erased[$key] ?? null) ? $erased[$key] : '';

        return ['what' => $line('what'), 'reason' => $line('reason'), 'by' => $line('by'), 'at' => $line('at')]
            + ($line('note') !== '' ? ['note' => $line('note')] : []) + (($erased['text'] ?? false) === true ? ['text' => true] : []);
    }

    /**
     * ¿Ya no se guarda nada de lo que traía ese mensaje? Lo borró el equipo o lo eliminó quien lo mandó: lo que se estaba bajando o
     * leyendo en ese momento no vuelve a escribirse.
     *
     * @param  array<string, mixed>  $payload
     */
    public static function gone(array $payload): bool
    {
        return ! empty($payload['revoked']) || is_array($payload['erased'] ?? null);
    }

    /**
     * Qué clase de archivo es: `image`, `audio`, `video`, `document`, `sticker` o `file` (algo que compartió por Instagram o Messenger).
     *
     * @param  array<string, mixed>  $payload
     */
    public static function kind(array $payload): string
    {
        $type = $payload['type'] ?? null;

        return is_string($type) && in_array($type, self::KINDS, true) ? $type : 'file';
    }

    /** «una foto», «un documento»… */
    public static function what(string $kind): string
    {
        return (string) match ($kind) {
            'image' => __('una foto'),
            'audio' => __('una nota de voz'),
            'video' => __('un video'),
            'document' => __('un documento'),
            'sticker' => __('un sticker'),
            default => __('un archivo'),
        };
    }

    public static function reason(string $reason): string
    {
        return (string) match ($reason) {
            'id_document' => __('documento de identidad'),
            'card' => __('tarjeta o datos del banco'),
            'private_photo' => __('foto privada'),
            'mistake' => __('llegó por error'),
            default => __('otro motivo'),
        };
    }

    /**
     * Lo que lee la IA en su lugar: qué mandó y que ya no se puede ver.
     *
     * @param  array<string, mixed>  $payload
     */
    public static function line(array $payload): ?string
    {
        $erased = self::of($payload);

        return $erased !== null ? '['.__('Envió :what y el equipo lo borró del chat por privacidad: :reason', ['what' => self::what($erased['what']), 'reason' => self::reason($erased['reason'])]).']' : null;
    }
}
