<?php

declare(strict_types=1);

namespace App\Domain\Flows\Support;

use App\Domain\Consent\Policy\LegalWindow;
use App\Domain\Consent\Policy\PolicyDecision;
use App\Domain\Flows\Engine\RunState;
use App\Domain\Flows\Watches\RemindsMoney;
use App\Domain\Flows\Watches\WatchedMoments;
use App\Domain\Flows\Watches\WatchedRun;
use App\Domain\Messaging\Data\DispatchResult;
use App\Domain\Messaging\Models\Message;
use App\Domain\Workspaces\Models\Workspace;
use App\Support\Tenancy\RedisKey;
use Carbon\CarbonImmutable;
use Closure;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

/**
 * Lo que escribe una automatización que cobra (0.93.0, cumplimiento.md §4.1): un enlace sin pagar o una suscripción que se va a cobrar. Aunque
 * salga como un aviso y no como una promoción, sigue las reglas de «Recordar» en Cobros: nunca a quien se dio de baja, siempre en horario legal
 * (`SendPolicy::reminder`) y **una vez al día por lo que se cobra**, contando también lo que el equipo recordó a mano. El segundo del día espera a
 * mañana, y mañana se vuelve a mirar si hace falta.
 */
final class MoneyReminder
{
    /**
     * Manda un mensaje del recorrido, con el turno del día si es un recordatorio de pago.
     *
     * @param  string  $key  la clave del paso: un reintento de lo que ya salió no pide turno otra vez
     * @param  Closure(bool): DispatchResult  $send  recibe si es un recordatorio de pago (`OutboundMessage::$reminder`)
     */
    public static function send(RunState $state, string $key, Closure $send): DispatchResult
    {
        $table = self::table($state);
        $thing = WatchedRun::thing($state->run);
        if ($table === null || $thing === null || Message::query()->where('idempotency_key', $key)->exists()) {
            return $send($table !== null);
        }

        return Cache::lock(self::lock($state->workspace->id, $table, $thing), 30)->block(10, function () use ($state, $table, $thing, $send): DispatchResult {
            $row = DB::table($table)->where('workspace_id', $state->workspace->id)->where('id', $thing);
            $last = (clone $row)->first(['reminded_at'])?->reminded_at;
            if ($last !== null && self::isToday($state->workspace, CarbonImmutable::parse((string) $last, 'UTC'))) {
                return DispatchResult::deferred(self::tomorrow($state->workspace), PolicyDecision::REMINDED_TODAY);
            }
            $result = $send(true);
            if ($result->status === DispatchResult::QUEUED) {
                $row->update(['reminded_at' => now()]);
            }

            return $result;
        });
    }

    /** Quien recuerda ese pago, a mano o solo, espera su turno: nunca salen dos a la vez. */
    public static function lock(string $workspaceId, string $table, string $id): string
    {
        return RedisKey::for($workspaceId, 'remind:'.$table.':'.$id);
    }

    private static function table(RunState $state): ?string
    {
        $key = ((array) (($state->run->context ?? [])['watch'] ?? []))['moment'] ?? null;
        $moment = is_string($key) && ! $state->isTest() ? app(WatchedMoments::class)->get($key) : null;

        return $moment instanceof RemindsMoney ? $moment->reminderTable() : null;
    }

    private static function isToday(Workspace $workspace, CarbonImmutable $at): bool
    {
        $tz = (string) ($workspace->timezone ?: 'America/Bogota');

        return $at->setTimezone($tz)->isSameDay(CarbonImmutable::now($tz));
    }

    /** Mañana, cuando abra el horario legal del negocio. El del país de la persona lo mira la política al salir. */
    private static function tomorrow(Workspace $workspace): CarbonImmutable
    {
        return LegalWindow::nextOpen((string) ($workspace->country ?: 'CO'), CarbonImmutable::now((string) ($workspace->timezone ?: 'America/Bogota'))->addDay()->startOfDay());
    }
}
