<?php

declare(strict_types=1);

namespace App\Domain\Bookings\Chat;

use App\Support\Ids\PrefixedId;
use Carbon\CarbonImmutable;

/**
 * IDs de las opciones que el agente manda por WhatsApp para agendar (M18, auditoría
 * §5.1 función 4). Vuelven en el webhook como `button_payload` cuando el cliente toca
 * una opción, y `ChatBookingReply` hace lo que dicen sin pasar por el modelo:
 *
 * - `bk1:b:{servicio}:{inicio}`: agendar ese servicio a esa hora (con quien esté libre).
 * - `bk1:r:{cita}:{inicio}`: mover esa cita a esa hora.
 * - `bk1:c:{cita}` y `bk1:k:{cita}`: confirmar que cancela o que la mantiene.
 * - `bk1:s:{servicio}`: eligió un servicio, se le muestran sus horarios (0.79.0).
 * - `bk1:m:{servicio}:{inicio}`: «Ver otros días», los horarios que siguen después de esa hora (0.79.0).
 * - `bk1:u:{apartado}:{inicio}`: usar en esa hora un pago que se quedó sin hora (0.79.0).
 *
 * El inicio va en segundos UTC. Nada de esto se confía: el servicio, el apartado y la cita se buscan
 * en el espacio de trabajo del número que recibió, la cita y el apartado deben ser del mismo contacto y
 * el horario se vuelve a revisar con las reglas de la agenda.
 *
 * `ct1:{acción}:{paso}:{opción}` (0.79.0) es la respuesta a una pregunta de una acción del chat (`Inbox\Tasks`): no es de
 * la agenda y `ChatBookingReply` no la atiende.
 */
final class ChatBookingIds
{
    public const PREFIX = 'bk1:';

    /** Las respuestas a una acción del chat (0.79.0). */
    public const TASK_PREFIX = 'ct1:';

    private const ACTIONS = ['b' => 'book', 'r' => 'reschedule', 'c' => 'cancel', 'k' => 'keep', 's' => 'service', 'm' => 'more', 'u' => 'use_payment'];

    /** Las que llevan una hora. */
    private const WITH_TIME = ['book', 'reschedule', 'more', 'use_payment'];

    public static function book(string $serviceId, CarbonImmutable $start): string
    {
        return self::PREFIX.'b:'.$serviceId.':'.$start->getTimestamp();
    }

    public static function reschedule(string $appointmentId, CarbonImmutable $start): string
    {
        return self::PREFIX.'r:'.$appointmentId.':'.$start->getTimestamp();
    }

    public static function cancel(string $appointmentId): string
    {
        return self::PREFIX.'c:'.$appointmentId;
    }

    public static function keep(string $appointmentId): string
    {
        return self::PREFIX.'k:'.$appointmentId;
    }

    /** Eligió un servicio (0.79.0): le siguen sus horarios. */
    public static function service(string $serviceId): string
    {
        return self::PREFIX.'s:'.$serviceId;
    }

    /** «Ver otros días» (0.79.0): los horarios que siguen después de `$after`. */
    public static function more(string $serviceId, CarbonImmutable $after): string
    {
        return self::PREFIX.'m:'.$serviceId.':'.$after->getTimestamp();
    }

    /** Esa hora con un pago que se quedó sin hora (0.79.0): no se cobra otra vez. */
    public static function usePayment(string $holdId, CarbonImmutable $start): string
    {
        return self::PREFIX.'u:'.$holdId.':'.$start->getTimestamp();
    }

    /**
     * Una opción de una acción del chat (0.79.0).
     *
     * @param  string  $step  en qué paso o pregunta (letras, números, `_` y `-`)
     * @param  string  $option  la opción elegida (letras, números, `_` y `-`)
     */
    public static function task(string $taskId, string $step, string $option): string
    {
        return self::TASK_PREFIX.$taskId.':'.$step.':'.$option;
    }

    public static function is(?string $payload): bool
    {
        return is_string($payload) && str_starts_with($payload, self::PREFIX);
    }

    public static function isTask(?string $payload): bool
    {
        return is_string($payload) && str_starts_with($payload, self::TASK_PREFIX);
    }

    /** @return array{action: 'book'|'reschedule'|'cancel'|'keep'|'service'|'more'|'use_payment', id: string, start: CarbonImmutable|null}|null */
    public static function parse(?string $payload): ?array
    {
        if (! self::is($payload) || preg_match('/^bk1:([brcksmu]):([0-9A-Z]{26})(?::(\d{9,11}))?$/', (string) $payload, $m) !== 1) {
            return null;
        }
        $action = self::ACTIONS[$m[1]];
        $start = isset($m[3]) ? CarbonImmutable::createFromTimestampUTC((int) $m[3]) : null;
        if (in_array($action, self::WITH_TIME, true) !== ($start !== null) || ! PrefixedId::isUlid($m[2])) {
            return null;
        }

        return ['action' => $action, 'id' => $m[2], 'start' => $start];
    }

    /** @return array{task: string, step: string, option: string}|null */
    public static function parseTask(?string $payload): ?array
    {
        if (preg_match('/^ct1:([0-9A-Z]{26}):([A-Za-z0-9_-]{1,40}):([A-Za-z0-9_-]{1,60})$/', (string) $payload, $m) !== 1 || ! PrefixedId::isUlid($m[1])) {
            return null;
        }

        return ['task' => $m[1], 'step' => $m[2], 'option' => $m[3]];
    }
}
