<?php

declare(strict_types=1);

namespace App\Domain\Messaging\Enums;

/**
 * Canales de mensajería (M07). Messenger e Instagram (Fase 5) solo conversan desde la bandeja: nunca marketing.
 * El chat de la web (0.21.0, docs/diseno/chat-web.md) es el agente atendiendo en el sitio: solo servicio, sin ventana.
 * Los avisos del navegador (0.57.0, `Messaging\Push`) son marketing a una suscripción de push web: sin conversación,
 * sin plantillas y sin `message.*`.
 * La página de LinkedIn (0.66.0, `LinkedInPageDriver`) solo trae los comentarios de la página a «Comentarios»: no manda
 * mensajes ni tiene conversación.
 * El correo conversa desde la 0.96.0 (docs/diseno/correo-que-entra.md): lo que un cliente escribe a una dirección del negocio es un chat. Pero
 * no toda cuenta de correo tiene chats: las que envían no, y las que reciben no envían. Si importa cuál, se le pregunta a la cuenta
 * (`ChannelAccount::holdsChats`, `scopeSends`) y no al canal.
 */
enum Channel: string
{
    case Email = 'email';
    case WhatsApp = 'whatsapp';
    case Sms = 'sms';
    case Messenger = 'messenger';
    case Instagram = 'instagram';
    case Web = 'web';
    case Push = 'push';
    case LinkedIn = 'linkedin';

    /** Canales de Meta por mensaje directo: identidad por página (PSID/IGSID), ventana de 24 h y sin marketing (M11). */
    public function isSocial(): bool
    {
        return $this === self::Messenger || $this === self::Instagram;
    }

    /** Nombre para el dueño del negocio (correos y avisos). */
    public function label(): string
    {
        return match ($this) {
            self::Email => __('correo'),
            self::WhatsApp => 'WhatsApp',
            self::Sms => 'SMS',
            self::Messenger => 'Messenger',
            self::Instagram => 'Instagram',
            self::Web => __('chat de la web'),
            self::Push => __('avisos del navegador'),
            self::LinkedIn => 'LinkedIn',
        };
    }

    /** Canales con conversación en la bandeja (todos con ventana de 24 h menos el chat de la web y el correo). */
    public function isConversational(): bool
    {
        return $this === self::WhatsApp || $this->isSocial() || $this === self::Web || $this === self::Email;
    }

    /** Canal sin ventana de atención: el visitante está en la página (0.21.0) o escribió un correo (0.96.0), y se le responde siempre. */
    public function hasNoWindow(): bool
    {
        return $this === self::Web || $this === self::Email;
    }
}
