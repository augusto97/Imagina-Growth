<?php

declare(strict_types=1);

namespace App\Domain\Backups\Support;

use Carbon\CarbonImmutable;
use Throwable;

/**
 * ¿Hay copias de seguridad que sirvan? (0.77.0, docs/despliegue.md §6). Lee lo que publica el servidor (`BackupState`), sin tocar
 * nada. Hay un problema si no están configuradas o si la última buena de MariaDB o de ClickHouse tiene más de 48 horas; una
 * que falló anoche es una advertencia, porque la siguiente puede salir bien.
 */
final class BackupHealth
{
    public const MISSING = 'missing';

    public const NEVER = 'never';

    public const OLD = 'old';

    /** Las que se hacen todos los días; la prueba de restauración es semanal. */
    private const DAILY = ['mariadb', 'clickhouse'];

    public function __construct(private readonly BackupState $state) {}

    /** El problema (`MISSING`, `NEVER`, `OLD`) o null si están al día o aquí no se hacen copias (desarrollo). */
    public function problem(): ?string
    {
        $status = $this->state->status();
        if (! (bool) ($status['configured'] ?? false)) {
            return $status === null && app()->environment('local', 'testing') ? null : self::MISSING;
        }
        $last = $this->lastGood();

        return $last === null ? self::NEVER : ($last->lessThan(CarbonImmutable::now()->subHours(self::maxAgeHours())) ? self::OLD : null);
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
