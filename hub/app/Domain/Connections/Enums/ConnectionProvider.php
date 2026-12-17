<?php

declare(strict_types=1);

namespace App\Domain\Connections\Enums;

/**
 * Proveedores de conexiones con un clic (docs/auditoria-2026-11.md §6):
 * - `meta`: Facebook Login for Business (anuncios, conjunto de datos o píxel, páginas e Instagram).
 * - `meta_whatsapp`: Embedded Signup de WhatsApp (una conexión por cuenta de WhatsApp Business).
 * - `google`: un solo OAuth de la plataforma para Google Ads (Data Manager), Analytics y Calendar.
 * - `tiktok`: TikTok for Business (Events API, audiencias y gasto).
 * - `linkedin`: LinkedIn (0.66.0): leads de formularios de anuncios, conversiones y la página de empresa.
 * - `microsoft`: el calendario de Outlook o Microsoft 365 de una persona de la agenda, para crear las reuniones de
 *   Microsoft Teams de sus citas (0.60.0). Solo se conecta desde la agenda, no desde Conexiones.
 */
enum ConnectionProvider: string
{
    case Meta = 'meta';
    case MetaWhatsApp = 'meta_whatsapp';
    case Google = 'google';
    case TikTok = 'tiktok';
    case Microsoft = 'microsoft';
    case LinkedIn = 'linkedin';

    public function label(): string
    {
        return match ($this) {
            self::Meta => 'Meta',
            self::MetaWhatsApp => 'WhatsApp',
            self::Google => 'Google',
            self::TikTok => 'TikTok',
            self::Microsoft => 'Microsoft',
            self::LinkedIn => 'LinkedIn',
        };
    }

    /** Si tiene tarjeta en Configuración → Conexiones. Microsoft solo sirve para el calendario de la agenda. */
    public function onConnectionsPage(): bool
    {
        return $this !== self::Microsoft;
    }

    /** Si se conecta con la redirección de OAuth ({APP_URL}/oauth/{proveedor}/callback). WhatsApp usa la ventana de Meta. */
    public function usesRedirect(): bool
    {
        return $this !== self::MetaWhatsApp;
    }

    public function callbackUrl(): string
    {
        return rtrim((string) config('app.url'), '/').'/oauth/'.$this->value.'/callback';
    }
}
