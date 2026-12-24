<?php

declare(strict_types=1);

namespace App\Domain\Messaging\Support;

use Illuminate\Support\Str;

/**
 * **La** regla de qué texto da de baja (0.75.0, decisión del dueño; cumplimiento.md §5.1): solo una frase clara («baja»,
 * «quiero darme de baja», «no me envíen más mensajes»). Una dudosa («no más», «para», «cancelar») no: puede ser la respuesta a
 * otra cosa, y dar de baja a quien no lo pidió es perder un cliente sin que nadie se entere. La contesta la IA o una persona.
 * Sirve igual para WhatsApp, SMS, Messenger, Instagram y el historial de la app de WhatsApp Business.
 */
final class OptOutWords
{
    /** Más largo que esto ya es una conversación, no un pedido de baja. */
    private const MAX_WORDS = 12;

    private const DOUBTFUL_MAX_WORDS = 6;

    /**
     * Lo que puede acompañar a una frase clara sin cambiarla («hola, quiero darme de baja de sus promociones»). Con cualquier
     * otra palabra («darme de baja del gimnasio», «no me escriban hoy») deja de ser clara.
     */
    private const FILLER = ['hola', 'buenas', 'buenos', 'dias', 'tardes', 'noches', 'por', 'favor', 'porfa', 'porfavor', 'gracias', 'muchas', 'ok', 'ya',
        'yo', 'quiero', 'quisiera', 'deseo', 'necesito', 'solicito', 'pido', 'pueden', 'puede', 'puedes', 'podrian', 'podria', 'me', 'mi', 'a', 'al', 'aqui',
        'de', 'del', 'la', 'las', 'el', 'los', 'lo', 'sus', 'su', 'tus', 'tu', 'esta', 'este', 'estos', 'estas', 'esto', 'lista', 'listas', 'mensajes', 'mensaje',
        'promociones', 'promocion', 'publicidad', 'ofertas', 'whatsapp', 'sms', 'correo', 'correos', 'boletin', 'numero', 'mas', 'nunca', 'y', 'que', 'ustedes', 'usted'];

    /** La frase clara de baja que trae el texto, normalizada, o null. */
    public static function clear(?string $text): ?string
    {
        $said = self::normalize($text);
        if ($said === '') {
            return null;
        }
        $phrases = (array) config('igr-messaging.unsubscribe_keywords');
        $bare = self::withoutCourtesy($said);
        if (in_array($bare, $phrases, true)) {
            return $bare;
        }
        if (str_word_count($said) > self::MAX_WORDS) {
            return null;
        }
        foreach ($phrases as $phrase) {
            // Dentro de otra frase solo cuentan las de varias palabras: «baja» suelta también es una talla o una velocidad.
            if (str_word_count((string) $phrase) >= 3 && str_contains(" {$said} ", " {$phrase} ")
                && array_diff(explode(' ', trim(str_replace(" {$phrase} ", ' ', " {$said} "))), [...self::FILLER, '']) === []) {
                return (string) $phrase;
            }
        }

        return null;
    }

    /** ¿Puede querer decir que no quiere más mensajes, pero no está claro? */
    public static function doubtful(?string $text): bool
    {
        if (self::vague($text)) {
            return true;
        }
        $said = self::normalize($text);

        // Una frase clara con algo más que la cambia: «quiero darme de baja del plan», «no me escriban hoy».
        return self::clear($text) === null && str_word_count($said) <= self::MAX_WORDS && collect((array) config('igr-messaging.unsubscribe_keywords'))
            ->contains(fn (string $phrase) => str_word_count($phrase) >= 3 && str_contains(" {$said} ", " {$phrase} "));
    }

    /** Las dudosas sueltas («no más», «para», «cancelar», «no más, gracias»): no dan de baja aunque el modelo las lea así. */
    public static function vague(?string $text): bool
    {
        $said = self::normalize($text);
        if ($said === '' || self::clear($text) !== null || str_word_count($said) > self::DOUBTFUL_MAX_WORDS) {
            return false;
        }
        $bare = self::withoutCourtesy($said);

        return in_array($bare, (array) config('igr-messaging.unsubscribe_doubtful'), true) || str_starts_with($bare.' ', 'no mas ');
    }

    /** Minúsculas, sin tildes ni signos y con un solo espacio. */
    private static function normalize(?string $text): string
    {
        return trim((string) preg_replace('/\s+/', ' ', (string) preg_replace('/[^a-z0-9 ]+/', ' ', strtolower(Str::ascii((string) $text)))));
    }

    private static function withoutCourtesy(string $said): string
    {
        $courtesy = '(?:por favor|porfavor|porfa|hola|buenas|buenos dias|buenas tardes|buenas noches|muchas gracias|gracias|ok)';

        return trim((string) preg_replace(["/^(?:{$courtesy}\s+)+/", "/(?:\s+{$courtesy})+$/"], '', $said));
    }
}
