<?php

declare(strict_types=1);

namespace App\Domain\Messaging\Email\Reception;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;

/**
 * La otra puerta (0.96.0, docs/diseno/correo-que-entra.md §6): un servicio que no es Amazon nos entrega cada correo entero en
 * `POST /webhooks/mail/{clave}`. La usa el Worker de Cloudflare de la guía (docs/despliegue.md §8.2) y sirve para cualquier otro.
 *
 * La clave de la dirección dice que es la nuestra y el secreto firma cada envío: la hora, a quién llegó y la huella del correo. Vale cinco
 * minutos y una sola vez. Los dos se ven al crearlos y no se vuelven a mostrar.
 */
final class MailDoor
{
    /** Segundos de diferencia que se aceptan en la hora de quien lo manda. */
    public const WINDOW = 300;

    private const STATE = 'igr:mail:door';

    private const BUSY = 'busy';

    private const DONE = 'done';

    public static function configured(): bool
    {
        return self::key() !== '' && self::secret() !== '';
    }

    /** @return array{url: string, secret: string} la única vez que se ven; los de antes dejan de servir */
    public static function create(): array
    {
        $key = Str::random(40);
        $secret = bin2hex(random_bytes(32));
        Reception::remember(['door_key' => $key, 'door_secret' => $secret]);
        Cache::forget(self::STATE);

        return ['url' => rtrim((string) config('app.url'), '/').'/webhooks/mail/'.$key, 'secret' => $secret];
    }

    public static function opens(string $key): bool
    {
        return self::configured() && hash_equals(self::key(), $key);
    }

    /** Por qué no se le cree a ese envío (`time`, `signature`), o null. */
    public static function problem(string $signature, string $time, string $recipient, string $body): ?string
    {
        // La hora se revisa después de la firma: con un secreto malo lo que hay que arreglar es el secreto.
        $good = hash_hmac('sha256', $time.'.'.$recipient.'.'.hash('sha256', $body), self::secret());
        if (! hash_equals($good, strtolower($signature))) {
            return 'signature';
        }

        return ! ctype_digit($time) || abs(now()->getTimestamp() - (int) $time) > self::WINDOW ? 'time' : null;
    }

    /**
     * Toma ese envío para que nadie más lo repita: null si es la primera vez, `done` si ya quedó guardado y `busy` si se está guardando.
     */
    public static function claim(string $signature): ?string
    {
        if (Cache::add(self::seen($signature), self::BUSY, self::WINDOW * 3)) {
            return null;
        }

        return Cache::get(self::seen($signature)) === self::DONE ? self::DONE : self::BUSY;
    }

    public static function done(string $signature): void
    {
        Cache::put(self::seen($signature), self::DONE, self::WINDOW * 3);
        Cache::forever(self::STATE, ['last_at' => now()->toIso8601String(), 'refused' => null]);
        if (Reception::via() === Reception::DOOR) {
            Reception::open();
        }
    }

    /** No se pudo guardar: quien lo mandó puede insistir con el mismo envío. */
    public static function release(string $signature): void
    {
        Cache::forget(self::seen($signature));
    }

    /** Llegó a la dirección buena pero con otra firma u otra hora: Plataforma → Ajustes lo dice, que es donde se arregla. */
    public static function refused(string $reason): void
    {
        Cache::forever(self::STATE, ['last_at' => self::state()['last_at'], 'refused' => ['reason' => $reason, 'at' => now()->toIso8601String()]]);
    }

    /** @return array{last_at: string|null, refused: array{reason: string, at: string}|null} el último que entró y si después de ese se rechazó alguno */
    public static function state(): array
    {
        $state = Cache::get(self::STATE);

        return is_array($state) ? ['last_at' => $state['last_at'] ?? null, 'refused' => $state['refused'] ?? null] : ['last_at' => null, 'refused' => null];
    }

    private static function seen(string $signature): string
    {
        return self::STATE.':'.hash('sha256', strtolower($signature));
    }

    private static function key(): string
    {
        return (string) config('igr-messaging.inbound_mail.door_key');
    }

    private static function secret(): string
    {
        return (string) config('igr-messaging.inbound_mail.door_secret');
    }
}
