<?php

declare(strict_types=1);

namespace App\Domain\Agency\Support;

use App\Domain\Agency\Alerts\AlertWords;
use App\Domain\Agency\Models\AgencyAlert;

/**
 * El estado de cada cliente en el panel de la agencia (0.31.0, A4): una sola lectura que pone las conversaciones
 * primero y dice el motivo. Cada señal tiene su nivel y su lugar en `SIGNALS` (de lo más urgente a lo menos); el motivo
 * del estado es la primera que aplica y la lista se ordena por ella.
 *
 * - `whatsapp_down`: tiene WhatsApp pero ninguna cuenta activa (desconectada, con error o en pausa).
 * - `ai_unavailable`: el agente está prendido y la IA no responde (`AiAvailability`: apagada, fuera del plan o sin cupo).
 * - `fallen`: algo dejó de funcionar y ya se le avisó al negocio y a la agencia (0.87.0, `AgencyAlerts::ongoing`): un número que no envía,
 *   un acceso vencido, los leads de anuncios, la web. Cada cosa sale con las palabras del aviso (`fallen()`).
 * - `waiting_long`: hay chats que esperan a una persona hace `URGENT_WAIT_MINUTES` o más (`WaitingChats`).
 * - `whatsapp_problem`: atiende, pero una cuenta de WhatsApp tiene un problema o la calidad de Meta está en rojo.
 * - `waiting`: hay chats que esperan a una persona, desde hace menos.
 * - `agent_off`: el plan incluye el agente y está apagado.
 * - `no_whatsapp`: el plan incluye la bandeja y no tiene WhatsApp conectado.
 * - `setup`: no terminó el asistente de bienvenida (`SetupStatus`).
 * - `site_disconnected` y `site_degraded`: la web (la salud de antes, ahora después de las conversaciones).
 */
final class ClientHealth
{
    /** Un chat que espera a una persona desde hace este tiempo vuelve urgente al cliente. */
    public const URGENT_WAIT_MINUTES = 60;

    /** De lo más urgente a lo menos, con su nivel. */
    public const SIGNALS = [
        'whatsapp_down' => 'critical',
        'ai_unavailable' => 'critical',
        'fallen' => 'critical',
        'waiting_long' => 'critical',
        'whatsapp_problem' => 'attention',
        'waiting' => 'attention',
        'agent_off' => 'attention',
        'no_whatsapp' => 'attention',
        'setup' => 'attention',
        'site_disconnected' => 'attention',
        'site_degraded' => 'attention',
    ];

    public const LEVELS = ['critical', 'attention', 'ok'];

    /**
     * @param  array{whatsapp: array{state: string}, agent: array{state: string}, waiting: array{count: int, minutes: int|null}, setup: array{finished: bool}|null}  $conversations
     * @param  array{status: string}  $web
     * @param  list<array{text: string, covers: string|null}>  $fallen  `fallen()`
     * @return array{level: string, reason: string|null, signals: list<string>, urgency: int}
     */
    public static function state(array $conversations, array $web, array $fallen = []): array
    {
        $on = [];
        $on['whatsapp_down'] = $conversations['whatsapp']['state'] === 'down';
        $on['ai_unavailable'] = $conversations['agent']['state'] === 'no_ai';
        $on['fallen'] = $fallen !== [];
        $waiting = $conversations['waiting']['count'] > 0;
        $long = $waiting && ($conversations['waiting']['minutes'] ?? 0) >= self::URGENT_WAIT_MINUTES;
        $on['waiting_long'] = $long;
        $on['whatsapp_problem'] = $conversations['whatsapp']['state'] === 'problem';
        $on['waiting'] = $waiting && ! $long;
        $on['agent_off'] = $conversations['agent']['state'] === 'off';
        $on['no_whatsapp'] = $conversations['whatsapp']['state'] === 'none';
        $on['setup'] = $conversations['setup'] !== null && ! $conversations['setup']['finished'];
        $on['site_disconnected'] = $web['status'] === 'disconnected';
        $on['site_degraded'] = $web['status'] === 'degraded';

        $signals = array_values(array_filter(array_keys(self::SIGNALS), fn (string $key) => $on[$key]));
        $reason = $signals[0] ?? null;

        return [
            'level' => $reason !== null ? self::SIGNALS[$reason] : 'ok',
            'reason' => $reason,
            'signals' => $signals,
            'urgency' => self::urgency($reason),
        ];
    }

    /**
     * Lo que sigue caído y no dice ya una señal más urgente (sin WhatsApp, el agente sin su clave de IA). `covers` es la señal general que
     * esto cuenta con más detalle: la pantalla no la repite.
     *
     * @param  list<AgencyAlert>  $alerts
     * @param  array{whatsapp: array{state: string}, agent: array{state: string}}  $conversations
     * @return list<array{text: string, covers: string|null}>
     */
    public static function fallen(array $alerts, array $conversations): array
    {
        $out = [];
        foreach ($alerts as $alert) {
            if (($alert->isWhatsApp() && $conversations['whatsapp']['state'] === 'down') || ($alert->topic === AgencyAlert::AI && $conversations['agent']['state'] === 'no_ai')) {
                continue;
            }
            $out[] = ['text' => AlertWords::sentence($alert, down: true),
                'covers' => $alert->isWhatsApp() ? 'whatsapp_problem' : ($alert->topic === AgencyAlert::SITE ? 'site_degraded' : null)];
        }

        return $out;
    }

    /** Menor es más urgente: el lugar del motivo en `SIGNALS`; sin motivo, después de todos. */
    public static function urgency(?string $reason): int
    {
        $index = $reason !== null ? array_search($reason, array_keys(self::SIGNALS), true) : false;

        return $index === false ? count(self::SIGNALS) : $index;
    }

    /**
     * Para ordenar la lista: el motivo más urgente primero; a igual motivo, quien lleva más tiempo esperando y después
     * quien tiene más chats esperando; al final, por nombre.
     *
     * @param  array{urgency: int}  $state
     * @param  array{count: int, minutes: int|null}  $waiting
     * @return array{int, int, int, string}
     */
    public static function sortKey(array $state, array $waiting, string $name): array
    {
        return [$state['urgency'], -($waiting['minutes'] ?? -1), -$waiting['count'], $name];
    }

    /**
     * @param  array{int, int, int, string}  $a
     * @param  array{int, int, int, string}  $b
     */
    public static function compare(array $a, array $b): int
    {
        return [$a[0], $a[1], $a[2]] <=> [$b[0], $b[1], $b[2]] ?: strnatcasecmp($a[3], $b[3]);
    }
}
