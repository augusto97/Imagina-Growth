<?php

declare(strict_types=1);

namespace App\Domain\Messaging\Support;

use InvalidArgumentException;

/**
 * Mensajes interactivos de WhatsApp (Cloud API): botones de respuesta y listas.
 * Arma el objeto `interactive` del cuerpo de `POST /{phone-number-id}/messages`
 * recortando cada texto a los límites de Meta, y su versión en texto para los
 * canales que no los muestran (Zender) y para la historia de la conversación.
 *
 * Límites verificados en la documentación oficial el 20 de noviembre de 2026:
 * - Lista: https://developers.facebook.com/documentation/business-messaging/whatsapp/messages/interactive-list-messages
 *   cuerpo 4.096, encabezado y pie 60, botón 20, hasta 10 secciones y 10 filas en total,
 *   título de sección 24, ID de fila 200, título de fila 24 y descripción 72.
 * - Botones: https://developers.facebook.com/documentation/business-messaging/whatsapp/messages/interactive-reply-buttons-messages
 *   hasta 3 botones, ID 256, título 20 (únicos entre sí), cuerpo 1.024 y pie 60.
 * - Solo son mensajes de servicio: van dentro de la ventana de atención de 24 h
 *   (https://developers.facebook.com/documentation/business-messaging/whatsapp/messages/send-messages);
 *   fuera de ella solo salen plantillas aprobadas. El despachador lo hace cumplir (SendPolicy).
 *
 * La respuesta llega por el webhook como `interactive.button_reply` o `interactive.list_reply`
 * con el `id` y el `title` elegidos (MetaCloudDriver los deja en `button_payload` y `text`).
 */
final class WhatsAppInteractive
{
    public const LIST_BODY = 4096;

    public const LIST_BUTTON = 20;

    public const LIST_MAX_ROWS = 10;

    public const LIST_MAX_SECTIONS = 10;

    public const SECTION_TITLE = 24;

    public const ROW_ID = 200;

    public const ROW_TITLE = 24;

    public const ROW_DESCRIPTION = 72;

    public const BUTTONS_BODY = 1024;

    public const BUTTONS_MAX = 3;

    public const BUTTON_ID = 256;

    public const BUTTON_TITLE = 20;

    public const FOOTER = 60;

    /** «¿Te podemos llamar?» (0.36.0): el mensaje interactivo de Meta que pide permiso para llamar por WhatsApp. */
    public const CALL_PERMISSION = 'call_permission_request';

    /**
     * Formulario de WhatsApp (WhatsApp Flows, 0.52.0): el botón que abre el formulario publicado.
     * https://developers.facebook.com/documentation/business-messaging/whatsapp/flows/guides/sendingaflow
     * Meta aconseja un botón de hasta 30 caracteres sin emojis; el cuerpo, como el de los botones, 1.024.
     */
    public const FLOW = 'flow';

    public const FLOW_CTA = 30;

    /**
     * Carrusel de productos (0.52.0), fuera de plantilla y dentro de la ventana de 24 h: de 2 a 10 tarjetas con foto,
     * texto de 160 y un botón de enlace de 20; el cuerpo, 1.024.
     * https://developers.facebook.com/documentation/business-messaging/whatsapp/messages/interactive-media-carousel-messages
     */
    public const CAROUSEL = 'carousel';

    public const CAROUSEL_MIN = 2;

    public const CAROUSEL_MAX = 10;

    public const CARD_BODY = 160;

    public const CARD_BUTTON = 20;

    /**
     * Un botón que abre un enlace (0.93.0), fuera de plantilla y dentro de la ventana de 24 h: un solo botón de 20, el cuerpo de 1.024 y el
     * pie de 60.
     * https://developers.facebook.com/documentation/business-messaging/whatsapp/messages/interactive-cta-url-messages
     */
    public const LINK = 'cta_url';

    public const LINK_BUTTON = 20;

    /** El título de texto de un mensaje con botones. */
    public const HEADER = 60;

    /**
     * Botones de respuesta (1 a 3).
     *
     * @param  list<array{id: string, title: string}>  $buttons
     * @return array<string, mixed>
     */
    public static function buttons(string $body, array $buttons, ?string $footer = null): array
    {
        $out = [];
        $titles = [];
        foreach (array_slice($buttons, 0, self::BUTTONS_MAX) as $b) {
            $id = self::id($b['id'], self::BUTTON_ID);
            $title = self::cut($b['title'], self::BUTTON_TITLE);
            if ($id === '' || $title === '' || in_array($title, $titles, true)) {
                throw new InvalidArgumentException('Cada botón necesita un ID y un título únicos.');
            }
            $titles[] = $title;
            $out[] = ['type' => 'reply', 'reply' => ['id' => $id, 'title' => $title]];
        }
        if ($out === []) {
            throw new InvalidArgumentException('Un mensaje con botones necesita al menos uno.');
        }

        return array_filter([
            'type' => 'button',
            'body' => ['text' => self::cut($body, self::BUTTONS_BODY)],
            'footer' => $footer !== null && trim($footer) !== '' ? ['text' => self::cut($footer, self::FOOTER)] : null,
            'action' => ['buttons' => $out],
        ], fn ($v) => $v !== null);
    }

    /**
     * Un botón que abre un enlace (0.93.0).
     *
     * @return array<string, mixed>
     */
    public static function link(string $body, string $button, string $url, ?string $footer = null): array
    {
        $button = self::cut($button, self::LINK_BUTTON);
        if (trim($body) === '' || $button === '' || preg_match('#^https?://#i', $url) !== 1) {
            throw new InvalidArgumentException('Un botón de enlace necesita un mensaje, su texto y una dirección.');
        }

        return array_filter([
            'type' => self::LINK,
            'body' => ['text' => self::cut($body, self::BUTTONS_BODY)],
            'footer' => $footer !== null && trim($footer) !== '' ? ['text' => self::cut($footer, self::FOOTER)] : null,
            'action' => ['name' => self::LINK, 'parameters' => ['display_text' => $button, 'url' => $url]],
        ], fn ($v) => $v !== null);
    }

    /**
     * El mismo mensaje con un título o con una foto, un video o un documento arriba (0.93.0).
     *
     * @param  array<string, mixed>  $interactive
     * @param  array{type: string, url: string}|null  $media
     * @return array<string, mixed>
     */
    public static function withHeader(array $interactive, ?string $title, ?array $media = null): array
    {
        $header = match (true) {
            $media !== null => ['type' => $media['type'], $media['type'] => ['link' => $media['url']]],
            $title !== null && trim($title) !== '' => ['type' => 'text', 'text' => self::cut($title, self::HEADER)],
            default => null,
        };

        return $header === null ? $interactive : ['type' => $interactive['type'] ?? '', 'header' => $header] + $interactive;
    }

    /**
     * Lista con secciones (máximo 10 filas en total). El título solo hace falta con más de una.
     *
     * @param  list<array{title?: string, rows: list<array{id: string, title: string, description?: string|null}>}>  $sections
     * @return array<string, mixed>
     */
    public static function list(string $body, string $button, array $sections, ?string $footer = null): array
    {
        $left = self::LIST_MAX_ROWS;
        $out = [];
        foreach (array_slice($sections, 0, self::LIST_MAX_SECTIONS) as $section) {
            $rows = [];
            foreach ($section['rows'] as $row) {
                if ($left === 0) {
                    break;
                }
                $id = self::id($row['id'], self::ROW_ID);
                $title = self::cut($row['title'], self::ROW_TITLE);
                if ($id === '' || $title === '') {
                    continue;
                }
                $description = isset($row['description']) ? self::cut((string) $row['description'], self::ROW_DESCRIPTION) : '';
                $rows[] = array_filter(['id' => $id, 'title' => $title, 'description' => $description !== '' ? $description : null], fn ($v) => $v !== null);
                $left--;
            }
            if ($rows !== []) {
                // Meta solo pide el título cuando hay más de una sección: si no dice nada nuevo, no va.
                $title = self::cut($section['title'] ?? '', self::SECTION_TITLE);
                $out[] = $title !== '' ? ['title' => $title, 'rows' => $rows] : ['rows' => $rows];
            }
        }
        if ($out === []) {
            throw new InvalidArgumentException('Una lista necesita al menos una opción.');
        }

        return array_filter([
            'type' => 'list',
            'body' => ['text' => self::cut($body, self::LIST_BODY)],
            'footer' => $footer !== null && trim($footer) !== '' ? ['text' => self::cut($footer, self::FOOTER)] : null,
            'action' => ['button' => self::cut($button, self::LIST_BUTTON), 'sections' => $out],
        ], fn ($v) => $v !== null);
    }

    /**
     * El mismo mensaje con otro cuerpo (p. ej. la respuesta del agente sobre las opciones que armó una herramienta).
     *
     * @param  array<string, mixed>  $interactive
     * @return array<string, mixed>
     */
    public static function withBody(array $interactive, string $body): array
    {
        $limit = ($interactive['type'] ?? '') === 'list' ? self::LIST_BODY : self::BUTTONS_BODY;
        $interactive['body'] = ['text' => self::cut($body, $limit)];

        return $interactive;
    }

    /**
     * Texto con las opciones, para los canales que no muestran botones ni listas y para la historia.
     *
     * @param  array<string, mixed>  $interactive
     */
    public static function asText(array $interactive): string
    {
        $lines = [trim((string) ($interactive['body']['text'] ?? ''))];
        if (($interactive['type'] ?? '') === self::FLOW) {
            $lines[] = '📋 '.(string) ($interactive['action']['parameters']['flow_cta'] ?? '');
        } elseif (($interactive['type'] ?? '') === self::CAROUSEL) {
            foreach ((array) ($interactive['action']['cards'] ?? []) as $card) {
                $lines[] = '• '.trim((string) ($card['body']['text'] ?? '')).' '.(string) ($card['action']['parameters']['url'] ?? '');
            }
        } elseif (($interactive['type'] ?? '') === self::LINK) {
            $lines[] = (string) ($interactive['action']['parameters']['display_text'] ?? '').': '.(string) ($interactive['action']['parameters']['url'] ?? '');
        } elseif (($interactive['type'] ?? '') === 'list') {
            foreach ((array) ($interactive['action']['sections'] ?? []) as $section) {
                $heading = (string) ($section['title'] ?? '');
                foreach ((array) ($section['rows'] ?? []) as $row) {
                    // «Ver otros días» en la sección «Otros días»: sin repetirlo (0.79.0, igual que al numerarlas).
                    $lines[] = '• '.(mb_stripos((string) $row['title'], $heading) !== false ? $row['title'] : $heading.' · '.$row['title']);
                }
            }
        } else {
            foreach ((array) ($interactive['action']['buttons'] ?? []) as $b) {
                $lines[] = '• '.$b['reply']['title'];
            }
        }

        return trim(implode("\n", array_filter($lines, fn ($l) => $l !== '')));
    }

    /** ¿Es un objeto `interactive` que este módulo sabe enviar? */
    /**
     * «¿Te podemos llamar?» (0.36.0, docs/diseno/llamadas-whatsapp.md §3.2): solo dentro de la ventana de 24 h; fuera de
     * ella va una plantilla con el componente de permiso. La respuesta llega como `call_permission_reply`.
     * https://developers.facebook.com/documentation/business-messaging/whatsapp/calling/user-call-permissions
     *
     * @return array<string, mixed>
     */
    public static function callPermission(string $body): array
    {
        $body = trim($body);
        if ($body === '') {
            throw new InvalidArgumentException('El mensaje no puede estar vacío.');
        }

        return [
            'type' => self::CALL_PERMISSION,
            'action' => ['name' => self::CALL_PERMISSION],
            'body' => ['text' => self::cut($body, self::BUTTONS_BODY)],
        ];
    }

    /**
     * Abrir un formulario publicado. `$data` llena la pantalla (agendar: el servicio y los horarios); vacío, no va.
     * La respuesta llega como `interactive.nfm_reply` con el mismo `flow_token`.
     *
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    public static function flow(string $body, string $cta, string $flowId, string $token, string $screen, array $data = [], ?string $footer = null): array
    {
        $body = trim($body);
        if ($body === '' || trim($flowId) === '' || trim($token) === '') {
            throw new InvalidArgumentException('Un formulario necesita un mensaje, el formulario y su token.');
        }
        $payload = ['screen' => $screen];
        if ($data !== []) {
            $payload['data'] = $data;
        }

        return array_filter([
            'type' => self::FLOW,
            'body' => ['text' => self::cut($body, self::BUTTONS_BODY)],
            'footer' => $footer !== null && trim($footer) !== '' ? ['text' => self::cut($footer, self::FOOTER)] : null,
            'action' => ['name' => 'flow', 'parameters' => [
                'flow_message_version' => '3',
                'flow_token' => $token,
                'flow_id' => $flowId,
                'flow_cta' => self::cut($cta, self::FLOW_CTA),
                'flow_action' => 'navigate',
                'flow_action_payload' => $payload,
            ]],
        ], fn ($v) => $v !== null);
    }

    /**
     * Carrusel de tarjetas con foto (https) y un botón de enlace cada una.
     *
     * @param  list<array{image: string, body: string, button: string, url: string}>  $cards
     * @return array<string, mixed>
     */
    public static function carousel(string $body, array $cards): array
    {
        $out = [];
        foreach (array_slice($cards, 0, self::CAROUSEL_MAX) as $card) {
            if (! str_starts_with($card['image'], 'https://') || ! preg_match('#^https?://#', $card['url'])) {
                continue;
            }
            $out[] = [
                'card_index' => count($out),
                'type' => 'cta_url',
                'header' => ['type' => 'image', 'image' => ['link' => $card['image']]],
                'body' => ['text' => self::cut($card['body'], self::CARD_BODY)],
                'action' => ['name' => 'cta_url', 'parameters' => ['display_text' => self::cut($card['button'], self::CARD_BUTTON), 'url' => $card['url']]],
            ];
        }
        if (count($out) < self::CAROUSEL_MIN || trim($body) === '') {
            throw new InvalidArgumentException('Un carrusel necesita un mensaje y al menos dos tarjetas con foto.');
        }

        return ['type' => self::CAROUSEL, 'body' => ['text' => self::cut($body, self::BUTTONS_BODY)], 'action' => ['cards' => $out]];
    }

    public static function valid(mixed $interactive): bool
    {
        if (! is_array($interactive) || ! is_string($interactive['body']['text'] ?? null) || trim($interactive['body']['text']) === '') {
            return false;
        }

        return match ($interactive['type'] ?? null) {
            'button' => is_array($interactive['action']['buttons'] ?? null) && $interactive['action']['buttons'] !== [],
            'list' => is_array($interactive['action']['sections'] ?? null) && $interactive['action']['sections'] !== [] && is_string($interactive['action']['button'] ?? null),
            self::CALL_PERMISSION => ($interactive['action']['name'] ?? null) === self::CALL_PERMISSION,
            self::FLOW => ($interactive['action']['name'] ?? null) === 'flow' && is_string($interactive['action']['parameters']['flow_id'] ?? null)
                && is_string($interactive['action']['parameters']['flow_token'] ?? null),
            self::CAROUSEL => is_array($interactive['action']['cards'] ?? null) && count($interactive['action']['cards']) >= self::CAROUSEL_MIN,
            self::LINK => ($interactive['action']['name'] ?? null) === self::LINK && is_string($interactive['action']['parameters']['url'] ?? null)
                && is_string($interactive['action']['parameters']['display_text'] ?? null),
            default => false,
        };
    }

    /** Un ID no se recorta: si no cabe, el que llama armó mal la opción. */
    private static function id(string $id, int $max): string
    {
        $id = trim($id);
        if (mb_strlen($id) > $max) {
            throw new InvalidArgumentException('El ID de la opción es demasiado largo.');
        }

        return $id;
    }

    private static function cut(string $text, int $max): string
    {
        $text = trim((string) preg_replace('/[ \t]+/u', ' ', $text));

        return mb_strlen($text) <= $max ? $text : rtrim(mb_substr($text, 0, $max - 1)).'…';
    }
}
