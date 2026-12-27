<?php

declare(strict_types=1);

namespace App\Domain\Inbox\Support;

use App\Domain\Messaging\Models\Conversation;
use App\Domain\Workspaces\Models\Workspace;
use App\Domain\Workspaces\Support\BusinessHours;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;

/**
 * Atención medible (0.47.0, modulos.md M11): **la** regla de los ajustes `workspaces.settings.inbox.service`.
 *
 * - `response`: el tiempo máximo de respuesta (`minutes`, de `MINUTES_MIN` a `MINUTES_MAX`). Con `hours_only` el reloj
 *   solo corre en el horario del equipo (`dueAt`); con `reassign`, el chat que lo pasa se reparte a otra persona
 *   disponible (`WatchResponseTime`); con `away` (0.88.0), quien deja pasar varios sin hacer nada queda «Ausente»
 *   (`Actions\MarkAbsent`). Un correo tiene su propio tiempo (0.96.0, `mail_minutes`, `responseFor`): nadie espera que se conteste
 *   en quince minutos.
 * - `rating`: «¿Cómo te atendimos?» por WhatsApp, Messenger o Instagram al cerrar un chat (`ChatRating`).
 * - `idle`: el cierre por inactividad (`CloseIdleChats`): con `remind`, «¿Sigues ahí?» a las `remind_hours` de nuestro
 *   último mensaje (de `REMIND_MIN` a `REMIND_MAX`: dentro de la ventana de 24 horas; siempre de día en la hora de la
 *   persona) y el cierre a las `close_hours` del recordatorio (o de nuestro último mensaje si no hay recordatorio).
 */
final class ServiceLevel
{
    public const MINUTES_MIN = 1;

    public const MINUTES_MAX = 1440;

    public const REMIND_MIN = 1;

    public const REMIND_MAX = 23;

    public const CLOSE_MIN = 1;

    public const CLOSE_MAX = 168;

    public const TEXT_MAX = 300;

    /** Canales donde el cierre por inactividad manda el recordatorio y cierra (el correo y el SMS no tienen chat que cerrar). */
    public const IDLE_CHANNELS = ['whatsapp', 'messenger', 'instagram', 'web'];

    public const DEFAULTS = [
        'response' => ['enabled' => false, 'minutes' => 15, 'mail_minutes' => 240, 'hours_only' => true, 'reassign' => false, 'away' => false],
        'rating' => ['enabled' => false],
        'idle' => ['enabled' => false, 'remind' => true, 'remind_hours' => 4, 'close_hours' => 12, 'text' => null],
    ];

    /**
     * @return array{response: array{enabled: bool, minutes: int, mail_minutes: int, hours_only: bool, reassign: bool, away: bool}, rating: array{enabled: bool}, idle: array{enabled: bool, remind: bool, remind_hours: int, close_hours: int, text: string|null}}
     */
    public static function of(Workspace $workspace): array
    {
        $saved = $workspace->setting('inbox.service', []);

        return self::normalize(is_array($saved) ? $saved : []);
    }

    /**
     * @param  array<array-key, mixed>  $value
     * @return array{response: array{enabled: bool, minutes: int, mail_minutes: int, hours_only: bool, reassign: bool, away: bool}, rating: array{enabled: bool}, idle: array{enabled: bool, remind: bool, remind_hours: int, close_hours: int, text: string|null}}
     */
    public static function normalize(array $value): array
    {
        $response = (array) ($value['response'] ?? []);
        $rating = (array) ($value['rating'] ?? []);
        $idle = (array) ($value['idle'] ?? []);
        $d = self::DEFAULTS;
        $text = is_string($idle['text'] ?? null) ? trim(mb_substr($idle['text'], 0, self::TEXT_MAX)) : '';

        return [
            'response' => [
                'enabled' => (bool) ($response['enabled'] ?? $d['response']['enabled']),
                'minutes' => self::clamp($response['minutes'] ?? null, self::MINUTES_MIN, self::MINUTES_MAX, $d['response']['minutes']),
                'mail_minutes' => self::clamp($response['mail_minutes'] ?? null, self::MINUTES_MIN, self::MINUTES_MAX, $d['response']['mail_minutes']),
                'hours_only' => (bool) ($response['hours_only'] ?? $d['response']['hours_only']),
                'reassign' => (bool) ($response['reassign'] ?? $d['response']['reassign']),
                'away' => (bool) ($response['away'] ?? $d['response']['away']),
            ],
            'rating' => ['enabled' => (bool) ($rating['enabled'] ?? $d['rating']['enabled'])],
            'idle' => [
                'enabled' => (bool) ($idle['enabled'] ?? $d['idle']['enabled']),
                'remind' => (bool) ($idle['remind'] ?? $d['idle']['remind']),
                'remind_hours' => self::clamp($idle['remind_hours'] ?? null, self::REMIND_MIN, self::REMIND_MAX, $d['idle']['remind_hours']),
                'close_hours' => self::clamp($idle['close_hours'] ?? null, self::CLOSE_MIN, self::CLOSE_MAX, $d['idle']['close_hours']),
                'text' => $text === '' ? null : $text,
            ],
        ];
    }

    /**
     * El tiempo máximo que le toca a este chat (0.96.0): en un correo, `minutes` es el del correo.
     *
     * @return array{enabled: bool, minutes: int, mail_minutes: int, hours_only: bool, reassign: bool, away: bool}
     */
    public static function responseFor(Workspace $workspace, Conversation $conversation): array
    {
        $response = self::of($workspace)['response'];

        return $conversation->isMail() ? array_replace($response, ['minutes' => $response['mail_minutes']]) : $response;
    }

    /** El recordatorio de fábrica (no se guarda: así sigue al idioma y a las versiones). */
    public static function defaultIdleText(): string
    {
        return __('¿Sigues ahí? Si necesitas algo más, escríbenos por aquí y te ayudamos.');
    }

    /** @param array{text: string|null} $idle */
    public static function idleText(array $idle): string
    {
        return $idle['text'] ?? self::defaultIdleText();
    }

    /**
     * Cuándo vence el tiempo máximo de una espera que empezó en `since`. Con `hours_only`, los minutos solo corren dentro
     * del horario del equipo (`hours`, el de `AgentAttention::teamHours`): un mensaje de las 17:55 con 15 minutos y cierre a
     * las 18:00 vence a las 8:10 del día siguiente en que abre. Sin días de atención (o sin `hours_only`), `since` + minutos.
     *
     * @param  array{minutes: int, hours_only: bool}  $response
     * @param  array<array-key, mixed>  $hours
     */
    public static function dueAt(Workspace $workspace, array $response, array $hours, CarbonInterface $since): CarbonImmutable
    {
        $start = CarbonImmutable::instance($since);
        $plain = $start->addMinutes($response['minutes']);
        if (! $response['hours_only']) {
            return $plain;
        }
        $local = $start->setTimezone(BusinessHours::timezone($workspace));
        $left = $response['minutes'] * 60;
        for ($i = 0; $i < 21; $i++) {
            $day = $local->startOfDay()->addDays($i);
            $range = BusinessHours::on($hours, $day->dayOfWeekIso);
            if ($range === null || BusinessHours::closedAllDay($workspace, $hours, $day)) {
                continue;
            }
            [$sh, $sm] = array_map('intval', explode(':', $range['start']));
            [$eh, $em] = array_map('intval', explode(':', $range['end']));
            $open = $day->setTime($sh, $sm);
            $close = $day->setTime($eh, $em);
            $from = $open->greaterThan($local) ? $open : $local;
            if ($from->greaterThanOrEqualTo($close)) {
                continue;
            }
            $available = (int) $from->diffInSeconds($close, true);
            if ($available >= $left) {
                return $from->addSeconds($left)->utc();
            }
            $left -= $available;
        }

        return $plain;
    }

    /** ¿La espera en curso ya pasó el tiempo máximo? (lo marca `WatchResponseTime`). */
    public static function isLate(?CarbonInterface $awaitingSince, ?CarbonInterface $lateAt): bool
    {
        return $awaitingSince !== null && $lateAt !== null && $lateAt->greaterThanOrEqualTo($awaitingSince);
    }

    private static function clamp(mixed $value, int $min, int $max, int $default): int
    {
        return is_numeric($value) ? max($min, min($max, (int) $value)) : $default;
    }
}
