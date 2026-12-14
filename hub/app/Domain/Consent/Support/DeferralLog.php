<?php

declare(strict_types=1);

namespace App\Domain\Consent\Support;

use App\Domain\Consent\Policy\LegalWindow;
use App\Domain\Consent\Policy\PolicyDecision;
use App\Domain\Workspaces\Models\Workspace;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * La cuenta de lo aplazado por día y motivo (0.34.0, revisión de módulos M10; tabla `send_deferral_days`). La llama el
 * despachador cuando la política aplaza un envío real (no las pruebas ni lo programado para después) y el job de envío
 * cuando la ventana legal o el tope de la cuenta lo frenan justo antes de salir. Contar nunca frena un envío: si falla,
 * se reporta y sigue.
 */
final class DeferralLog
{
    /** Los motivos que se cuentan: el horario legal, la frecuencia y el tope de la cuenta. */
    public const REASONS = [
        PolicyDecision::OUTSIDE_HOURS, PolicyDecision::SUNDAY, PolicyDecision::HOLIDAY,
        PolicyDecision::FREQUENCY_DAY, PolicyDecision::FREQUENCY_WEEK, PolicyDecision::FREQUENCY_CHANNEL_WEEK, PolicyDecision::FREQUENCY_PREFERENCE,
        'account_cap', PolicyDecision::ACTIVE_CHAT,
    ];

    public static function record(Workspace $workspace, ?string $reason, ?CarbonImmutable $at = null): void
    {
        if ($reason === null || ! in_array($reason, self::REASONS, true)) {
            return;
        }
        try {
            $day = ($at ?? CarbonImmutable::now())->setTimezone(self::timezone($workspace))->toDateString();
            DB::table('send_deferral_days')->upsert(
                [['workspace_id' => $workspace->id, 'day' => $day, 'reason' => $reason, 'n' => 1]],
                ['workspace_id', 'day', 'reason'],
                ['n' => DB::raw('n + 1')],
            );
        } catch (Throwable $e) {
            report($e);
        }
    }

    public static function timezone(Workspace $workspace): string
    {
        return LegalWindow::timezoneFor((string) ($workspace->country ?: 'CO'), $workspace->timezone !== null ? (string) $workspace->timezone : null);
    }
}
