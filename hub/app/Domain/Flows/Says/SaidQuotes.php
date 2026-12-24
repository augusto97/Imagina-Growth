<?php

declare(strict_types=1);

namespace App\Domain\Flows\Says;

use App\Domain\Inbox\Says\SaidText;
use App\Domain\Messaging\Models\Message;

/**
 * La frase del cliente en la que se apoyó «Si el cliente dice…» (0.93.0), para mostrarla en «Quién va» y en la prueba. El recorrido guarda dónde
 * está (`said`: el mensaje, desde qué letra y cuántas), nunca lo que dice: se lee del mensaje en el momento, y si el mensaje se borró no sale.
 */
final class SaidQuotes
{
    private const MAX_CHARS = 160;

    /**
     * @param  array<array-key, mixed>  $places  `said` de cada recorrido o paso; lo que no traiga uno se salta
     * @return array<array-key, string>
     */
    public static function of(array $places): array
    {
        $places = array_filter($places, fn (mixed $p): bool => is_array($p) && array_is_list($p) && count($p) === 3 && is_string($p[0]));
        if ($places === []) {
            return [];
        }
        $messages = Message::query()->whereKey(array_values(array_unique(array_column($places, 0))))->get()->keyBy('id');
        $quotes = [];
        foreach ($places as $key => [$id, $at, $length]) {
            $message = $messages->get($id);
            $quote = $message === null ? '' : trim((string) preg_replace('/\s+/u', ' ', mb_substr(SaidText::of($message), (int) $at, (int) $length)));
            if ($quote !== '') {
                $quotes[$key] = mb_strlen($quote) > self::MAX_CHARS ? rtrim(mb_substr($quote, 0, self::MAX_CHARS)).'…' : $quote;
            }
        }

        return $quotes;
    }
}
