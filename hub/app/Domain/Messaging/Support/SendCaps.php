<?php

declare(strict_types=1);

namespace App\Domain\Messaging\Support;

use App\Domain\Consent\Policy\LegalWindow;
use App\Domain\Messaging\Models\ChannelAccount;
use App\Domain\Messaging\Models\Message;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Redis;

/**
 * Topes de envío de una cuenta, aparte de la frecuencia por contacto:
 * - Calentamiento de un dominio de correo nuevo: tope diario creciente
 *   (config igr-messaging.warmup) desde `warmup_started_at`.
 * - WhatsApp no oficial (Zender, Imagina Whats): topes fijos por hora y por día de la plataforma (cumplimiento.md §5.2).
 *   Las respuestas del chat a un cliente que escribió en las últimas 24 h no cuentan (0.10.3, `exempt`).
 * `reserve` devuelve null si hay cupo (y lo toma) o cuándo se puede volver a intentar.
 */
final class SendCaps
{
    /** Cuánto dura una conversación «activa» para no contar las respuestas (como la ventana de servicio de WhatsApp). */
    public const REPLY_WINDOW_HOURS = 24;

    /**
     * ¿Este mensaje queda fuera de los topes del número no oficial? Sí, si es una respuesta del chat (la bandeja o el
     * agente con IA, `source_type = inbox`) a un cliente que le escribió a ese mismo número en las últimas 24 h:
     * responderle a quien escribió es lo de menor riesgo de bloqueo, y Imagina Whats mantiene su propio ritmo. Lo
     * automático (flujos, recordatorios, avisos) sigue contando. Nunca cambia el calentamiento del correo.
     */
    public static function exempt(ChannelAccount $account, Message $message): bool
    {
        if (! $account->isUnofficial() || $message->source_type !== 'inbox' || $message->contact_id === null) {
            return false;
        }

        return Message::query()->where('contact_id', $message->contact_id)->where('channel_account_id', $account->id)
            ->where('direction', 'in')->where('created_at', '>=', now()->subHours(self::REPLY_WINDOW_HOURS))->exists();
    }

    /**
     * @param  bool  $service  confirmación, aviso o respuesta (no comercial): en el calentamiento de un dominio cuenta, pero
     *                         no espera (0.75.0); si no, la campaña del día dejaba sin salir la confirmación de una cita.
     */
    public static function reserve(ChannelAccount $account, bool $service = false): ?CarbonImmutable
    {
        $now = CarbonImmutable::now();
        $taken = [];
        foreach (self::caps($account, $now, $service) as [$key, $limit, $until]) {
            $count = (int) Redis::connection()->incr($key);
            if ($count === 1) {
                Redis::connection()->expire($key, 2 * 86400);
            }
            $taken[] = $key;
            if ($count > $limit) {
                foreach ($taken as $k) {
                    Redis::connection()->decr($k);
                }

                return $until;
            }
        }

        return null;
    }

    /** Devuelve el cupo tomado con reserve (el envío no salió). */
    public static function release(ChannelAccount $account): void
    {
        foreach (self::caps($account, CarbonImmutable::now()) as [$key]) {
            if ((int) Redis::connection()->get($key) > 0) {
                Redis::connection()->decr($key);
            }
        }
    }

    /**
     * Uso de hoy frente al tope del calentamiento (para el panel).
     *
     * @return array{day: int, limit: int|null, sent_today: int}|null
     */
    public static function warmup(ChannelAccount $account): ?array
    {
        if ($account->warmup_started_at === null || $account->channel->value !== 'email') {
            return null;
        }
        $day = (int) CarbonImmutable::instance($account->warmup_started_at)->startOfDay()->diffInDays(CarbonImmutable::now()->startOfDay()) + 1;
        $schedule = (array) config('igr-messaging.warmup');

        return [
            'day' => $day,
            'limit' => isset($schedule[$day - 1]) ? (int) $schedule[$day - 1] : null,
            'sent_today' => (int) Redis::connection()->get(self::key($account, 'd', CarbonImmutable::now()->format('Ymd'))),
        ];
    }

    /**
     * Cuántos días tarda en salir una campaña por un dominio en calentamiento (0.75.0), para decirlo antes de aprobarla:
     * lo que queda del tope de hoy (menos lo que ya espera en la fila) y el de cada día siguiente, sin contar los días en que
     * no sale marketing en el país del negocio. null si el dominio no tiene tope o si cabe en el primer día.
     *
     * @return array{days: int, first_day: int, finish_on: string}|null
     */
    public static function warmupPlan(ChannelAccount $account, int $messages, CarbonImmutable $start, string $country, ?string $timezone = null): ?array
    {
        $warmup = self::warmup($account);
        if ($warmup === null || $warmup['limit'] === null || $messages <= 0) {
            return null;
        }
        $schedule = array_values(array_map(intval(...), (array) config('igr-messaging.warmup')));
        $today = CarbonImmutable::now()->utc()->startOfDay();
        $start = $start->utc()->max(CarbonImmutable::now()->utc());
        $firstDay = $day = $start->startOfDay();
        $ahead = Message::query()->where('channel_account_id', $account->id)->whereIn('status', ['queued', 'deferred'])->count();
        $left = $messages + $ahead;
        $first = null;
        // El último día con tope es el 10; después sale todo. 60 vueltas alcanzan de sobra con domingos y festivos.
        for ($i = 0; $i < 60; $i++, $day = $day->addDay()) {
            // El mediodía local dice si ese día se puede escribir (domingo o festivo, no); el primero, desde que empieza.
            $noon = CarbonImmutable::parse($day->toDateString().' 12:00:00', LegalWindow::timezoneFor($country, $timezone));
            if (LegalWindow::closedReason($country, $day->equalTo($firstDay) ? $noon->max($start) : $noon, $timezone) !== null) {
                continue;
            }
            $limit = $schedule[$warmup['day'] - 1 + (int) $today->diffInDays($day)] ?? PHP_INT_MAX;
            $room = max(0, $limit - ($day->equalTo($today) ? $warmup['sent_today'] : 0));
            $first ??= max(0, min($messages, $room - $ahead));
            $left -= min($left, $room);
            if ($left === 0) {
                $days = (int) $firstDay->diffInDays($day) + 1;

                return $days > 1 ? ['days' => $days, 'first_day' => $first, 'finish_on' => $day->toDateString()] : null;
            }
        }

        return null;
    }

    /** @return list<array{0: string, 1: int, 2: CarbonImmutable}> */
    private static function caps(ChannelAccount $account, CarbonImmutable $now, bool $service = false): array
    {
        $caps = [];
        if (($fixed = $account->unofficialCaps()) !== null) {
            $caps[] = [self::key($account, 'h', $now->format('YmdH')), $fixed['hourly'], $now->addHour()->startOfHour()];
            $caps[] = [self::key($account, 'd', $now->format('Ymd')), $fixed['daily'], $now->addDay()->startOfDay()];
        }
        $warmup = self::warmup($account);
        if ($warmup !== null && $warmup['limit'] !== null) {
            $caps[] = [self::key($account, 'd', $now->format('Ymd')), $service ? PHP_INT_MAX : $warmup['limit'], $now->addDay()->startOfDay()];
        }

        return $caps;
    }

    private static function key(ChannelAccount $account, string $period, string $stamp): string
    {
        return 'ws:'.$account->workspace_id.':cap:'.$account->id.':'.$period.':'.$stamp;
    }
}
