<?php

declare(strict_types=1);

namespace App\Domain\Intelligence\Ai\Agent\Moments;

use App\Domain\Workspaces\Models\Workspace;
use App\Domain\Workspaces\Support\BusinessHours;
use Carbon\CarbonImmutable;
use Throwable;

/**
 * Hasta cuándo vale un aviso del momento (0.93.0), siempre en la hora del negocio: un atajo («En 1 hora», «Hasta que cierres», «Hasta mañana»)
 * o la hora elegida a mano («2026-12-24T15:00»). Se guarda en UTC.
 */
final class MomentUntil
{
    /** `closing`: la hora de cerrar de hoy, si hoy está abierto. `today`: hasta que termina el día. */
    public const PRESETS = ['in_1h', 'in_3h', 'closing', 'today', 'tomorrow'];

    /** Lo que ya vence no alcanza a servir. */
    private const MIN_MINUTES = 5;

    /** @return list<array{key: string, at: string, local: string}> los atajos que sirven ahora */
    public static function presets(Workspace $workspace, ?CarbonImmutable $now = null): array
    {
        $now ??= CarbonImmutable::now();
        $out = [];
        foreach (self::PRESETS as $key) {
            $at = self::preset($workspace, $key, $now);
            if ($at !== null) {
                $out[] = ['key' => $key, 'at' => $at->toIso8601String(), 'local' => self::local($workspace, $at)];
            }
        }

        return $out;
    }

    /** @throws MomentRefused */
    public static function resolve(Workspace $workspace, ?string $preset, ?string $atLocal, ?CarbonImmutable $now = null): CarbonImmutable
    {
        $now ??= CarbonImmutable::now();
        $at = $preset !== null && $preset !== '' ? self::preset($workspace, $preset, $now) : self::written($workspace, $atLocal);
        if ($at === null) {
            throw new MomentRefused('until', $preset !== null && in_array($preset, self::PRESETS, true)
                ? (string) __('Hoy ya cerraron: elige otra hora.') : (string) __('Elige hasta cuándo vale el aviso.'));
        }
        if ($at->lessThan($now->addMinutes(self::MIN_MINUTES))) {
            throw new MomentRefused('until', (string) __('Esa hora ya pasó o está muy cerca: elige una más adelante.'));
        }
        if ($at->greaterThan($now->addDays(AgentMoments::MAX_DAYS)->addMinute())) {
            throw new MomentRefused('until', (string) __('Un aviso vale hasta :days días. Si es para siempre, ponlo en lo que sabe el agente.', ['days' => AgentMoments::MAX_DAYS]));
        }

        return $at;
    }

    public static function local(Workspace $workspace, CarbonImmutable $at): string
    {
        return $at->setTimezone(BusinessHours::timezone($workspace))->format('Y-m-d\TH:i');
    }

    private static function preset(Workspace $workspace, string $key, CarbonImmutable $now): ?CarbonImmutable
    {
        $local = $now->setTimezone(BusinessHours::timezone($workspace));
        $hours = $key === 'closing' ? BusinessHours::of($workspace) : null;
        $at = match ($key) {
            'in_1h' => $local->addHour()->startOfMinute(),
            'in_3h' => $local->addHours(3)->startOfMinute(),
            'closing' => $hours !== null ? BusinessHours::closing($workspace, $hours, $now) : null,
            'today' => $local->setTime(23, 59),
            'tomorrow' => $local->addDay()->setTime(23, 59),
            default => null,
        };

        return $at !== null && $at->greaterThan($now->addMinutes(self::MIN_MINUTES)) ? $at->utc() : null;
    }

    private static function written(Workspace $workspace, ?string $atLocal): ?CarbonImmutable
    {
        if (! is_string($atLocal) || preg_match('/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}$/', $atLocal) !== 1) {
            return null;
        }
        try {
            return CarbonImmutable::createFromFormat('Y-m-d\TH:i', $atLocal, BusinessHours::timezone($workspace))?->utc();
        } catch (Throwable) {
            return null;
        }
    }
}
