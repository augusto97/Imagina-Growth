<?php

declare(strict_types=1);

namespace App\Domain\Messaging\Email\Inbound;

use Carbon\CarbonImmutable;
use Throwable;

/**
 * Lee un correo entero, como llega de afuera (0.96.0, docs/diseno/correo-que-entra.md §8): sus partes, sus idiomas y sus archivos. No
 * hay una librería en el proyecto que lo haga; esta sale de los RFC 5322, 2045 a 2047, 2231, 2387 y 3676 y de una colección de correos
 * como los que mandan Gmail, Outlook, el iPhone y los demás (`tests/Fixtures/mail`).
 *
 * Un correo ajeno nunca puede tumbar a quien lo lee: con partes dentro de partes, sin cierre, con una codificación que no existe o con
 * miles de pedazos, se lee lo que se pueda y no se lanza nada. Los archivos no se copian (`MailAttachment`).
 */
final class MimeReader
{
    /** Partes dentro de partes y partes en total: más que esto no lo manda una persona. */
    private const MAX_DEPTH = 12;

    private const MAX_PARTS = 300;

    /** Lo que más pueden ocupar las cabeceras de una parte. */
    private const HEAD_MAX = 262_144;

    /** Lo que más se lee de un texto. El original completo sigue estando. */
    private const TEXT_MAX = 2_000_000;

    /** Partes que no son un archivo que alguien haya mandado: firmas digitales y versiones para otros aparatos. */
    private const SKIP = ['application/pgp-signature', 'application/pkcs7-signature', 'application/x-pkcs7-signature', 'text/x-amp-html', 'text/watch-html', 'text/enriched', 'text/richtext'];

    private const EXTENSIONS = ['image/jpeg' => 'jpg', 'image/png' => 'png', 'image/gif' => 'gif', 'image/webp' => 'webp', 'image/heic' => 'heic', 'application/pdf' => 'pdf',
        'text/calendar' => 'ics', 'text/vcard' => 'vcf', 'text/x-vcard' => 'vcf', 'text/csv' => 'csv', 'text/plain' => 'txt', 'text/html' => 'html', 'message/rfc822' => 'eml',
        'application/zip' => 'zip', 'audio/mpeg' => 'mp3', 'audio/ogg' => 'ogg', 'audio/mp4' => 'm4a', 'video/mp4' => 'mp4',
        'application/vnd.openxmlformats-officedocument.wordprocessingml.document' => 'docx', 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet' => 'xlsx',
        'application/msword' => 'doc', 'application/vnd.ms-excel' => 'xls'];

    /** @var list<MailAttachment> */
    private array $attachments = [];

    private int $parts = 0;

    private ?string $report = null;

    private function __construct(private readonly string $raw) {}

    public static function read(string $raw): InboundMail
    {
        $raw = ltrim(str_starts_with($raw, "\u{FEFF}") ? substr($raw, 3) : $raw, "\r\n");
        if (str_starts_with($raw, 'From ')) {
            // «From ana@… Thu Dec 24» la agregan algunos servidores arriba: no es una cabecera.
            $raw = substr($raw, (int) strpos($raw, "\n") + 1);
        }

        return (new self($raw))->mail();
    }

    private function mail(): InboundMail
    {
        $end = strlen($this->raw);
        [$headers, $body] = $this->head(0, $end);
        $slots = $this->part($headers, $body, $end, 0);
        $texts = [];
        $pages = [];
        $hasHtml = array_filter($slots, fn (array $s): bool => $s['html'] !== null) !== [];
        foreach ($slots as $slot) {
            // Lo que se lee sale del HTML si lo hay: el texto que lo acompaña viene cortado cada 76 letras o no viene.
            $texts[] = $slot['html'] !== null ? MailText::fromHtml($slot['html']) : (string) $slot['text'];
            if ($hasHtml) {
                $pages[] = $slot['html'] ?? '<div style="white-space:pre-wrap">'.htmlspecialchars((string) $slot['text']).'</div>';
            }
        }
        $text = trim(implode("\n\n", array_filter($texts, fn (string $t): bool => trim($t) !== '')));
        if ($text === '' && $hasHtml) {
            $text = trim(implode("\n\n", array_filter(array_column($slots, 'text'))));
        }
        $html = $pages !== [] ? implode("\n", $pages) : null;
        $used = $html !== null ? strtolower(rawurldecode($html)) : '';

        return new InboundMail(
            from: MailAddress::first($headers->raw('from')) ?? MailAddress::first($headers->raw('sender')),
            to: MailAddress::all($headers->raw('to')),
            cc: MailAddress::all($headers->raw('cc')),
            replyTo: MailAddress::all($headers->raw('reply-to')),
            subject: mb_substr((string) $headers->get('subject'), 0, 500),
            date: self::date($headers->get('date')),
            messageId: $headers->ids('message-id')[0] ?? null,
            references: array_values(array_unique([...$headers->ids('references'), ...array_slice($headers->ids('in-reply-to'), 0, 1)])),
            text: $text,
            html: $html,
            attachments: array_map(fn (MailAttachment $a): MailAttachment => $a->withInline($a->contentId !== null && str_contains($used, 'cid:'.strtolower($a->contentId))), $this->attachments),
            headers: $headers,
            report: $this->report,
        );
    }

    /**
     * Una parte: devuelve los textos que trae, en orden, y deja sus archivos en `attachments`.
     *
     * @param  string  $default  qué es si no lo dice
     * @return list<array{text: string|null, html: string|null}>
     */
    private function part(MailHeaders $headers, int $start, int $end, int $depth, string $default = 'text/plain'): array
    {
        if (++$this->parts > self::MAX_PARTS || $depth > self::MAX_DEPTH || $start >= $end) {
            return [];
        }
        [$type, $params] = MimeWords::params($headers->raw('content-type') ?? $default);
        if (preg_match('#^[\w.+-]+/[\w.+-]+$#', $type) !== 1) {
            $type = $type === 'text' ? 'text/plain' : $default;
        }
        if (str_starts_with($type, 'multipart/')) {
            $children = $this->split($start, $end, $params['boundary'] ?? '');
            if ($children !== []) {
                return $this->group($type, $children, $depth);
            }
            $type = 'text/plain'; // dice que tiene partes y no las tiene
        }
        [$disposition, $about] = MimeWords::params($headers->raw('content-disposition') ?? '');
        $name = $about['filename'] ?? $params['name'] ?? null;
        $encoding = strtolower(trim((string) $headers->get('content-transfer-encoding')));
        if (in_array($type, self::SKIP, true)) {
            return [];
        }
        if ($type === 'message/delivery-status' || $type === 'message/global-delivery-status') {
            $this->report = mb_strcut(MimeWords::utf8(self::content(substr($this->raw, $start, $end - $start), $encoding), null), 0, 20000);

            return [];
        }
        if (in_array($type, ['text/plain', 'text/html'], true) && $disposition !== 'attachment' && $name === null) {
            $text = $this->text($type, $start, $end, $encoding, $params);

            return [$type === 'text/html' ? ['text' => null, 'html' => $text] : ['text' => $text, 'html' => null]];
        }
        $this->attachments[] = $this->attachment($headers, $type, $name, $start, $end, $encoding);

        return [];
    }

    /**
     * Un correo con partes. En `alternative` dicen lo mismo de distinta forma; en las demás, una sigue a la otra.
     *
     * @param  list<array{0: int, 1: int}>  $children
     * @return list<array{text: string|null, html: string|null}>
     */
    private function group(string $type, array $children, int $depth): array
    {
        $out = [];
        [$text, $html] = [null, null];
        foreach ($children as [$from, $to]) {
            [$headers, $body] = $this->head($from, $to);
            $slots = $this->part($headers, $body, $to, $depth + 1, $type === 'multipart/digest' ? 'message/rfc822' : 'text/plain');
            if ($type !== 'multipart/alternative') {
                array_push($out, ...$slots);

                continue;
            }
            // La última que se entienda es la más completa. Una puede traer varios pedazos (el iPhone, con una foto en medio).
            $page = implode("\n", array_filter(array_column($slots, 'html'), is_string(...)));
            $words = implode("\n", array_filter(array_column($slots, 'text'), is_string(...)));
            $html = trim($page) !== '' ? $page : $html;
            $text ??= trim($words) !== '' ? $words : null;
        }

        return $type === 'multipart/alternative' ? ($text === null && $html === null ? [] : [['text' => $text, 'html' => $html]]) : $out;
    }

    /** @param array<string, string> $params los datos de `Content-Type` */
    private function text(string $type, int $start, int $end, string $encoding, array $params): string
    {
        $bytes = self::content(substr($this->raw, $start, min($end - $start, self::TEXT_MAX * 2)), $encoding);
        $charset = $params['charset'] ?? null;
        if ($charset === null && $type === 'text/html' && preg_match('/<meta[^>]{0,200}charset\s*=\s*["\']?([\w-]+)/i', substr($bytes, 0, 4096), $m) === 1) {
            $charset = $m[1];
        }
        $text = str_replace(["\r\n", "\r", "\0"], ["\n", "\n", ''], MimeWords::utf8($bytes, $charset));
        if ($type === 'text/plain' && strtolower($params['format'] ?? '') === 'flowed') {
            $text = self::unflow($text, strtolower($params['delsp'] ?? '') === 'yes');
        }

        return mb_strcut($text, 0, self::TEXT_MAX);
    }

    private function attachment(MailHeaders $headers, string $type, ?string $name, int $start, int $end, string $encoding): MailAttachment
    {
        $mail = $type === 'message/rfc822' || $type === 'message/global';
        if ($name === null && $mail) {
            $name = mb_substr((string) $this->head($start, $end)[0]->get('subject'), 0, 80).'.eml';
        }
        $id = $headers->ids('content-id')[0] ?? trim((string) $headers->get('content-id'), "<> \t");

        return new MailAttachment(self::fileName((string) $name, $type), $type, $id !== '' ? $id : null, false, $mail, $this->raw, $start, $end, $encoding);
    }

    /** Sin rutas, sin letras que no se ven (una marca de dirección convierte «gpj.exe» en «exe.jpg») y con extensión. */
    private static function fileName(string $name, string $type): string
    {
        $name = (string) preg_replace('/[\p{Cc}\p{Cf}\p{Zl}\p{Zp}]+/u', '', $name);
        $name = (string) preg_replace('/^.*[\/\\\\]/s', '', $name);
        $name = trim((string) preg_replace('/[<>:"|?*\s]+/u', ' ', $name), ' .');
        $extension = self::EXTENSIONS[$type] ?? null;
        if ($name === '') {
            $name = 'archivo'.($extension !== null ? '.'.$extension : '');
        } elseif ($extension !== null && preg_match('/\.[A-Za-z0-9]{1,8}$/', $name) !== 1) {
            $name .= '.'.$extension;
        }
        if (mb_strlen($name) > 150) {
            preg_match('/\.[A-Za-z0-9]{1,8}$/', $name, $m);
            $name = rtrim(mb_substr($name, 0, 150 - mb_strlen($m[0] ?? ''))).($m[0] ?? '');
        }

        return $name;
    }

    /**
     * Las cabeceras de una parte y dónde empieza lo demás.
     *
     * @return array{0: MailHeaders, 1: int}
     */
    private function head(int $start, int $end): array
    {
        if ($start < $end && preg_match('/\G[ \t]*\r?\n/', $this->raw, $m, 0, $start) === 1) {
            return [new MailHeaders, $start + strlen($m[0])]; // sin cabeceras
        }
        $top = substr($this->raw, $start, min($end - $start, self::HEAD_MAX));
        if (preg_match('/\r?\n[ \t]*\r?\n/', $top, $m, PREG_OFFSET_CAPTURE) !== 1) {
            return [MailHeaders::parse($top), $end];
        }

        return [MailHeaders::parse(substr($top, 0, $m[0][1])), $start + $m[0][1] + strlen($m[0][0])];
    }

    /**
     * Las partes entre dos límites (`--abc`). Un correo cortado no trae el último: la parte llega hasta el final.
     *
     * @return list<array{0: int, 1: int}>
     */
    private function split(int $start, int $end, string $boundary): array
    {
        if ($boundary === '') {
            return [];
        }
        // Los límites van siempre al comienzo de un renglón: se busca solo ahí, y solo dentro de esta parte.
        $mark = "\n--".$boundary;
        $text = "\n".substr($this->raw, $start, $end - $start);
        $out = [];
        $open = null;
        for ($at = strpos($text, $mark); $at !== false; $at = strpos($text, $mark, $next - 1)) {
            $line = strpos($text, "\n", $at + 1);
            $next = $line === false ? strlen($text) : $line + 1;
            $rest = trim(substr($text, $at + strlen($mark), max(0, $next - $at - strlen($mark))));
            // «--abc» no es el límite «--abcd».
            if ($rest === '' || $rest === '--') {
                if ($open !== null) {
                    $out[] = [$open, max($open, $at > 0 && $text[$at - 1] === "\r" ? $at - 1 : $at)];
                }
                $open = $rest === '' ? $next : null;
                if ($rest === '--' || count($out) > self::MAX_PARTS) {
                    break;
                }
            }
            if ($line === false) {
                break;
            }
        }
        if ($open !== null && $open < strlen($text)) {
            $out[] = [$open, strlen($text)];
        }

        return array_map(fn (array $p): array => [$start + $p[0] - 1, $start + $p[1] - 1], $out);
    }

    /** Unos bytes como eran antes de mandarlos. */
    public static function content(string $bytes, string $encoding): string
    {
        return match ($encoding) {
            'base64' => (string) base64_decode($bytes),
            'quoted-printable' => quoted_printable_decode($bytes),
            default => $bytes,
        };
    }

    /** `format=flowed` (RFC 3676): un renglón que termina en espacio sigue en el de abajo, si los dos citan lo mismo. */
    private static function unflow(string $text, bool $deleteSpace): string
    {
        $out = [];
        $open = null; // cuántos «>» tiene el renglón que sigue abierto
        foreach (explode("\n", $text) as $line) {
            $depth = strspn($line, '>');
            $words = substr($line, $depth);
            $words = str_starts_with($words, ' ') ? substr($words, 1) : $words;
            $flows = str_ends_with($words, ' ') && $words !== '-- ';
            $piece = $flows && $deleteSpace ? substr($words, 0, -1) : $words;
            if ($open === $depth && $words !== '-- ') {
                $out[count($out) - 1] .= $piece;
            } else {
                $out[] = ($depth > 0 ? str_repeat('>', $depth).' ' : '').$piece;
            }
            $open = $flows ? $depth : null;
        }

        return implode("\n", array_map(rtrim(...), $out));
    }

    /** Cuándo dice que se escribió. Una fecha que no se entiende, o del futuro, no sirve. */
    private static function date(?string $value): ?CarbonImmutable
    {
        $value = trim((string) preg_replace('/\([^()]*\)/', '', (string) $value));
        if ($value === '') {
            return null;
        }
        try {
            $date = CarbonImmutable::parse($value)->utc();

            return $date->year >= 1990 && $date->lessThan(CarbonImmutable::now()->addDay()) ? $date : null;
        } catch (Throwable) {
            return null;
        }
    }
}
