<?php

declare(strict_types=1);

namespace App\Domain\Inbox\Support;

use App\Domain\Workspaces\Models\Workspace;
use Carbon\CarbonImmutable;
use Throwable;

/**
 * Las horas de «Recuérdame» y «Enviar más tarde» (0.32.0, C7), siempre en la hora del negocio (`workspaces.timezone`):
 * los atajos (`in_1h`, `this_afternoon`, `tomorrow_9` y `monday_9`) y la hora elegida a mano (`at`, «2026-12-14T15:30» en la hora del
 * negocio). Se guarda en UTC. Entre un minuto y `MAX_DAYS` días desde ahora.
 *
 * «Esta tarde» (0.88.0, con «Posponer») es a las 3 o, si ya casi son, a las 5: siempre después de «En 1 hora». Desde las 4 de la tarde ya
 * no se ofrece.
 */
final class LaterTimes
{
    public const PRESETS = ['in_1h', 'this_afternoon', 'tomorrow_9', 'monday_9'];

    public const MAX_DAYS = 30;

    /** A qué hora empiezan «mañana» y «el lunes». */
    public const MORNING = 9;

    /** «Esta tarde»: a qué hora, antes y después de las 2; desde `AFTERNOON_ENDS` ya es mejor «mañana». */
    private const AFTERNOON = [15, 17];

    private const AFTERNOON_ENDS = 16;

    /** @return list<array{key: string, at: string, local: string}> */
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

    /** La hora de un atajo guardado en una respuesta rápida (0.88.0): «esta tarde», si ya pasó, es mañana en la mañana. */
    public static function soon(Workspace $workspace, string $preset, ?CarbonImmutable $now = null): CarbonImmutable
    {
        $now ??= CarbonImmutable::now();

        return self::preset($workspace, $preset, $now) ?? self::resolve($workspace, 'tomorrow_9', null, $now);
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

            return self::preset($workspace, $preset, $now) ?? throw new LaterRefused('when', __('Esa hora ya pasó: elige una más adelante.'));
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

    /** null si ese atajo ya no aplica hoy («esta tarde», en la noche). */
    private static function preset(Workspace $workspace, string $key, CarbonImmutable $now): ?CarbonImmutable
    {
        $local = $now->setTimezone(self::zone($workspace));
        $at = match ($key) {
            'this_afternoon' => $local->hour < self::AFTERNOON_ENDS ? $local->setTime(self::AFTERNOON[$local->hour < 14 ? 0 : 1], 0) : null,
            'tomorrow_9' => $local->addDay()->setTime(self::MORNING, 0),
            'monday_9' => $local->next(CarbonImmutable::MONDAY)->setTime(self::MORNING, 0),
            default => $local->addHour()->startOfMinute(),
        };

        return $at?->utc();
    }

    private static function zone(Workspace $workspace): string
    {
        $zone = (string) $workspace->timezone;

        return $zone !== '' && in_array($zone, timezone_identifiers_list(), true) ? $zone : 'America/Bogota';
    }
}
