<?php

declare(strict_types=1);

namespace App\Domain\Approvals\Support;

use App\Domain\Approvals\Models\ApprovalItem;
use App\Domain\Campaigns\Models\Campaign;
use App\Domain\Workspaces\Models\Workspace;
use Carbon\CarbonImmutable;

/**
 * El tiempo de un pedido de aprobación (0.94.0, docs/diseno/para-la-agencia.md §3): hasta cuándo se puede responder y cuándo se recuerda.
 */
final class ApprovalTimes
{
    /** Sin fecha de envío, los días que se puede responder. */
    public const OPEN_DAYS = 30;

    private const MARGIN_SECONDS = 120;

    /** El recordatorio llega entre estas horas, en la hora del negocio. */
    private const FROM_HOUR = 8;

    private const TO_HOUR = 20;

    /** Recién pedida no hace falta recordarla. */
    private const QUIET_HOURS = 2;

    /** Las que vencen poco después van en el mismo recordatorio. */
    public const TOGETHER_HOURS = 36;

    /** Hasta cuándo se puede responder: cuando empezaría a salir. */
    public static function due(Campaign $campaign, CarbonImmutable $now): CarbonImmutable
    {
        if ($campaign->send_mode === 'now' || $campaign->send_at === null) {
            return $now->addDays(self::OPEN_DAYS);
        }
        $at = CarbonImmutable::instance($campaign->send_at);
        $first = $campaign->send_mode === 'scheduled' ? null : ($campaign->compliance_check['first_send_at'] ?? null);

        return is_string($first) ? $at->min(CarbonImmutable::parse($first)) : $at;
    }

    /** ¿Ya no alcanza a responderse? Un poco antes de la hora: aprobarla y programarla toma un momento. */
    public static function isOver(ApprovalItem $item): bool
    {
        return $item->due_at !== null && $item->due_at->lessThanOrEqualTo(self::closing());
    }

    /** Lo que vence antes de este momento ya se cierra. */
    public static function closing(): CarbonImmutable
    {
        return CarbonImmutable::now()->addSeconds(self::MARGIN_SECONDS);
    }

    /** Un solo recordatorio, el día antes y a una hora decente; null si ya no alcanza. */
    public static function remind(Workspace $workspace, CarbonImmutable $due, CarbonImmutable $now): ?CarbonImmutable
    {
        $day = $due->setTimezone($workspace->timezone ?: 'America/Bogota')->subDay();
        $at = match (true) {
            $day->hour < self::FROM_HOUR => $day->setTime(self::FROM_HOUR, 0),
            $day->hour >= self::TO_HOUR => $day->setTime(self::TO_HOUR, 0),
            default => $day,
        };

        return $at->greaterThan($now->addHours(self::QUIET_HOURS)) ? $at->utc() : null;
    }
}
