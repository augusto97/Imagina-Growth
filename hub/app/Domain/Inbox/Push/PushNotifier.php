<?php

declare(strict_types=1);

namespace App\Domain\Inbox\Push;

/**
 * Avisos push al equipo (la app instalada o el navegador, M11). Quién lo recibe y qué puede ver lo decide quien llama
 * (`InboxAlerts` y `NotifyTeam`); aquí solo se entrega. `LogPushNotifier` mientras no haya llaves VAPID.
 */
interface PushNotifier
{
    /**
     * @param  string|null  $only  solo al navegador con esta dirección (`endpoint_hash`): el aviso de prueba (0.85.0)
     * @return int suscripciones a las que se envió
     */
    public function notify(string $workspaceId, string $userId, PushMessage $message, ?string $only = null): int;
}
