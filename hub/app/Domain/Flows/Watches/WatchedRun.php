<?php

declare(strict_types=1);

namespace App\Domain\Flows\Watches;

use App\Domain\Flows\Models\FlowRun;
use App\Domain\Workspaces\Models\Workspace;
use Carbon\CarbonImmutable;

/**
 * Un recorrido que empezó porque algo no pasaba (0.93.0): si entretanto pasó, ya no hacía falta y termina. Se mira al entrar, al retomar
 * cada espera, antes de armar un mensaje y antes de mandarlo (`Support\RunOver`): nadie recibe «¿sigues ahí?» un minuto después de que le
 * contestaron.
 *
 * Deja de mirarse cuando la propia automatización hizo que dejara de esperar: si cierra el chat y después manda una encuesta, el chat ya no
 * espera porque ella lo cerró (`settleIfOver`). También cuando la despierta lo que estaba esperando: lo que sigue es para eso.
 *
 * En `context.watch`: `{moment, subject, thing, since, waited, settings, settled?, ended?}`, sin datos de la persona. `waited`: los segundos que llevaba al
 * entrar (o los que faltaban), como los cuenta la regla; `ended`: qué pasó y a qué hora, si terminó porque ya no hacía falta. Con los dos, el
 * recorrido dice por qué entró y por qué salió (`WatchWords::run`).
 */
final class WatchedRun
{
    public const REASON = 'not_needed';

    /**
     * Lo que se guarda del recorrido al entrar.
     *
     * @return array<string, mixed>
     */
    public static function mark(Workspace $workspace, WatchedMoment $moment, WatchRule $rule, string $thing, CarbonImmutable $since): array
    {
        return ['moment' => $moment->key(), 'subject' => $moment->subject(), 'thing' => $thing, 'since' => $since->utc()->toIso8601ZuluString(),
            'waited' => $rule->elapsed($workspace, $since, CarbonImmutable::now()), 'settings' => $rule->settings];
    }

    /**
     * Qué pasó entretanto, para el recorrido que termina porque ya no hacía falta (`FinishRun`).
     *
     * @return array<string, mixed>
     */
    public static function ended(FlowRun $run): array
    {
        $watch = (array) (($run->context ?? [])['watch'] ?? []);
        $thing = self::thing($run);
        $moment = app(WatchedMoments::class)->get((string) ($watch['moment'] ?? ''));
        $workspace = Workspace::query()->find($run->workspace_id);
        $what = $thing !== null && $moment !== null && $workspace !== null ? $moment->ended($workspace, $thing, CarbonImmutable::parse((string) ($watch['since'] ?? 'now'))) : null;

        return $what === null ? [] : ['watch' => ['ended' => array_filter(['what' => $what[0], 'at' => $what[1] !== null ? CarbonImmutable::parse($what[1], 'UTC')->toIso8601ZuluString() : null])] + $watch];
    }

    /** La cosa (un chat, una cita) por la que entró, o null si empezó por otra cosa. */
    public static function thing(FlowRun $run): ?string
    {
        $thing = ($run->context ?? [])['watch']['thing'] ?? null;

        return is_string($thing) ? $thing : null;
    }

    /** ¿Ya pasó lo que no pasaba, o esa espera ya es otra? */
    public static function over(FlowRun $run): bool
    {
        $watch = (array) (($run->context ?? [])['watch'] ?? []);
        $thing = self::thing($run);
        if ($thing === null || $run->isTest() || ($watch['settled'] ?? false) === true) {
            return false;
        }
        $moment = app(WatchedMoments::class)->get((string) ($watch['moment'] ?? ''));
        $workspace = Workspace::query()->find($run->workspace_id);
        // No con `value()`: la consulta ya trae sus columnas y devolvería la primera.
        $row = $moment !== null && $workspace !== null ? $moment->waiting($workspace, (array) ($watch['settings'] ?? []), [$thing])->first() : null;
        if ($moment === null || $row === null || $row->since === null) {
            return true;
        }
        $now = CarbonImmutable::parse((string) $row->since, 'UTC')->getTimestamp();
        $entered = CarbonImmutable::parse((string) ($watch['since'] ?? ''))->getTimestamp();

        return $moment->direction() === WatchedMoment::BEFORE ? $now !== $entered : $now > $entered;
    }

    /** Dejó de esperar por algo de este recorrido: sigue hasta el final sin volver a mirarlo. */
    public static function settleIfOver(FlowRun $run): void
    {
        if (! self::over($run)) {
            return;
        }
        $context = (array) ($run->context ?? []);
        $run->forceFill(['context' => ['watch' => ['settled' => true] + (array) ($context['watch'] ?? [])] + $context])->save();
    }
}
