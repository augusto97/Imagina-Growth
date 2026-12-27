<?php

declare(strict_types=1);

namespace App\Domain\Messaging\Email\Mailbox;

use App\Domain\Messaging\Models\Message;
use App\Domain\Workspaces\Models\Workspace;
use Carbon\CarbonImmutable;

/**
 * Cómo se ve un correo que se escribe en un chat (0.96.0, docs/diseno/correo-que-entra.md §4). Lo que se escribió, con las marcas de siempre
 * (`*negrita*`, `_cursiva_`, `~tachado~`, renglones con «- » o «1. » y `[palabras](https://…)`); debajo, la firma; y debajo, el mensaje al que
 * responde, como hace cualquier correo. **El** lugar donde se arma: la vista previa del editor y lo que llega salen de aquí.
 *
 * En el chat se guarda solo lo que se escribió (`payload.text`) y, aparte, la firma y lo citado (`payload.mail`): así la burbuja no repite nada.
 */
final class MailLetter
{
    /** Lo que se cita del mensaje al que se responde. */
    private const QUOTE_MAX = 6000;

    private const FONT = 'font-family:Arial,Helvetica,sans-serif;font-size:15px;line-height:1.5;color:#1f2328';

    private const LINK = '#\[([^\[\]\n]{1,300})\]\((https?://[^\s<>"()]+)\)|https?://[^\s<>"«»]+#iu';

    /** Lo que se escribió, en HTML: sin la firma ni lo citado, para que sus enlaces se puedan contar antes de unirlo (`page`). */
    public static function body(string $text): string
    {
        // Renglones seguidos de lo mismo: un párrafo o una lista. Un renglón en blanco empieza otro.
        /** @var list<array{tag: string, from: int, lines: list<string>}> $blocks */
        $blocks = [];
        $fresh = true;
        foreach (explode("\n", self::lines($text)) as $line) {
            if (trim($line) === '') {
                $fresh = true;

                continue;
            }
            $item = preg_match('/^\s*(?:([-•])|(\d{1,3})[.)])\s+(\S.*)$/u', $line, $m) === 1;
            $tag = match (true) {
                ! $item => 'p',
                $m[1] !== '' => 'ul',
                default => 'ol',
            };
            $block = array_pop($blocks);
            if ($block !== null && ($block['tag'] !== $tag || ($fresh && $tag === 'p'))) {
                $blocks[] = $block;
                $block = null;
            }
            $block ??= ['tag' => $tag, 'from' => (int) ($m[2] ?? 1), 'lines' => []];
            $block['lines'][] = self::inline($item ? $m[3] : $line);
            $blocks[] = $block;
            $fresh = false;
        }

        return implode('', array_map(fn (array $b): string => $b['tag'] === 'p' ? '<p style="margin:0 0 12px">'.implode('<br>', $b['lines']).'</p>'
            : '<'.$b['tag'].($b['tag'] === 'ol' && $b['from'] > 1 ? ' start="'.$b['from'].'"' : '').' style="margin:0 0 12px;padding-left:24px">'
                .implode('', array_map(fn (string $l): string => '<li>'.$l.'</li>', $b['lines'])).'</'.$b['tag'].'>', $blocks));
    }

    /**
     * El correo entero de un mensaje que sale de un chat, como lo recibe la persona. Lo citado se lee del mensaje al que responde, sin guardarlo
     * otra vez: si se borra, deja de estar aquí también.
     *
     * @param  array<string, mixed>  $payload
     * @param  string|null  $body  `payload.html`, que puede traer lo que no se guarda (un código)
     * @param  string|null  $text  `payload.text`, igual
     * @return array{html: string, text: string}
     */
    public static function whole(Workspace $workspace, array $payload, ?string $body, ?string $text): array
    {
        $mail = is_array($payload['mail'] ?? null) ? $payload['mail'] : [];
        $signature = is_string($mail['signature'] ?? null) ? $mail['signature'] : null;
        $quote = is_string($mail['quotes'] ?? null) ? self::quote($workspace, Message::query()->find($mail['quotes'])) : null;

        return ['html' => self::page((string) $body, $signature, $quote), 'text' => self::plain((string) $text, $signature, $quote)];
    }

    /**
     * El correo entero, con su firma y lo citado.
     *
     * @param  string  $body  de `body`
     * @param  array{who: string, at: string, text: string}|null  $quote  de `quote`
     */
    public static function page(string $body, ?string $signature, ?array $quote): string
    {
        return '<div style="'.self::FONT.'">'.$body
            .($signature !== null ? '<div class="igr-signature" style="margin-top:20px;color:#5f6670">'.implode('<br>', array_map(self::inline(...), explode("\n", self::lines($signature)))).'</div>' : '')
            .'</div>'.($quote !== null ? '<div class="igr_quote gmail_quote" style="margin-top:20px;'.self::FONT.'"><div style="color:#5f6670">'.self::e(self::wrote($quote)).'</div>'
                .'<blockquote type="cite" style="margin:8px 0 0;padding-left:12px;border-left:2px solid #d0d4da;color:#5f6670">'.implode('<br>', array_map(self::e(...), explode("\n", $quote['text']))).'</blockquote></div>' : '');
    }

    /**
     * Lo mismo en texto, para quien no ve páginas y para los filtros de correo no deseado.
     *
     * @param  array{who: string, at: string, text: string}|null  $quote  de `quote`
     */
    public static function plain(string $text, ?string $signature, ?array $quote): string
    {
        return implode("\n\n", array_filter([
            trim((string) preg_replace_callback(self::LINK, fn (array $m): string => ($m[1] ?? '') !== '' ? $m[1].' ('.($m[2] ?? '').')' : $m[0], self::lines($text))),
            $signature !== null ? "-- \n".self::lines($signature) : null,
            $quote !== null ? self::wrote($quote)."\n".implode("\n", array_map(fn (string $l): string => rtrim('> '.$l), explode("\n", $quote['text']))) : null,
        ], fn (?string $part): bool => $part !== null && $part !== ''));
    }

    /**
     * Lo que se cita: lo nuevo de ese correo, sin lo que él ya citaba.
     *
     * @return array{who: string, at: string, text: string}|null
     */
    public static function quote(Workspace $workspace, ?Message $message): ?array
    {
        $payload = (array) $message?->payload;
        $text = is_string($payload['text'] ?? null) ? trim(self::lines($payload['text'])) : '';
        if ($message === null || $text === '') {
            return null;
        }
        $mail = is_array($payload['mail'] ?? null) ? $payload['mail'] : [];
        $who = is_string($mail['name'] ?? null) && $mail['name'] !== '' ? $mail['name'].' <'.($mail['from'] ?? '').'>' : (string) ($mail['from'] ?? '');
        $at = CarbonImmutable::parse($message->created_at)->setTimezone((string) ($workspace->timezone ?: 'America/Bogota'))->settings(['locale' => 'es'])->isoFormat('ddd, D MMM YYYY [a las] HH:mm');

        return ['who' => $who, 'at' => $at, 'text' => mb_strlen($text) > self::QUOTE_MAX ? mb_substr($text, 0, self::QUOTE_MAX).'…' : $text];
    }

    /** @param array{who: string, at: string, text: string} $quote */
    private static function wrote(array $quote): string
    {
        return $quote['who'] !== '' ? (string) __('El :at, :who escribió:', ['at' => $quote['at'], 'who' => $quote['who']]) : (string) __('El :at escribió:', ['at' => $quote['at']]);
    }

    /** Un renglón: los enlaces y las marcas, y todo lo demás como texto. */
    private static function inline(string $line): string
    {
        $links = [];
        $kept = (string) preg_replace_callback(self::LINK, function (array $m) use (&$links): string {
            [$words, $url, $after] = ($m[1] ?? '') !== '' ? [$m[1], $m[2] ?? '', ''] : self::bare($m[0]);
            $links[] = '<a href="'.self::e($url).'" style="color:#1a56db">'.self::marks(self::e($words)).'</a>';

            return "\x01".(count($links) - 1)."\x02".$after;
        }, str_replace(["\x01", "\x02"], '', $line));

        return (string) preg_replace_callback('/\x01(\d+)\x02/', fn (array $m): string => $links[(int) $m[1]] ?? '', self::marks(self::e($kept)));
    }

    /** @return array{0: string, 1: string, 2: string} lo que se ve, a dónde va y el punto o el paréntesis que seguía */
    private static function bare(string $url): array
    {
        $end = preg_match('/[.,;:!?\'*_~]+$/', $url, $m) === 1 ? $m[0] : '';
        $url = substr($url, 0, strlen($url) - strlen($end));
        while (str_ends_with($url, ')') && substr_count($url, '(') < substr_count($url, ')')) {
            [$url, $end] = [substr($url, 0, -1), ')'.$end];
        }

        return [$url, $url, $end];
    }

    /** Las marcas de WhatsApp: pegadas a la palabra y en el mismo renglón. */
    private static function marks(string $escaped): string
    {
        foreach (['\*' => 'strong', '_' => 'em', '~' => 's'] as $mark => $tag) {
            $escaped = (string) preg_replace('/(?<![\p{L}\p{N}'.$mark.'&#])'.$mark.'(?=[^\s'.$mark.'])([^'.$mark.'\n]*[^\s'.$mark.'])'.$mark.'(?![\p{L}\p{N}'.$mark.'])/u', '<'.$tag.'>$1</'.$tag.'>', $escaped);
        }

        return $escaped;
    }

    private static function lines(string $text): string
    {
        return trim(str_replace(["\r\n", "\r"], "\n", $text), "\n");
    }

    private static function e(string $text): string
    {
        return htmlspecialchars($text, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }
}
