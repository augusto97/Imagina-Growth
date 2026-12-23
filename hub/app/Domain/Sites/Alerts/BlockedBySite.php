<?php

declare(strict_types=1);

namespace App\Domain\Sites\Alerts;

use App\Domain\Sites\Models\Site;
use App\Support\Net\FirewallBlock;

/**
 * Un firewall del sitio no deja pasar nuestras órdenes (0.85.0), en `sites.alerts`: lo anota `SendSiteCommand` con cualquier orden
 * y lo borra la primera que pasa. La salud del sitio lo muestra con la IP que hay que permitir y dónde hacerlo.
 */
final class BlockedBySite
{
    /** Sin otra orden bloqueada en estos días ya no se sabe si sigue igual. */
    public const FRESH_DAYS = 7;

    private const KEY = 'blocked';

    public static function note(Site $site, FirewallBlock $block): void
    {
        SiteAlertState::change($site, self::KEY, fn (): array => ['at' => now()->toIso8601String(), 'firewall' => $block->firewall, 'ip' => $block->ip]);
    }

    /** Pasó una orden: ya nos deja entrar. */
    public static function clear(Site $site): void
    {
        if (isset(($site->alerts ?? [])[self::KEY])) {
            SiteAlertState::change($site, self::KEY, fn (): ?array => null);
        }
    }

    /** @return array{firewall?: string, ip?: string}|null  lo que se sabe del bloqueo; null si no hay uno */
    public static function of(Site $site): ?array
    {
        $state = ($site->alerts ?? [])[self::KEY] ?? null;
        if (! is_array($state) || (string) ($state['at'] ?? '') < now()->subDays(self::FRESH_DAYS)->toIso8601String()) {
            return null;
        }

        return array_filter(['firewall' => $state['firewall'] ?? null, 'ip' => $state['ip'] ?? null], 'is_string');
    }

    /** Lo que lee la persona que dio la orden. */
    public static function says(Site $site, FirewallBlock $block, int $status): string
    {
        $what = __('Un firewall no nos dejó entrar a :host (respondió :status).', ['host' => $site->host, 'status' => $status]);

        return $what.' '.($block->ip === null ? __('Permite nuestras peticiones en él.') : __('Permite en él nuestra IP: :ip.', ['ip' => $block->ip]));
    }
}
