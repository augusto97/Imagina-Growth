<?php

declare(strict_types=1);

namespace App\Domain\Inbox\Support;

use App\Domain\Workspaces\Models\Workspace;
use Carbon\CarbonImmutable;
use Throwable;

/**
 * Las horas de «Recuérdame» y «Enviar más tarde» (0.32.0, C7), siempre en la hora del negocio (`workspaces.timezone`):
 * los atajos (`in_1h`, `tomorrow_9` y `monday_9`) y la hora elegida a mano (`at`, «2026-12-14T15:30» en la hora del
 * negocio). Se guarda en UTC. Entre un minuto y `MAX_DAYS` días desde ahora.
 */
final class LaterTimes
{
    public const PRESETS = ['in_1h', 'tomorrow_9', 'monday_9'];

    public const MAX_DAYS = 30;

    /** A qué hora empiezan «mañana» y «el lunes». */
    public const MORNING = 9;

    /** @return list<array{key: string, at: string, local: string}> */
    public static function presets(Workspace $workspace, ?CarbonImmutable $now = null): array
    {
        $now ??= CarbonImmutable::now();

        return array_map(function (string $key) use ($workspace, $now): array {
            $at = self::preset($workspace, $key, $now);

            return ['key' => $key, 'at' => $at->toIso8601String(), 'local' => self::local($workspace, $at)];
        }, self::PRESETS);
    }

    /**
     * La hora elegida en UTC, o `LaterRefused` (`when`) con el motivo.
     */
    public static function resolve(Workspace $workspace, ?string $preset, ?string $atLocal, ?CarbonImmutable $now = null): CarbonImmutable
    {
        $now ??= CarbonImmutable::now();
        if ($preset !== null && $preset !== '') {
            if (! in_array($preset, self::PRESETS, true)) {
                throw new LaterRefused('when', __('Elige una de las horas sugeridas o escribe la tuya.'));
            }

            return self::preset($workspace, $preset, $now);
        }
        $at = null;
        if (is_string($atLocal) && preg_match('/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}$/', $atLocal) === 1) {
            try {
                $at = CarbonImmutable::createFromFormat('Y-m-d\TH:i', $atLocal, self::zone($workspace));
            } catch (Throwable) {
                $at = null;
            }
        }
        if (! $at instanceof CarbonImmutable) {
            throw new LaterRefused('when', __('Escribe la fecha y la hora.'));
        }
        $at = $at->utc();
        if ($at->lessThan($now->addMinute())) {
            throw new LaterRefused('when', __('Esa hora ya pasó: elige una más adelante.'));
        }
        if ($at->greaterThan($now->addDays(self::MAX_DAYS))) {
            throw new LaterRefused('when', __('Se puede programar hasta :days días adelante.', ['days' => self::MAX_DAYS]));
        }

        return $at;
    }

    /** «2026-12-14T15:30» en la hora del negocio (lo que muestra y edita el panel). */
    public static function local(Workspace $workspace, CarbonImmutable $at): string
    {
        return $at->setTimezone(self::zone($workspace))->format('Y-m-d\TH:i');
    }

    /** «lunes 14 de diciembre a las 3:30 p. m.» en la hora del negocio, para los mensajes. */
    public static function words(Workspace $workspace, CarbonImmutable $at): string
    {
        return $at->setTimezone(self::zone($workspace))->isoFormat('dddd D [de] MMMM [a las] h:mm a');
    }

    private static function preset(Workspace $workspace, string $key, CarbonImmutable $now): CarbonImmutable
    {
        $local = $now->setTimezone(self::zone($workspace));
        $at = match ($key) {
            'tomorrow_9' => $local->addDay()->setTime(self::MORNING, 0),
            'monday_9' => $local->next(CarbonImmutable::MONDAY)->setTime(self::MORNING, 0),
            default => $local->addHour()->startOfMinute(),
        };

        return $at->utc();
    }

    private static function zone(Workspace $workspace): string
    {
        $zone = (string) $workspace->timezone;

        return $zone !== '' && in_array($zone, timezone_identifiers_list(), true) ? $zone : 'America/Bogota';
    }
}
