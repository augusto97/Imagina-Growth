<?php

declare(strict_types=1);

namespace App\Domain\Messaging\Channels\Data;

/**
 * Lo que el job de envío le pasa al driver: el destino y el contenido ya
 * renderizado, con los enlaces rastreados. `headers` son cabeceras extra del
 * correo (List-Unsubscribe y List-Unsubscribe-Post en el marketing).
 * `interactive` es el objeto de botones o lista de WhatsApp (WhatsAppInteractive);
 * los drivers que no lo muestran mandan `text`, que ya trae las opciones.
 * `media` es un archivo suelto ({type: image|video|document|audio, url, filename?}) que va con
 * `text` como pie: el despachador solo lo pone si el proveedor lo manda (ChannelCapabilities). Los
 * archivos que manda el equipo desde la bandeja (0.9.0) llevan el nombre con el que los ve el cliente; una nota de voz
 * grabada en la bandeja (0.37.0) es un audio Ogg con Opus con `voice: true`.
 * `replyTo` (0.27.0) es el ID del proveedor del mensaje que se cita («Responder a este mensaje»): Meta Cloud lo manda en
 * `context.message_id` e Imagina Whats en `reply_to_message_id`; los demás lo ignoran y el mensaje sale sin cita.
 * `push` (0.57.0) es el aviso del navegador (`{title, body, url, image, ttl, topic}`, `url` ya rastreada); solo lo usa
 * `WebPushDriver`, con `to` = el ID público de la suscripción (`sps_…`).
 * `round` (0.77.0): cuántas veces lo rechazó el proveedor por un problema de la cuenta ya arreglado. Imagina Whats, BulkGate
 * y Resend guardan un día la respuesta de cada clave: con la misma, contestarían otra vez el rechazo (`HoldMessage`).
 * `options` (0.80.0) son las opciones que `text` ya trae numeradas (`NumberedOptions`): Messenger e Instagram las muestran
 * además como respuestas rápidas.
 * `mail` (0.96.0) es lo propio de la respuesta a un correo (`MailReply`): con qué dirección sale, a cuál se contesta y a qué hilo va. Solo lo
 * miran los que envían correo. `cc` son las personas en copia y `files`, sus archivos (los lee del disco `EmailBuilder`).
 */
final class OutgoingMessage
{
    /**
     * @param  array<string, string>  $headers
     * @param  list<array<string, mixed>>  $waComponents
     * @param  array<string, mixed>|null  $interactive
     * @param  array{type: string, url: string, filename?: string, voice?: bool}|null  $media
     * @param  array{lat: float, lng: float, name?: string, address?: string}|null  $location  la ubicación del local (0.32.0, C6), solo si el proveedor la manda
     * @param  array{title?: string, body?: string, url?: string|null, image?: string|null, ttl?: int, topic?: string|null}|null  $push  el aviso del navegador (0.57.0)
     * @param  list<array{n: int, id: string, title: string}>  $options
     * @param  array{from?: string, reply_to?: string, in_reply_to?: string, references?: list<string>}  $mail  la respuesta a un correo (0.96.0)
     * @param  list<array{email: string, name?: string}>  $cc
     * @param  list<array{path: string, name: string, mime: string}>  $files
     */
    public function __construct(
        public readonly string $messageId,
        public readonly string $to,
        public readonly bool $isMarketing,
        public readonly ?string $subject = null,
        public readonly ?string $html = null,
        public readonly ?string $text = null,
        public readonly array $headers = [],
        public readonly ?string $waTemplateName = null,
        public readonly ?string $waLanguage = null,
        public readonly array $waComponents = [],
        public readonly ?string $messagingTag = null, // Fase 5: Messenger e Instagram fuera de la ventana de 24 h (`HUMAN_AGENT`, solo personas)
        public readonly ?array $interactive = null,
        public readonly ?array $media = null,
        public readonly ?string $replyTo = null,
        public readonly ?array $location = null,
        public readonly ?array $push = null,
        public readonly int $round = 0,
        public readonly array $options = [],
        public readonly array $mail = [],
        public readonly array $cc = [],
        public readonly array $files = [],
    ) {}

    /** @return array<string, string> las cabeceras que dejan la respuesta en el hilo del buzón de la persona; ninguna si no responde un correo */
    public function threadHeaders(): array
    {
        $ids = fn (string ...$ids): string => implode(' ', array_map(fn (string $id): string => '<'.$id.'>', $ids));

        return array_filter(['In-Reply-To' => $ids(...array_filter([$this->mail['in_reply_to'] ?? null])), 'References' => $ids(...($this->mail['references'] ?? []))]);
    }

    /** La clave de idempotencia para el proveedor: la misma en cada reintento y otra después de un rechazo de la cuenta. */
    public function idempotencyKey(): string
    {
        return $this->messageId.($this->round > 0 ? '-'.$this->round : '');
    }
}
