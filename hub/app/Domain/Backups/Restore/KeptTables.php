<?php

declare(strict_types=1);

namespace App\Domain\Backups\Restore;

/**
 * Lo que no vuelve atrás al restaurar una copia en el mismo servidor (0.97.0, docs/despliegue.md §6.2): lo que ya pasó por
 * fuera de la base y no se puede deshacer. `growth-restore` lo saca de la base de hoy antes de cambiarla y lo pone encima de la
 * copia, y después `SettleRestore` quita lo que quedó sin dueño.
 *
 * - Lo que ya se envió y lo que la gente escribió: sin eso, a cada persona le volvería a llegar lo mismo.
 * - Por dónde va cada automatización, lo programado y las solicitudes de reseña y de encuesta: igual.
 * - Las bajas y los permisos: quien pidió no recibir más no puede volver a recibir.
 * - Las conexiones (canales, permisos de Google o Meta, sitios): sus claves cambian solas y las de la copia ya no sirven.
 * - La auditoría: quién hizo qué, y a quién se le borraron los datos.
 *
 * Son tablas con `REPLACE`: una fila de hoy reemplaza a la de la copia, y lo que hoy ya no está vuelve con la copia.
 */
final class KeptTables
{
    /** Días que puede llevar esperando un mensaje que después salió, se canceló o no se pudo enviar. */
    private const WAITING_DAYS = 10;

    /**
     * @param  string  $since  la hora de la copia, «AAAA-MM-DD HH:MM:SS» en UTC
     * @return array<string, string> tabla => condición de SQL, en el orden en que se cargan
     */
    public static function since(string $since): array
    {
        $changed = "updated_at >= '{$since}'";
        $waiting = date('Y-m-d H:i:s', strtotime($since.' UTC') - self::WAITING_DAYS * 86400);

        return [
            'sites' => $changed,
            'site_addresses' => $changed,
            'oauth_connections' => $changed,
            'channel_accounts' => $changed,
            'lead_ad_sources' => $changed,
            'agent_apps' => $changed,
            'conversations' => $changed,
            // De los mensajes viejos solo cambia lo que estaba esperando: el resto queda como en la copia.
            'messages' => "created_at >= '{$since}' OR sent_at >= '{$since}' OR ({$changed} AND created_at >= '{$waiting}')",
            // Una campaña a medias no se conserva: la de la copia queda en pausa para que alguien la mire.
            'campaigns' => "{$changed} AND status IN ('sent', 'cancelled')",
            'campaign_recipients' => $changed,
            'flow_runs' => $changed,
            'flow_run_steps' => "executed_at >= '{$since}'",
            'flow_watches' => $changed,
            'flow_watch_hits' => "entered_at >= '{$since}'",
            'product_watches' => $changed,
            'inbox_scheduled_messages' => $changed,
            'review_requests' => $changed,
            'survey_requests' => $changed,
            'contact_consents' => $changed,
            'consent_events' => "created_at >= '{$since}'",
            'suppressions' => "created_at >= '{$since}'",
            'audit_logs' => "created_at >= '{$since}'",
        ];
    }
}
