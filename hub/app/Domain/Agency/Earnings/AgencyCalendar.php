<?php

declare(strict_types=1);

namespace App\Domain\Agency\Earnings;

use App\Domain\Agency\Support\AgencyHome;
use App\Domain\Workspaces\Models\Workspace;
use Carbon\CarbonImmutable;

/** El día de hoy para una agencia (0.94.0): el de su negocio propio; si no tiene, el de su primer cliente. */
final class AgencyCalendar
{
    private const FALLBACK = 'America/Bogota';

    public static function timezone(string $accountId, ?Workspace $own = null): string
    {
        $own ??= AgencyHome::own($accountId);
        $zone = $own?->timezone ?: Workspace::query()->where('account_id', $accountId)->whereNull('closed_at')->orderBy('created_at')->orderBy('id')->first()?->timezone;

        return (string) ($zone ?: self::FALLBACK);
    }

    /** AAAA-MM-DD */
    public static function today(string $accountId, ?Workspace $own = null): string
    {
        return CarbonImmutable::now(self::timezone($accountId, $own))->toDateString();
    }
}
