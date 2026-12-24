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

    /** ¿Toca avisarle de este punto? */
    public static function due(BriefPoint $point, ?\stdClass $state, CarbonImmutable $now): bool
    {
        if ($state?->noticed_at === null) {
            return true;
        }
        // Una semana de calendario: el resumen del lunes vuelve a salir el lunes, aunque esa vez haya salido unos minutos antes.
        if (CarbonImmutable::parse((string) $state->noticed_at, 'UTC')->setTimezone($now->getTimezone())->startOfDay()->addDays(self::REPEAT_DAYS)->lessThanOrEqualTo($now)) {
            return true;
        }
        $before = (float) ($state->noticed_value ?? 0);

        return $point->magnitude !== null && $before > 0 && $point->magnitude >= self::WORSE * $before;
    }

    /** @param list<string> $keys */
    public static function markSeen(Workspace $workspace, string $userId, array $keys): void
    {
        self::save($workspace, $userId, array_map(fn (string $key) => ['point_key' => $key, 'seen_at' => now()], $keys), ['seen_at']);
    }

    /** @param list<BriefPoint> $points los que salieron en el aviso */
    public static function markNoticed(Workspace $workspace, string $userId, array $points): void
    {
        self::save($workspace, $userId, array_map(fn (BriefPoint $p) => ['point_key' => $p->key, 'noticed_at' => now(), 'noticed_value' => $p->magnitude], $points), ['noticed_at', 'noticed_value']);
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
