<?php

declare(strict_types=1);

namespace App\Domain\Home\Brief;

use App\Domain\Workspaces\Models\Workspace;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * Qué puntos de «Para hoy» ya vio cada persona y de cuáles se le avisó (0.89.0, docs/diseno/se-mantiene-solo.md §2.2): se avisa una vez y
 * se repite solo si la cifra empeoró la mitad más o si pasó una semana. «Visto» es de hoy: mañana «Pregúntale a la IA» los vuelve a decir.
 */
final class BriefStates
{
    /** Cuánto tiene que crecer la cifra para avisar otra vez. */
    public const WORSE = 1.5;

    public const REPEAT_DAYS = 7;

    /**
     * Lo guardado de esa persona sobre esos puntos, por clave.
     *
     * @param  list<BriefPoint>  $points
     * @return array<string, \stdClass>
     */
    public static function of(Workspace $workspace, ?string $userId, array $points): array
    {
        if ($userId === null || $points === []) {
            return [];
        }

        return DB::table('home_brief_states')->where('workspace_id', $workspace->id)->where('user_id', $userId)
            ->whereIn('point_key', array_map(fn (BriefPoint $p) => $p->key, $points))->get()->keyBy('point_key')->all();
    }

    /** ¿Lo vio hoy? `$now` va en la zona del negocio. */
    public static function seen(?\stdClass $state, CarbonImmutable $now): bool
    {
        return $state?->seen_at !== null && CarbonImmutable::parse((string) $state->seen_at, 'UTC')->greaterThanOrEqualTo($now->startOfDay());
    }

    /**
     * Todo lo que se le ha avisado a esa persona, por clave.
     *
     * @return array<string, \stdClass>
     */
    public static function noticed(Workspace $workspace, string $userId): array
    {
        return DB::table('home_brief_states')->where('workspace_id', $workspace->id)->where('user_id', $userId)->whereNotNull('noticed_at')->get()->keyBy('point_key')->all();
    }

    /**
     * ¿Toca avisarle? Una vez, y otra si la cifra creció la mitad o si pasó una semana. `$now` va en la zona del negocio.
     *
     * @param  bool  $weekly  falso: sin la repetición de cada semana (quien ya no entra)
     */
    public static function due(?float $value, ?\stdClass $state, CarbonImmutable $now, bool $weekly = true): bool
    {
        if ($state?->noticed_at === null) {
            return true;
        }
        // Una semana de calendario: el resumen del lunes vuelve a salir el lunes, aunque esa vez haya salido unos minutos antes.
        if ($weekly && self::noticedAt($state)->setTimezone($now->getTimezone())->startOfDay()->addDays(self::REPEAT_DAYS)->lessThanOrEqualTo($now)) {
            return true;
        }
        $before = (float) ($state->noticed_value ?? 0);

        return $value !== null && $before > 0 && $value >= self::WORSE * $before;
    }

    public static function noticedAt(\stdClass $state): CarbonImmutable
    {
        return CarbonImmutable::parse((string) $state->noticed_at, 'UTC');
    }

    /** @param list<string> $keys */
    public static function markSeen(Workspace $workspace, string $userId, array $keys): void
    {
        self::save($workspace, $userId, array_map(fn (string $key) => ['point_key' => $key, 'seen_at' => now()], $keys), ['seen_at']);
    }

    /** @param array<string, float|null> $values lo que salió en el aviso: clave => su cifra */
    public static function markNoticed(Workspace $workspace, string $userId, array $values, CarbonImmutable $now): void
    {
        self::save($workspace, $userId, array_map(fn (string $key) => ['point_key' => $key, 'noticed_at' => $now->utc(), 'noticed_value' => $values[$key]], array_keys($values)), ['noticed_at', 'noticed_value']);
    }

    /**
     * Lo que ya se arregló: si vuelve a pasar, es nuevo.
     *
     * @param  list<string>  $keys
     */
    public static function forget(Workspace $workspace, string $userId, array $keys): void
    {
        if ($keys !== []) {
            DB::table('home_brief_states')->where('workspace_id', $workspace->id)->where('user_id', $userId)->whereIn('point_key', $keys)->update(['noticed_at' => null, 'noticed_value' => null]);
        }
    }

    /**
     * @param  list<array<string, mixed>>  $rows
     * @param  list<string>  $update
     */
    private static function save(Workspace $workspace, string $userId, array $rows, array $update): void
    {
        if ($rows === []) {
            return;
        }
        DB::table('home_brief_states')->upsert(array_map(fn (array $row) => $row + ['workspace_id' => $workspace->id, 'user_id' => $userId, 'updated_at' => now()], $rows),
            ['workspace_id', 'user_id', 'point_key'], [...$update, 'updated_at']);
    }
}
