<?php

declare(strict_types=1);

namespace App\Domain\Messaging\Support;

/**
 * Si la plataforma ofrece conectar WhatsApp por una vía no oficial (Zender e Imagina Whats, cumplimiento.md §5.2).
 * Plataforma → Ajustes → Meta («Ofrecer WhatsApp no oficial», `igr-messaging.unofficial_whatsapp`). Apagado, Conexiones
 * no muestra esas opciones y el hub rechaza conectar números nuevos por ahí; los números que ya están conectados siguen
 * enviando y recibiendo, y se pueden revisar o desconectar.
 */
final class UnofficialWhatsApp
{
    public static function enabled(): bool
    {
        return (bool) config('igr-messaging.unofficial_whatsapp', true);
    }

    /** Corta con 403 si está apagado. */
    public static function ensureEnabled(): void
    {
        abort_unless(self::enabled(), 403, __('Esta plataforma solo conecta WhatsApp por la API oficial de Meta.'));
    }
}
