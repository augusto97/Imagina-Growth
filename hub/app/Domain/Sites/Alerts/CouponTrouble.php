<?php

declare(strict_types=1);

namespace App\Domain\Sites\Alerts;

use App\Domain\Sites\Models\Site;
use App\Domain\Sites\Support\SiteCommandRejected;
use App\Domain\Sites\Support\SiteLineBusy;
use RuntimeException;

/**
 * La tienda no nos deja crear cupones (0.84.0): cuántas veces seguidas falló, desde cuándo y por qué, en `sites.alerts`. Con
 * tres se muestra en la salud del sitio (`SiteHealth`) y se avisa una vez (`SiteAlerts::review`); el primero que se crea lo borra.
 */
final class CouponTrouble
{
    public const ALERT_AFTER = 3;

    /** Sin fallos nuevos en estos días ya no se sabe si sigue igual. */
    public const FRESH_DAYS = 7;

    private const KEY = 'coupons';

    public static function note(Site $site, RuntimeException $e): void
    {
        if ($e instanceof SiteLineBusy) {
            return; // no se le llamó
        }
        $reason = match (true) {
            ! $e instanceof SiteCommandRejected => 'slow',
            $e->errorCode !== null => 'rejected',
            in_array($e->httpStatus, [401, 403, 406, 429], true) => 'blocked',
            default => 'error',
        };
        SiteAlertState::change($site, self::KEY, fn (?array $was): array => [
            'fails' => (int) ($was['fails'] ?? 0) + 1,
            'since' => $was['since'] ?? now()->toIso8601String(),
            'at' => now()->toIso8601String(),
            'reason' => $reason,
            'alerted_at' => $was['alerted_at'] ?? null,
        ]);
    }

    /** Creó uno: ya se puede. */
    public static function clear(Site $site): void
    {
        if (isset(($site->alerts ?? [])[self::KEY])) {
            SiteAlertState::change($site, self::KEY, fn (): ?array => null);
        }
    }

    /** @return array{fails: int, since: string, reason: string, alerted: bool}|null  null si no hay un problema que contar */
    public static function of(Site $site): ?array
    {
        $state = ($site->alerts ?? [])[self::KEY] ?? null;
        if (! is_array($state) || (int) ($state['fails'] ?? 0) < self::ALERT_AFTER || (string) ($state['at'] ?? '') < now()->subDays(self::FRESH_DAYS)->toIso8601String()) {
            return null;
        }

        return ['fails' => (int) $state['fails'], 'since' => (string) $state['since'], 'reason' => (string) $state['reason'], 'alerted' => ($state['alerted_at'] ?? null) !== null];
    }

    public static function alerted(Site $site): void
    {
        SiteAlertState::change($site, self::KEY, fn (?array $was): ?array => $was === null ? null : ['alerted_at' => now()->toIso8601String()] + $was);
    }
}
