<?php

declare(strict_types=1);

namespace App\Domain\Backups\Support;

use Carbon\CarbonImmutable;
use Throwable;

/**
 * ¿Hay copias de seguridad que sirvan? (0.77.0, docs/despliegue.md §6). Lee lo que publica el servidor (`BackupState`), sin tocar
 * nada. Hay un problema si no están configuradas o si la última buena de MariaDB o de ClickHouse tiene más de 48 horas; una
 * que falló anoche es una advertencia, porque la siguiente puede salir bien. `keys()` dice si con ellas viajan las llaves que
 * abren los datos (0.84.0): sin esas llaves, una copia se restaura pero nadie la puede leer.
 */
final class BackupHealth
{
    public const MISSING = 'missing';

    public const NEVER = 'never';

    public const OLD = 'old';

    /** La prueba semanal bajó la copia y las llaves no abrieron los datos (0.84.0): se restauraría, pero nadie la podría leer. */
    public const UNREADABLE = 'unreadable';

    /** Las llaves de los datos: viajan con la copia, van con la próxima, no se pudieron guardar o el destino no va cifrado. */
    public const KEYS_SAVED = 'saved';

    public const KEYS_PENDING = 'pending';

    public const KEYS_FAILED = 'failed';

    public const KEYS_NOT_ENCRYPTED = 'not_encrypted';

    /** Las que se hacen todos los días; la prueba de restauración es semanal. */
    private const DAILY = ['mariadb', 'clickhouse'];

    public function __construct(private readonly BackupState $state) {}

    /** El problema (`MISSING`, `NEVER`, `OLD`, `UNREADABLE`) o null si están al día o aquí no se hacen copias (desarrollo). */
    public function problem(): ?string
    {
        $status = $this->state->status();
        if (! (bool) ($status['configured'] ?? false)) {
            return $status === null && app()->environment('local', 'testing') ? null : self::MISSING;
        }
        $last = $this->lastGood();
        if ($last === null) {
            return self::NEVER;
        }

        return $last->lessThan(CarbonImmutable::now()->subHours(self::maxAgeHours())) ? self::OLD : (($this->keys()['mismatch'] ?? false) ? self::UNREADABLE : null);
    }

    /** La fecha de la última copia buena: la más vieja de las dos bases, o null si alguna nunca ha salido bien. */
    public function lastGood(): ?CarbonImmutable
    {
        $oldest = null;
        foreach (self::DAILY as $job) {
            $at = self::date($this->state->job($job)['last_success']['finished_at'] ?? null);
            if ($at === null) {
                return null;
            }
            $oldest = $oldest === null ? $at : $oldest->min($at);
        }

        return $oldest;
    }

    /** @return list<string> las tareas cuyo último intento falló (`mariadb`, `clickhouse`, `verify`) */
    public function failed(): array
    {
        return array_values(array_filter(BackupState::JOBS, fn (string $job): bool => ($this->state->job($job)['state'] ?? null) === 'failed'));
    }

    public function configured(): bool
    {
        return (bool) ($this->state->status()['configured'] ?? false);
    }

    /**
     * Las llaves que abren los datos de las copias (0.84.0): si viajan con ellas, cuál es la última copia que las trae y cuándo
     * se comprobó por última vez que se puede leer. null si todavía no hay copias configuradas.
     *
     * @return array{state: string, saved_at: string|null, readable_at: string|null, mismatch: bool}|null
     */
    public function keys(): ?array
    {
        $status = $this->state->status();
        if ($status === null || ! (bool) ($status['configured'] ?? false)) {
            return null;
        }
        $copy = $this->state->job('mariadb') ?? [];
        $test = $this->state->job('verify') ?? [];
        $savedAt = self::keysAt($copy, self::KEYS_SAVED);

        return [
            'state' => $this->keysState($status, $copy, $savedAt),
            'saved_at' => $savedAt,
            'readable_at' => self::keysAt($test, 'readable'),
            'mismatch' => ($test['keys']['state'] ?? null) === 'mismatch',
        ];
    }

    /**
     * @param  array<string, mixed>  $status
     * @param  array<string, mixed>  $copy
     */
    private function keysState(array $status, array $copy, ?string $savedAt): string
    {
        $last = $copy['keys']['state'] ?? $copy['last_success']['keys']['state'] ?? null;
        // El destino del panel siempre va cifrado; de uno puesto a mano lo dice el servidor y, si es de una versión anterior, la copia.
        $encrypted = $status['encrypted'] ?? ((bool) ($status['managed'] ?? false) ? true : $last !== self::KEYS_NOT_ENCRYPTED);
        if (! (bool) $encrypted) {
            return self::KEYS_NOT_ENCRYPTED;
        }
        if ($last === self::KEYS_FAILED) {
            return self::KEYS_FAILED;
        }
        // Un destino guardado después de la última copia todavía no tiene nada.
        $request = is_array($status['last_request'] ?? null) ? $status['last_request'] : [];
        $moved = ($request['action'] ?? null) === 'configure' ? self::date($request['finished_at'] ?? null) : null;
        $saved = self::date($savedAt);

        return $saved === null || $last !== self::KEYS_SAVED || ($moved !== null && $saved->lessThan($moved)) ? self::KEYS_PENDING : self::KEYS_SAVED;
    }

    /** @param  array<string, mixed>  $job */
    private static function keysAt(array $job, string $state): ?string
    {
        $last = is_array($job['last_success'] ?? null) ? $job['last_success'] : [];

        return ($last['keys']['state'] ?? null) === $state && self::date($last['finished_at'] ?? null) !== null ? (string) $last['finished_at'] : null;
    }

    public static function maxAgeHours(): int
    {
        return max(1, (int) config('growth.backups.max_age_hours', 48));
    }

    private static function date(mixed $value): ?CarbonImmutable
    {
        try {
            return is_string($value) && $value !== '' ? CarbonImmutable::parse($value) : null;
        } catch (Throwable) {
            return null;
        }
    }
}
