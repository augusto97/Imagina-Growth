<?php

declare(strict_types=1);

namespace App\Domain\Intelligence\Ai\Agent\Support;

use App\Domain\Messaging\Enums\Channel;
use Illuminate\Support\Str;

/**
 * Que el agente suene a una persona del equipo y no a un bot (0.6.0, inteligencia.md §6.7):
 *
 * - `issues()` encuentra lo que delata la máquina: frases sobre cómo funciona por dentro («catálogo en vivo», «la base
 *   de conocimiento», «mis herramientas»…) y respuestas demasiado largas para un chat. `SalesAgent` pide reescribir
 *   **una** vez; si sigue igual, se usa (el estilo no es un dato: no bloquea como una cifra inventada).
 * - `repeated:<pregunta>` (0.12.0, `RepeatedQuestions`): vuelve a preguntar algo que ya preguntó y la persona ya
 *   contestó; va en la misma corrección.
 * - `format()` deja el texto como lo muestra el canal: en WhatsApp, `**negrita**` → `*negrita*`, sin títulos de
 *   Markdown y con los enlaces sueltos; en Messenger e Instagram, texto plano.
 */
final class ReplyStyle
{
    /** Más que esto ya no es un mensaje de chat (sin contar los enlaces). */
    public const MAX_CHARS = 650;

    /**
     * Frases (sin tildes, en minúsculas) que una persona del negocio no diría. Solo las que no tienen otro sentido: una
     * ferretería habla de «herramientas», una tienda de «la ficha técnica» y una de software de «bases de datos».
     */
    private const LEAKS = [
        'catalogo en vivo', 'consulta en vivo', 'en vivo de la tienda', 'mi catalogo', 'base de conocimiento', 'mis herramientas',
        'ficha del negocio', 'segun la ficha', 'segun mi informacion', 'no tengo acceso a', 'en mi busqueda', 'mi busqueda',
        'como modelo de lenguaje', 'como inteligencia artificial',
    ];

    /** Lo que se le pide cuando la respuesta quedó a medias o solo prometía revisar (0.78.0). */
    public const UNFINISHED = 'Tu respuesta quedó a medias. Escríbela completa y corta, con lo que encuentres ahora con tus herramientas y sin decir que vas a revisar algo: la persona no recibe nada después de este mensaje. Si de verdad no puedes resolverlo, pasa la conversación al equipo.';

    /** «Déjame revisar…», «dame un momento», «ya te confirmo» (sin tildes, en minúsculas). */
    private const PROMISES = '/\b(?:dejame|dejeme|permiteme|permitame|dame|deme|regalame|regaleme)\s+(?:un\s+(?:momento|momentito|segundo|minuto)|(?:te\s+|se\s+|le\s+)?(?:lo\s+|la\s+)?(?:revis|verific|consult|busc|confirm|valid|averigu|mir)\w*)'
        .'|\b(?:ya|ahora|enseguida|en seguida)\s+(?:mismo\s+)?(?:te\s+|le\s+)?(?:lo\s+|la\s+)?(?:reviso|verifico|consulto|busco|confirmo|valido|averiguo)\b'
        .'|\bvoy\s+a\s+(?:revisar|verificar|consultar|buscar|averiguar|confirmar)\w*/';

    /** El largo máximo según la personalidad (0.10.0): mensajes cortos, normales o detallados. */
    public static function maxChars(string $length): int
    {
        return match ($length) {
            'detailed' => 1100,
            'normal' => 850,
            default => self::MAX_CHARS,
        };
    }

    /**
     * ¿La respuesta es solo una promesa de revisar (0.78.0)? Corta, sin ningún dato ni pregunta: como la IA no vuelve a
     * escribir sola, el cliente se quedaría esperando.
     */
    public static function onlyPromises(string $reply): bool
    {
        return $reply !== '' && mb_strlen($reply) <= 200 && preg_match('/[\d?]/u', $reply) !== 1
            && preg_match(self::PROMISES, Str::lower(Str::ascii($reply))) === 1;
    }

    /** @return list<string> `leak:<frase>` y `long` */
    public static function issues(string $reply, int $maxChars = self::MAX_CHARS): array
    {
        $plain = ' '.Str::lower(Str::ascii($reply)).' ';
        $issues = [];
        foreach (self::LEAKS as $phrase) {
            if (preg_match('/(?<![a-z])'.preg_quote($phrase, '/').'(?![a-z])/', $plain) === 1) {
                $issues[] = 'leak:'.$phrase;
            }
        }
        $withoutLinks = (string) preg_replace('~https?://\S+~u', '', $reply);
        if (mb_strlen(trim($withoutLinks)) > $maxChars) {
            $issues[] = 'long';
        }

        return $issues;
    }

    /**
     * Lo que se le pide al modelo para reescribir, en una frase.
     *
     * @param  list<string>  $issues
     * @param  bool  $byMail  es un correo (0.96.0): conserva su forma y contesta todo lo que preguntó
     */
    public static function correction(array $issues, bool $byMail = false): string
    {
        $parts = [];
        if (in_array('long', $issues, true)) {
            $parts[] = $byMail ? 'más corta (menos párrafos y sin relleno, pero con todo lo que preguntó)' : 'más corta (de 1 a 3 frases, lo principal primero)';
        }
        $leaks = array_map(fn (string $i) => '«'.substr($i, 5).'»', array_values(array_filter($issues, fn (string $i) => str_starts_with($i, 'leak:'))));
        if ($leaks !== []) {
            $parts[] = 'sin mencionar cómo obtienes la información ('.implode(', ', $leaks).')';
        }
        $repeated = array_map(fn (string $i) => '«¿'.substr($i, 9).'?»', array_values(array_filter($issues, fn (string $i) => str_starts_with($i, 'repeated:'))));
        $again = $repeated !== []
            ? ' Ya habías preguntado '.implode(', ', $repeated).' y la persona respondió después: relee sus mensajes (una respuesta corta como «desde cero» o «informativa» contesta tu pregunta), no lo vuelvas a preguntar y avanza con lo que dijo. Si de verdad no lo respondió, sigue con otra cosa y retómalo más adelante.'
            : '';
        if ($parts === []) {
            return trim($again).' Conserva los mismos datos y enlaces.';
        }

        return 'Reescribe tu última respuesta como la escribiría una persona del equipo por '.($byMail ? 'correo' : 'chat').': '.implode(' y ', $parts).'.'.$again.' Conserva los mismos datos y enlaces.';
    }

    public static function format(string $reply, Channel $channel): string
    {
        $text = str_replace("\r\n", "\n", trim($reply));
        // Enlaces de Markdown: «texto: url» (o solo la url si el texto es la misma).
        $text = (string) preg_replace_callback('/\[([^\]\n]{1,120})\]\((https?:\/\/[^)\s]+)\)/u',
            fn (array $m) => trim($m[1]) === $m[2] ? $m[2] : trim($m[1]).': '.$m[2], $text);
        // Títulos de Markdown fuera; la línea queda como texto.
        $text = (string) preg_replace('/^\s{0,3}#{1,6}\s+/mu', '', $text);
        // Viñetas con asterisco → guion (en WhatsApp el asterisco al inicio parece negrita rota).
        $text = (string) preg_replace('/^(\s*)[*•]\s+/mu', '$1- ', $text);
        // El chat de la web pinta *negrita* y _cursiva_ como WhatsApp (0.21.0).
        if ($channel === Channel::WhatsApp || $channel === Channel::Web) {
            $text = (string) preg_replace('/\*\*(.+?)\*\*/us', '*$1*', $text);
            $text = (string) preg_replace('/__(.+?)__/us', '_$1_', $text);
        } else {
            $text = (string) preg_replace('/\*\*(.+?)\*\*/us', '$1', $text);
            $text = (string) preg_replace('/(?<![\w*])\*(\S(?:[^*\n]*\S)?)\*(?![\w*])/u', '$1', $text);
            $text = (string) preg_replace('/__(.+?)__/us', '$1', $text);
        }
        $text = (string) preg_replace("/\n{3,}/", "\n\n", $text);

        return trim($text);
    }
}
