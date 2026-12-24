<?php

declare(strict_types=1);

namespace App\Domain\Messaging\Support;

/**
 * Una plantilla de WhatsApp como mensaje del chat (0.94.0, docs/diseno/reglas-y-ritmo.md §7): el mismo título o archivo, el mismo texto con los
 * datos de la persona, el mismo pie y los mismos botones, sin pasar por la plantilla. Solo si cabe todo: un mensaje del chat lleva hasta tres
 * respuestas **o** un enlace, y con botones o archivo el texto es más corto. Llamar, copiar un código, un formulario, el catálogo, un carrusel
 * o una oferta con reloj no existen fuera de una plantilla: esa sale como plantilla. Los límites son los de `WhatsAppInteractive`.
 */
final class WaTemplateChat
{
    /** Un texto sin botones ni archivo. */
    private const TEXT = 4096;

    private const FILES = ['IMAGE' => 'image', 'VIDEO' => 'video', 'DOCUMENT' => 'document'];

    /**
     * ¿Puede salir alguna vez como mensaje del chat? Con los datos de una persona todavía puede quedar largo y no caber (`of`).
     *
     * @param  list<array<string, mixed>>  $template  sus componentes en Meta (`wa_templates.components`)
     */
    public static function fits(array $template): bool
    {
        $shape = self::shape($template);

        return $shape !== null && mb_strlen(WaTemplateText::fill($shape['body'], [])) <= self::limit($shape);
    }

    /**
     * El mensaje para esa persona, con sus enlaces medidos, o null si no cabe (y entonces no queda ningún enlace creado).
     *
     * @param  list<array<string, mixed>>  $template  sus componentes en Meta
     * @param  list<array<string, mixed>>  $components  los datos de la persona en el formato de la Cloud API
     * @return array{text: string, interactive: array<string, mixed>|null, media: array{type: string, url: string}|null}|null
     */
    public static function of(array $template, array $components, LinkRewriter $links): ?array
    {
        $shape = self::shape($template);
        if ($shape === null) {
            return null;
        }
        ['params' => $params, 'buttons' => $values, 'media' => $media] = WaTemplateText::values($components);
        $header = self::filled($shape['header'], $params['header'] ?? []);
        $body = self::filled($shape['body'], $params['body'] ?? []);
        $footer = self::filled($shape['footer'], $params['footer'] ?? []);
        if ($body === null || $body === '' || $header === null || $footer === null) {
            return null;
        }
        if ($shape['file'] !== null && ($media === null || $media['type'] !== $shape['file'] || ! str_starts_with(strtolower($media['url']), 'https://'))) {
            return null;
        }
        $media = $shape['file'] !== null ? $media : null;

        if ($shape['buttons'] === []) {
            $text = implode("\n\n", array_filter([$header !== '' ? '*'.str_replace('*', '', $header).'*' : '', $body, $footer], fn (string $p): bool => $p !== ''));
            $limit = self::limit($shape);

            return mb_strlen($text) > $limit ? null : ['text' => (string) $links->textWithin($text, $limit, false), 'interactive' => null, 'media' => $media];
        }

        $limit = self::limit($shape);
        if (mb_strlen($body) > $limit || mb_strlen($header) > WhatsAppInteractive::HEADER || mb_strlen($footer) > WhatsAppInteractive::FOOTER) {
            return null;
        }
        $link = $shape['buttons'][0]['url'] !== null;
        $url = $link ? WaTemplateText::url($shape['buttons'][0], $values[0] ?? '') : '';
        $replies = [];
        foreach ($link ? [] : $shape['buttons'] as $i => $button) {
            // El mismo dato que devuelve el botón de la plantilla; sin uno, Meta devuelve su texto.
            $id = trim($values[$i] ?? '');
            $replies[] = ['id' => $id !== '' ? $id : $button['text'], 'title' => $button['text']];
        }
        if ($link && (preg_match('#^https?://\S+$#', $url) !== 1 || (str_contains($shape['buttons'][0]['url'] ?? '', '{{') && ($values[0] ?? '') === ''))) {
            return null;
        }
        if (array_filter($replies, fn (array $r): bool => mb_strlen($r['id']) > WhatsAppInteractive::BUTTON_ID) !== []) {
            return null;
        }

        // Ya se sabe que cabe: se miden los enlaces.
        $body = (string) $links->textWithin($body, $limit, false);
        $interactive = $link ? WhatsAppInteractive::link($body, $shape['buttons'][0]['text'], $links->url($url), $footer) : WhatsAppInteractive::buttons($body, $replies, $footer);
        $lines = $link ? [$shape['buttons'][0]['text'].': '.$interactive['action']['parameters']['url']] : array_map(fn (array $r): string => '• '.$r['title'], $replies);

        return [
            'text' => implode("\n\n", array_filter([$header, $body, $footer, implode("\n", $lines)], fn (string $p): bool => $p !== '')),
            'interactive' => WhatsAppInteractive::withHeader($interactive, $header, $media),
            'media' => $media,
        ];
    }

    /**
     * Las partes de la plantilla, o null si trae algo que no existe en un mensaje del chat.
     *
     * @param  list<array<string, mixed>>  $template
     * @return array{header: string, file: string|null, body: string, footer: string, buttons: list<array{text: string, url: string|null}>}|null
     */
    private static function shape(array $template): ?array
    {
        $out = ['header' => '', 'file' => null, 'body' => '', 'footer' => '', 'buttons' => []];
        foreach ($template as $part) {
            $text = is_string($part['text'] ?? null) ? trim($part['text']) : '';
            switch (strtoupper((string) ($part['type'] ?? ''))) {
                case 'HEADER':
                    $format = strtoupper((string) ($part['format'] ?? 'TEXT'));
                    if ($format !== 'TEXT' && ! isset(self::FILES[$format])) {
                        return null; // una ubicación, un GIF…
                    }
                    $out['header'] = $format === 'TEXT' ? $text : '';
                    $out['file'] = self::FILES[$format] ?? null;
                    break;
                case 'BODY':
                    $out['body'] = $text;
                    break;
                case 'FOOTER':
                    $out['footer'] = $text;
                    break;
                case 'BUTTONS':
                    $buttons = self::buttons(array_values((array) ($part['buttons'] ?? [])));
                    if ($buttons === null) {
                        return null;
                    }
                    $out['buttons'] = $buttons;
                    break;
                default:
                    return null; // carrusel, oferta con reloj, permiso para llamar…
            }
        }

        return $out['body'] === '' ? null : $out;
    }

    /**
     * @param  list<mixed>  $buttons
     * @return list<array{text: string, url: string|null}>|null
     */
    private static function buttons(array $buttons): ?array
    {
        $out = [];
        foreach ($buttons as $button) {
            $type = is_array($button) ? strtoupper((string) ($button['type'] ?? '')) : '';
            $text = is_array($button) ? trim((string) ($button['text'] ?? '')) : '';
            $url = is_array($button) && $type === 'URL' ? (string) ($button['url'] ?? '') : null;
            // Un enlace va solo; las respuestas, hasta tres y sin repetir el texto.
            if (! in_array($type, ['QUICK_REPLY', 'URL'], true) || $text === '' || mb_strlen($text) > WhatsAppInteractive::BUTTON_TITLE || in_array($text, array_column($out, 'text'), true)
                || ($type === 'URL' && count($buttons) > 1)) {
                return null;
            }
            $out[] = ['text' => $text, 'url' => $url];
        }

        return count($out) > WhatsAppInteractive::BUTTONS_MAX ? null : $out;
    }

    /** @param  array{file: string|null, buttons: list<array{text: string, url: string|null}>}  $shape */
    private static function limit(array $shape): int
    {
        return $shape['buttons'] !== [] || $shape['file'] !== null ? WhatsAppInteractive::BUTTONS_BODY : self::TEXT;
    }

    /**
     * El texto con sus datos, o null si le falta alguno.
     *
     * @param  array<int|string, string>  $params
     */
    private static function filled(string $text, array $params): ?string
    {
        preg_match_all('/\{\{\s*([A-Za-z0-9_]+)\s*\}\}/', $text, $m);

        return array_diff($m[1], array_map('strval', array_keys($params))) === [] ? trim(WaTemplateText::fill($text, $params)) : null;
    }
}
