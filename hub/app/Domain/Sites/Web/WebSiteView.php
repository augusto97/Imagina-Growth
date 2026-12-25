<?php

declare(strict_types=1);

namespace App\Domain\Sites\Web;

use App\Domain\Sites\Models\Site;
use App\Domain\Sites\Models\WebInstall;

/** Una web con la línea de código para el panel (0.95.0): el código, los pasos, cómo está, qué funciona, sus direcciones y el enlace para quien la maneja. */
final class WebSiteView
{
    public const PENDING = 'pending';

    public const OFF = 'off';

    public const GONE = 'gone';

    public const BLOCKED = 'blocked';

    public const OK = 'ok';

    /** @return array<string, mixed> */
    public static function for(Site $site): array
    {
        $install = WebInstall::for($site);

        return [
            'code' => WebLine::code($site),
            'via' => $install->via,
            'guides' => WebGuide::all(),
            'line' => [
                'state' => match (true) {
                    $site->status === Site::STATUS_DISCONNECTED => self::OFF,
                    $install->isBlocked($site) => self::BLOCKED,
                    $site->status === Site::STATUS_PENDING => self::PENDING,
                    $install->isGone($site) => self::GONE,
                    default => self::OK,
                },
                'visit_at' => $site->script_seen_at?->toIso8601String(),
                'html_seen_at' => $install->html_seen_at?->toIso8601String(),
                'checked_at' => $install->checked_at?->toIso8601String(),
                'check' => $install->last_check === null ? null : WebCheckText::with($site, $install->last_check),
            ],
            'addresses' => WebAddresses::view($site),
            'link' => InstallLink::view($site, $install),
        ] + WebAbilities::of($site);
    }
}
