<?php

declare(strict_types=1);

namespace App\Domain\Inbox\Support;

use App\Domain\Consent\Policy\PolicyDecision;
use App\Domain\Workspaces\Models\Workspace;
use Carbon\CarbonImmutable;

/**
 * Un envío que ahora no puede salir y después sí (0.84.0, auditoría C22): por qué y desde cuándo, en palabras y en la hora del
 * negocio, y esa misma hora para dejarlo programado (el `at` de `InboxLaterController::schedule`). La API pública sigue
 * respondiendo con la fecha exacta (`ApiChatSend`).
 */
final class NotYet
{
    /** «Los domingos no salen mensajes comerciales. Puede salir desde el lunes 23 de noviembre a las 7:00 a. m.» */
    public static function message(Workspace $workspace, ?string $reason, ?string $until): string
    {
        $at = self::minute($until);

        return self::why($reason).' '.($at !== null ? __('Puede salir desde el :at.', ['at' => rtrim(LaterTimes::words($workspace, $at), '.')]) : __('Inténtalo más tarde.'));
    }

    /** El motivo, en una frase para quien atiende el chat. */
    public static function why(?string $reason): string
    {
        return match ($reason) {
            PolicyDecision::OUTSIDE_HOURS => __('Es fuera del horario permitido para mensajes comerciales.'),
            PolicyDecision::SUNDAY => __('Los domingos no salen mensajes comerciales.'),
            PolicyDecision::HOLIDAY => __('Hoy es festivo: no salen mensajes comerciales.'),
            PolicyDecision::FREQUENCY_DAY => __('Esta persona ya recibió hoy los mensajes comerciales que le tocan.'),
            PolicyDecision::FREQUENCY_WEEK, PolicyDecision::FREQUENCY_CHANNEL_WEEK => __('Esta persona ya recibió esta semana los mensajes comerciales que le tocan.'),
            PolicyDecision::FREQUENCY_PREFERENCE => __('Esta persona pidió recibir menos mensajes comerciales.'),
            PolicyDecision::META_MARKETING_LIMIT => __('Meta no le entregó un mensaje comercial hace poco: hay que esperar un día.'),
            PolicyDecision::ACTIVE_CHAT => __('Esta persona está conversando con el negocio: los mensajes comerciales esperan a que termine.'),
            PolicyDecision::CHANNEL_RECONNECTING => __('Meta está reconectando este número.'),
            PolicyDecision::CHANNEL_PROBLEM => __('Este número no está enviando. Revísalo en Conexiones.'),
            PolicyDecision::CHANNEL_RESTRICTED => __('Meta no deja iniciar conversaciones desde este número por ahora.'),
            PolicyDecision::TEMPLATE_PROBLEM => __('Meta no deja enviar esta plantilla por ahora.'),
            default => __('Este mensaje no puede salir ahora.'),
        };
    }

    /** «2026-11-23T07:00» en la hora del negocio, o null si no se puede programar para entonces. */
    public static function at(Workspace $workspace, ?string $until): ?string
    {
        $at = self::minute($until);
        if ($at === null || $at->greaterThan(CarbonImmutable::now()->addDays(LaterTimes::MAX_DAYS))) {
            return null;
        }
        $soonest = self::minute(CarbonImmutable::now()->addMinute()->addSecond()->toIso8601String()); // el primer minuto que acepta `LaterTimes::resolve`

        return LaterTimes::local($workspace, $soonest !== null && $at->lessThan($soonest) ? $soonest : $at);
    }

    /** Con segundos se sube al minuto siguiente: a las 3:30:20 todavía no puede a las 3:30. */
    private static function minute(?string $until): ?CarbonImmutable
    {
        if ($until === null || $until === '') {
            return null;
        }
        $at = CarbonImmutable::parse($until)->utc();

        return $at->second > 0 || $at->microsecond > 0 ? $at->addMinute()->startOfMinute() : $at;
    }
}
