<?php

declare(strict_types=1);

namespace App\Domain\Messaging\Email\Inbound;

use DOMDocument;
use DOMElement;
use DOMNode;
use DOMText;

/**
 * Lo que dice un correo, para leerlo en un chat (0.96.0, docs/diseno/correo-que-entra.md §4): el HTML pasa a texto y se separa lo que la
 * persona escribió ahora de su firma y de lo citado. Cada programa cita a su manera; aquí están las de Gmail, Outlook, el iPhone, Yahoo,
 * Samsung, Thunderbird, Zoho y Proton, en español, inglés y portugués, y las de otros idiomas que solo cambian la palabra.
 *
 * Ante la duda se muestra de más: es mejor ver un pedazo citado que perder algo que escribió el cliente.
 */
final class MailText
{
    private const BLOCKS = ['address', 'article', 'aside', 'blockquote', 'body', 'center', 'dd', 'div', 'dl', 'dt', 'fieldset', 'figcaption', 'figure', 'footer', 'form', 'h1', 'h2', 'h3',
        'h4', 'h5', 'h6', 'header', 'hr', 'li', 'main', 'nav', 'ol', 'p', 'pre', 'section', 'table', 'tbody', 'tfoot', 'thead', 'tr', 'ul'];

    /** Con aire arriba y abajo. */
    private const SPACED = ['p', 'h1', 'h2', 'h3', 'h4', 'h5', 'h6', 'ul', 'ol', 'dl', 'pre', 'figure'];

    private const SKIP = ['head', 'title', 'style', 'script', 'noscript', 'template', 'object', 'embed', 'iframe', 'svg', 'math', 'select', 'button', 'textarea', 'input', 'xml', 'map'];

    /** Lo que no se ve en la pantalla no se lee: un correo puede traer texto escondido para la IA o para los filtros. */
    private const HIDDEN = '/(?:^|;)\s*(?:display\s*:\s*none|visibility\s*:\s*(?:hidden|collapse)|mso-hide\s*:\s*all|opacity\s*:\s*0(?:\.0+)?|(?:max-)?(?:height|width)\s*:\s*0(?:px|pt|%)?(?=[^;]*(?:;|$).*overflow\s*:\s*hidden)|color\s*:\s*transparent)\s*(?:!important)?\s*(?:;|$)/is';

    /** Letra de tamaño cero: muchas plantillas la ponen en el contenedor y le devuelven el tamaño a cada texto, así que se hereda. */
    private const FONT_SIZE = '/(?:^|;)\s*font-size\s*:\s*([\d.]+)/i';

    /** El renglón con el que Outlook separa lo de antes. */
    private const RULE = '________________________________';

    private const DEPTH = 200;

    /** Respuestas metidas entre lo citado que se separan una por una; con más, se deja como viene. */
    private const ANSWERS = 40;

    /** Lo que se mira de un estilo. */
    private const STYLE_MAX = 2000;

    /** «El jue, 24 dic 2026 a las 10:12, Ana <ana@…> escribió:» */
    private const WROTE = '/^(?:-{2,}\s*)?(?:El|On|Em|Le|Il|Am|Op|Den|Den?)\s(?=.*(?:\b\d{4}\b|\d{1,2}[:.h]\d{2})).{6,500}?(?:\b(?:escribi[oó]|wrote|escreveu|a écrit|ha scritto|skrev|schreef|het volgende geschreven)\s*(?::|-{2,})|\bschrieb\b.{0,300}:)\s*$/isu';

    /** «-----Mensaje original-----»: Outlook y Samsung lo ponen al responder y al reenviar. */
    private const ORIGINAL = '/^[-_=]{3,}\s*(?:mensaje original|original message|mensagem original|message d\'origine|messaggio originale|ursprüngliche nachricht)\s*[-_=]*$/iu';

    /** «---------- Forwarded message ---------», «Inicio del mensaje reenviado:»: esto solo lo pone quien reenvía. */
    private const FORWARD = '/^(?:[-_=]{3,}\s*(?:mensaje reenviado|forwarded message|forwarded by.{0,120}|mensagem encaminhada|message transféré|messaggio inoltrato)\s*[-_=]*|(?:inicio del mensaje reenviado|begin forwarded message|início da mensagem encaminhada)\s*:)$/iu';

    private const FROM = '/^(?:de|from|von|da)\s*:\s*(.*)$/iu';

    private const FIELDS = [
        'date' => '/^(?:enviado(?: el)?|enviada(?: em)?|sent|date|fecha|data|gesendet|envoyé|inviato)\s*:\s*(.*)$/iu',
        'to' => '/^(?:para|to|cc|cco|bcc|c\.c\.|an|à|a|responder a|reply-to|importancia|importance|adjuntos|attachments)\s*:\s*(.*)$/iu',
        'subject' => '/^(?:asunto|subject|assunto|betreff|objet|oggetto)\s*:\s*(.*)$/iu',
    ];

    /** «Enviado desde mi iPhone», «Obtener Outlook para Android», «Sent from Yahoo Mail». Un «Enviado con Servientrega» no es una firma. */
    private const SENT_FROM = '/^(?:(?:enviado|enviada|sent)\s+(?:desde|con|do|a partir do|pelo|mediante|usando|from|via|with|using)\s+(?:(?:mi|my|meu|un|el|o|the)\s+)?(?:iphone|ipad|android|samsung|galaxy|huawei|xiaomi|redmi|motorola|moto|outlook|hotmail|yahoo|gmail|correo|mail|windows|blackberry|proton|zoho|bluemail|spark|mailspring|thunderbird|celular|m[oó]vil|tel[eé]fono|smartphone|tablet|dispositivo)|(?:obtener|get|obter|consigue|descarga)\s+(?:outlook|bluemail|yahoo))\b.{0,160}$/iu';

    /** Los títulos de un aviso legal al pie. */
    private const LEGAL_TITLE = '/^\W{0,4}(?:aviso (?:legal|de confidencialidad|de privacidad)|confidencialidad|confidentiality|disclaimer|nota (?:legal|de confidencialidad)|cl[aá]usula de confidencialidad|protecci[oó]n de datos)\b/iu';

    /** Lo que dice uno que no trae título: habla del mensaje, de que es confidencial y de quién puede leerlo. Las tres cosas. */
    private const LEGAL_WORDS = ['/^.{0,140}\b(?:mensaje|correo|e-?mail|message|mensagem|comunicaci[oó]n|informaci[oó]n|information)\b/isu', '/\b(?:confiden[ct]ia|privilegiad|privileged|secreto profesional)/iu',
        '/\b(?:destinatari|intended|recipient|prohib|autoriz|authori[sz]|exclusiv|divulg|elim[ií]n|b[oó]rr|delete|notif)/iu'];

    /** «Antes de imprimir…», «Libre de virus». */
    private const FOOTER = '/^\W{0,4}(?:(?:antes de imprimir|no imprima|piens[ae] en el medio ambiente|please consider the environment|before printing)|(?:libre de virus|virus-free|no virus found|este (?:correo|mensaje).{0,40}(?:libre de virus|avast|antivirus))).{0,300}$/isu';

    /**
     * El HTML de un correo como texto: párrafos, listas, tablas por renglones y lo citado con «>», como lo escribiría un programa de correo.
     */
    public static function fromHtml(string $html): string
    {
        if (trim($html) === '') {
            return '';
        }
        $dom = new DOMDocument;
        $previous = libxml_use_internal_errors(true);
        // Con cada letra de fuera del ASCII por su número, el juego de letras que declare el propio correo (que ya se convirtió) no la daña.
        $dom->loadHTML(mb_encode_numericentity($html, [0x80, 0x10FFFF, 0, 0x1FFFFF], 'UTF-8'), LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING | LIBXML_COMPACT | LIBXML_PARSEHUGE);
        libxml_clear_errors();
        libxml_use_internal_errors($previous);

        return self::tidy(self::read($dom, false, false, 0));
    }

    /** Lo que la persona escribió, su firma y lo citado. */
    public static function body(string $text): MailBody
    {
        $text = self::tidy($text);
        [$new, $before] = self::cut($text);
        [$new, $signature] = self::sign($new);
        if ($new === '' && $signature !== null && $before === null) {
            return new MailBody($signature); // escribió debajo de su firma: no se esconde
        }

        return new MailBody($new, $signature, $before);
    }

    /**
     * Si alguien reenvió un correo a mano, de quién era y qué decía. Null si no lo parece o no dice la dirección de quien lo escribió.
     *
     * @param  list<string>  $own  los dominios del negocio y sus direcciones: si lo escribió él, vale el que traiga adentro (de la gerencia a la
     *                             recepción y de ahí aquí), y null si no hay nadie de afuera
     */
    public static function forwarded(InboundMail $mail, array $own = []): ?ForwardedMail
    {
        $own = array_map(strtolower(...), $own);
        [$text, $says] = [$mail->text, $mail->saysForwarded()];
        for ($inside = 0; $inside < 5; $inside++) {
            $found = self::passedOn($text, $says);
            if ($found === null || ! (in_array($found->from->email, $own, true) || in_array($found->from->domain(), $own, true))) {
                return $found;
            }
            [$text, $says] = [$found->text, InboundMail::forwardSubject((string) $found->subject)];
        }

        return null;
    }

    /** @param bool $says el asunto dice que es un reenviado: con eso bastan sus cabeceras, sin el renglón que lo anuncia */
    private static function passedOn(string $text, bool $says): ?ForwardedMail
    {
        $lines = explode("\n", self::tidy($text));
        foreach ($lines as $i => $line) {
            if (self::wrote($lines, $i) > 0) {
                return null; // de aquí para abajo es otro correo: contestó uno que traía un reenvío
            }
            $marked = preg_match(self::FORWARD, trim($line)) === 1 || ($says && preg_match(self::ORIGINAL, trim($line)) === 1);
            if (! $marked && ! ($says && self::headerBlock($lines, $i) !== null)) {
                continue;
            }
            $at = $marked ? self::nextText($lines, $i + 1) : $i;
            $block = $at !== null ? self::headerBlock($lines, $at, loose: true) : null;
            $from = $block !== null ? MailAddress::first($block['from']) : null;
            if ($block === null || $from === null) {
                return null;
            }
            $note = self::sign(trim(implode("\n", array_slice($lines, 0, $i)), "\n_"))[0];
            $text = trim(implode("\n", array_slice($lines, $block['end'])));
            if ($text !== '' && preg_match('/^(?!>)(?=.*\S)/m', $text) !== 1) {
                $text = trim((string) preg_replace('/^> ?/m', '', $text)); // el iPhone lo cita todo
            }

            return new ForwardedMail($from, $block['subject'], $block['date'], $text, $note);
        }

        return null;
    }

    /**
     * Separa lo nuevo de lo citado.
     *
     * @return array{0: string, 1: string|null}
     */
    private static function cut(string $text, int $answers = 0): array
    {
        $lines = explode("\n", $text);
        $total = count($lines);
        $at = null;   // dónde empieza lo citado
        $from = null; // dónde empiezan los renglones citados
        for ($i = 0; $i < $total && $at === null; $i++) {
            $line = trim($lines[$i]);
            if ($line === '') {
                continue;
            }
            if (preg_match(self::ORIGINAL, $line) === 1 || preg_match(self::FORWARD, $line) === 1 || self::headerBlock($lines, $i) !== null) {
                // Aquí no hay «>»: de este renglón para abajo, todo es de antes.
                $start = $i > 0 && self::isRule($lines[self::previousText($lines, $i - 1) ?? $i]) ? (int) self::previousText($lines, $i - 1) : $i;

                return self::parts(array_slice($lines, 0, $start), array_slice($lines, $start));
            }
            $length = self::wrote($lines, $i);
            if ($length > 0) {
                [$at, $from] = [$i, self::nextText($lines, $i + $length)];
            } elseif ($line[0] === '>' && self::quotedUntil($lines, $i) - $i >= 1) {
                [$at, $from] = [$i, $i];
            }
        }
        if ($at === null || $answers > self::ANSWERS) {
            return [trim($text), null];
        }
        if ($from === null || $lines[$from][0] !== '>') {
            return self::parts(array_slice($lines, 0, $at), array_slice($lines, $at)); // citó sin marcarlo: todo lo de abajo es de antes
        }
        $end = self::quotedUntil($lines, $from);
        $below = array_slice($lines, $end);
        [$answer] = self::sign(trim(implode("\n", $below)));
        if ($answer === '') {
            return self::parts([...array_slice($lines, 0, $at), ...($below !== [] ? ['', ...$below] : [])], array_slice($lines, $at, $end - $at));
        }
        $above = trim(implode("\n", array_slice($lines, 0, $at)));
        [$rest, $older] = self::cut(trim(implode("\n", $below)), $answers + 1);
        if ($above === '' && ! preg_match('/^>/m', $rest)) {
            // Contestó debajo de lo citado.
            return [$rest, trim(implode("\n", array_slice($lines, 0, $end)).($older !== null ? "\n\n".$older : ''))];
        }

        // Contestó entre lo citado: sin la pregunta, su respuesta no se entiende.
        $gap = trim($below[0] ?? '') === '' ? "\n\n" : "\n";

        return [trim(($above !== '' ? $above."\n\n" : '').implode("\n", array_slice($lines, $from, $end - $from)).$gap.$rest), $older];
    }

    /**
     * @param  list<string>  $new
     * @param  list<string>  $before
     * @return array{0: string, 1: string|null}
     */
    private static function parts(array $new, array $before): array
    {
        $before = trim(implode("\n", $before));

        return [trim(implode("\n", $new)), $before !== '' ? $before : null];
    }

    /**
     * Separa la firma: lo que va después de «--», «Enviado desde mi iPhone» y el aviso legal.
     *
     * @return array{0: string, 1: string|null}
     */
    private static function sign(string $text): array
    {
        $lines = explode("\n", trim($text));
        foreach ($lines as $i => $line) {
            $line = trim($line);
            if ($line === '') {
                continue;
            }
            $starts = $i === 0 || trim($lines[$i - 1]) === '';
            if ($line === '--' || preg_match(self::SENT_FROM, trim($line, '*_ ')) === 1 || ($starts && self::isLegal(self::paragraph($lines, $i)))) {
                $signature = trim(implode("\n", array_slice($lines, $line === '--' ? $i + 1 : $i)));

                return [trim(implode("\n", array_slice($lines, 0, $i))), $signature !== '' ? $signature : null];
            }
        }

        return [trim($text), null];
    }

    private static function isLegal(string $paragraph): bool
    {
        if (preg_match(self::FOOTER, $paragraph) === 1) {
            return true;
        }
        if (mb_strlen($paragraph) < 100) {
            return false; // un aviso legal es largo; «Aviso de privacidad: ¿me lo mandan?» es una pregunta
        }
        foreach (preg_match(self::LEGAL_TITLE, $paragraph) === 1 ? [] : self::LEGAL_WORDS as $words) {
            if (preg_match($words, $paragraph) !== 1) {
                return false;
            }
        }

        return true;
    }

    /**
     * El párrafo que empieza en ese renglón, en uno solo.
     *
     * @param  list<string>  $lines
     */
    private static function paragraph(array $lines, int $at): string
    {
        $out = '';
        for ($i = $at; $i < $at + 25 && trim($lines[$i] ?? '') !== '' && strlen($out) < 3000; $i++) {
            $out .= ($out !== '' ? ' ' : '').trim($lines[$i]);
        }

        return mb_strcut($out, 0, 3000);
    }

    /**
     * ¿En ese renglón empieza «El … escribió:»? Viene partido en varios cuando el nombre es largo. Devuelve cuántos ocupa, o 0.
     *
     * @param  list<string>  $lines
     */
    private static function wrote(array $lines, int $at): int
    {
        $first = trim($lines[$at], "> \t");
        if (strlen($first) > 600 || preg_match('/^(?:-{2,}\s*)?(?:El|On|Em|Le|Il|Am|Op|Den)\s/iu', $first) !== 1) {
            return 0;
        }
        $joined = '';
        for ($n = 1; $n <= 4 && isset($lines[$at + $n - 1]); $n++) {
            $line = trim($lines[$at + $n - 1], "> \t");
            if ($line === '') {
                return 0;
            }
            $joined = trim($joined.' '.$line);
            if (strlen($joined) > 1200) {
                return 0;
            }
            if (preg_match(self::WROTE, $joined) === 1) {
                return $n;
            }
        }

        return 0;
    }

    /**
     * «De: … Enviado: … Para: … Asunto: …», como lo citan Outlook y Samsung. `loose`: ya se sabe que es un reenvío.
     *
     * Hay negocios que escriben «De: Bogotá, Para: Medellín, Fecha: el 3»: sin asunto ni una dirección de correo, no es un correo citado.
     *
     * @param  list<string>  $lines
     * @return array{from: string, date: string|null, subject: string|null, end: int}|null
     */
    private static function headerBlock(array $lines, int $at, bool $loose = false): ?array
    {
        $clean = fn (string $l): string => trim((string) preg_replace('/^[>\s*]+|\*(?=\s|$)|(?<=:)\*/u', '', $l));
        if (preg_match(self::FROM, $clean($lines[$at] ?? ''), $m) !== 1) {
            return $loose ? self::looseBlock($lines, $at, $clean) : null;
        }
        $from = trim($m[1]);
        $found = ['date' => null, 'subject' => null, 'to' => null];
        $end = $at + 1;
        $last = 'from';
        for ($i = $at + 1; $i < $at + 14 && isset($lines[$i]); $i++) {
            $line = $clean($lines[$i]);
            if ($line === '') {
                if ($found['subject'] !== null || count(array_filter($found, is_string(...))) >= 2) {
                    break;
                }

                continue; // el iPhone deja un renglón vacío entre uno y otro
            }
            $name = null;
            foreach (self::FIELDS as $field => $pattern) {
                if (preg_match($pattern, $line, $m) === 1) {
                    $name = $field;
                    $found[$field] ??= trim($m[1]);
                    break;
                }
            }
            if ($name === null) {
                if ($found['subject'] !== null) {
                    break;
                }
                if ($last === 'from' && ! str_contains($from, '@') && str_contains($line, '@')) {
                    $from = trim($from.' '.$line);
                }
            }
            $last = $name ?? $last;
            $end = $i + 1;
        }
        $others = count(array_filter($found, is_string(...)));
        if ($others < ($loose ? 1 : 2) || ($found['subject'] === null && ! str_contains($from, '@'))) {
            return null;
        }

        return ['from' => $from, 'date' => $found['date'], 'subject' => $found['subject'], 'end' => $end];
    }

    /**
     * Hay programas que ponen primero la fecha o el asunto (Thunderbird: «Asunto: … Fecha: … De: …»).
     *
     * @param  list<string>  $lines
     * @param  callable(string): string  $clean
     * @return array{from: string, date: string|null, subject: string|null, end: int}|null
     */
    private static function looseBlock(array $lines, int $at, callable $clean): ?array
    {
        $found = ['from' => null, 'date' => null, 'subject' => null];
        for ($i = $at; $i < $at + 10 && isset($lines[$i]); $i++) {
            $line = $clean($lines[$i]);
            $known = preg_match(self::FROM, $line, $m) === 1;
            if ($known) {
                $found['from'] ??= trim($m[1]);
            }
            foreach ($known ? [] : self::FIELDS as $field => $pattern) {
                if (preg_match($pattern, $line, $m) === 1) {
                    $known = true;
                    if ($field !== 'to') {
                        $found[$field] ??= trim($m[1]);
                    }
                    break;
                }
            }
            if (! $known) {
                break;
            }
        }

        return $found['from'] !== null ? ['from' => $found['from'], 'date' => $found['date'], 'subject' => $found['subject'], 'end' => $i] : null;
    }

    /**
     * Hasta qué renglón llega lo citado con «>» (los vacíos de en medio cuentan).
     *
     * @param  list<string>  $lines
     */
    private static function quotedUntil(array $lines, int $at): int
    {
        $end = $at;
        for ($i = $at; isset($lines[$i]); $i++) {
            if (($lines[$i][0] ?? '') === '>') {
                $end = $i + 1;
            } elseif (trim($lines[$i]) !== '') {
                break;
            }
        }

        return $end;
    }

    /** @param list<string> $lines */
    private static function nextText(array $lines, int $at): ?int
    {
        for ($i = $at; isset($lines[$i]); $i++) {
            if (trim($lines[$i]) !== '') {
                return $i;
            }
        }

        return null;
    }

    /** @param list<string> $lines */
    private static function previousText(array $lines, int $at): ?int
    {
        for ($i = $at; $i >= 0; $i--) {
            if (trim($lines[$i]) !== '') {
                return $i;
            }
        }

        return null;
    }

    private static function isRule(string $line): bool
    {
        return preg_match('/^\s*[_-]{10,}\s*$/', $line) === 1;
    }

    /**
     * @param  bool  $pre  los espacios y los saltos valen como están
     * @param  bool  $unseen  la letra mide cero
     */
    private static function read(DOMNode $node, bool $pre, bool $unseen, int $depth): string
    {
        $out = '';
        $number = $node instanceof DOMElement && strtolower($node->tagName) === 'ol' ? 1 : null;
        foreach ($depth < self::DEPTH ? $node->childNodes : [] as $child) {
            if ($child instanceof DOMText) {
                $words = $unseen ? ' ' : str_replace(["\u{200B}", "\u{FEFF}", "\u{00AD}"], '', $child->data);
                $out = self::join($out, $pre ? $words : (string) preg_replace('/[ \t\r\n\f]+/', ' ', $words), $pre);

                continue;
            }
            if (! $child instanceof DOMElement) {
                continue;
            }
            $tag = strtolower($child->tagName);
            if (in_array($tag, self::SKIP, true) || self::hidden($child)) {
                continue;
            }
            $style = substr($child->getAttribute('style'), 0, self::STYLE_MAX);
            $tiny = preg_match(self::FONT_SIZE, $style, $m) === 1 ? (float) $m[1] < 1 : $unseen;
            $keeps = $pre || $tag === 'pre' || preg_match('/white-space\s*:\s*(?:pre|break-spaces)/i', $style) === 1;
            if ($tag === 'br') {
                $out = rtrim($out, ' ')."\n";
            } elseif ($tag === 'hr') {
                $out = self::block($out, self::RULE, 1);
            } elseif ($tag === 'img') {
                // Un emoji puede venir como imagen, con el emoji de texto alterno.
                $alt = trim($child->getAttribute('alt'));
                $out .= $alt !== '' && preg_match('/^[\p{So}\p{Sk}\x{1F3FB}-\x{1F3FF}\x{200D}\x{FE0F}]{1,8}$/u', $alt) === 1 ? $alt : '';
            } elseif ($tag === 'a') {
                $out = self::join($out, self::link($child, self::read($child, $keeps, $tiny, $depth + 1)), $pre);
            } elseif ($tag === 'td' || $tag === 'th') {
                $cell = trim(self::read($child, $keeps, $tiny, $depth + 1), "\n ");
                $out .= $cell === '' ? '' : ($out === '' || str_ends_with($out, "\n") ? '' : (str_contains($cell, "\n") ? "\n" : '  ')).$cell;
            } elseif (in_array($tag, self::BLOCKS, true)) {
                $inside = self::read($child, $keeps, $tiny, $depth + 1);
                if ($tag === 'li') {
                    $inside = ($number !== null ? ($number++).'. ' : '- ').ltrim($inside);
                } elseif ($tag === 'blockquote' && self::cites($child)) {
                    $inside = preg_replace(['/^(?=>)/m', '/^(?!>)/m'], ['>', '> '], self::tidy($inside));
                }
                if (self::isSignature($child) && trim((string) $inside) !== '' && preg_match('/(?:^|\n)-- ?\s*$/', $out) !== 1) {
                    $inside = "--\n".ltrim((string) $inside);
                }
                // Outlook escribe cada renglón como un párrafo sin aire.
                $spaced = in_array($tag, self::SPACED, true) && ! str_contains($child->getAttribute('class'), 'Mso') && preg_match('/margin(?:-top|-bottom)?\s*:\s*0/i', $style) !== 1;
                $out = self::block($out, (string) $inside, $spaced ? 2 : 1);
            } else {
                $out = self::join($out, self::read($child, $keeps, $tiny, $depth + 1), $pre);
            }
        }

        return $out;
    }

    private static function join(string $out, string $words, bool $pre): string
    {
        if (! $pre && (str_ends_with($out, "\n") || str_ends_with($out, ' '))) {
            $words = ltrim($words, ' ');
        }

        return $out.$words;
    }

    /** Un bloque va en sus propios renglones, con `gap` saltos entre él y lo de al lado. */
    private static function block(string $out, string $inside, int $gap): string
    {
        $inside = rtrim($inside, ' ');
        if (trim($inside, "\n") === '') {
            return $inside === '' ? $out : self::atLeast($out, 1).(substr_count($inside, "\n") > 0 ? "\n" : ''); // «<div><br></div>»: un renglón vacío
        }

        // Un <br> al final cierra el renglón; dos dejan uno vacío.
        return self::atLeast($out, $gap).self::atLeast($gap > 1 ? trim($inside, "\n") : $inside, $gap);
    }

    private static function atLeast(string $out, int $breaks): string
    {
        $out = rtrim($out, ' ');
        if (trim($out, "\n") === '') {
            return $out;
        }
        $has = strlen($out) - strlen(rtrim($out, "\n"));

        return $out.str_repeat("\n", max(0, $breaks - $has));
    }

    private static function link(DOMElement $a, string $label): string
    {
        $url = trim($a->getAttribute('href'));
        $words = trim($label);
        if ($words !== '' && strlen($url) > 300 && preg_match('#^https?://([^/?\#]+)#i', $url, $host) === 1) {
            return rtrim($label).' ('.strtolower($host[1]).')'; // muy largo para leerlo: al menos, a qué sitio va
        }
        if (preg_match('#^https?://#i', $url) !== 1 || strlen($url) > 300) {
            return $words !== '' ? $label : (preg_match('/^(?:mailto|tel):([^?]+)/i', $url, $m) === 1 ? rawurldecode($m[1]) : '');
        }
        $bare = fn (string $u): string => rtrim((string) preg_replace('#^(?:https?://)?(?:www\.)?#i', '', strtolower($u)), '/');

        return $words === '' ? '' : ($bare($words) === $bare($url) ? $label : rtrim($label).' ('.$url.')');
    }

    private static function hidden(DOMElement $el): bool
    {
        return $el->hasAttribute('hidden') || ($el->hasAttribute('style') && preg_match(self::HIDDEN, substr($el->getAttribute('style'), 0, self::STYLE_MAX)) === 1);
    }

    /** Un `blockquote` sin borde y corrido 40 px es una sangría de Gmail, no una cita. */
    private static function cites(DOMElement $quote): bool
    {
        return strtolower($quote->getAttribute('type')) === 'cite' || str_contains($quote->getAttribute('class'), 'quote')
            || preg_match('/border\s*:\s*(?:none|0)/i', $quote->getAttribute('style')) !== 1;
    }

    private static function isSignature(DOMElement $el): bool
    {
        return preg_match('/(?:^|\s)(?:gmail_signature|moz-signature|protonmail_signature_block)(?:\s|$)/', $el->getAttribute('class')) === 1
            || strcasecmp($el->getAttribute('id'), 'Signature') === 0;
    }

    /** Sin espacios al final de los renglones y con un renglón vacío, como mucho, entre párrafos. */
    private static function tidy(string $text): string
    {
        $text = str_replace(["\r\n", "\r", "\u{00A0}", "\u{202F}", "\u{2028}", "\u{2029}"], ["\n", "\n", ' ', ' ', "\n", "\n"], $text);
        $text = implode("\n", array_map(fn (string $line): string => trim($line, " \t"), explode("\n", $text)));

        return trim((string) preg_replace('/\n{3,}/', "\n\n", $text), "\n");
    }
}
