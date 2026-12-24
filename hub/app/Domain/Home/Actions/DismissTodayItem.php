<?php

declare(strict_types=1);

namespace App\Domain\Home\Actions;

use App\Domain\Workspaces\Models\Workspace;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * El menú de cada punto de «Para hoy» (0.15.0, investigación de competencia #12): la persona lo quita con un toque. Es suyo (no cambia lo
 * que ven los demás) y deshacer lo vuelve a mostrar. Desde la 0.89.0 (docs/diseno/se-mantiene-solo.md §2.2) cada opción dura lo que dice:
 * «Más tarde», 3 días; «Ya lo hice», 30; «No me interesa», 90. Lo que está fallando no se quita: lo dice el punto (`BriefPoint::$dismissible`).
 */
final class DismissTodayItem
{
    /** Motivo => días. */
    public const DAYS = ['later' => 3, 'done' => 30, 'not_relevant' => 90];

    public const REASONS = ['done', 'not_relevant', 'later'];

    /** @param  int|null  $days  los de otra pantalla que usa lo mismo (las sugerencias de cada sección); null, los del motivo */
    public function handle(Workspace $workspace, string $userId, string $key, string $reason, ?int $days = null): CarbonImmutable
    {
        $until = CarbonImmutable::now()->addDays($days ?? self::DAYS[$reason] ?? self::DAYS['done']);
        DB::table('home_dismissals')->upsert(
            [['workspace_id' => $workspace->id, 'user_id' => $userId, 'item_key' => $key, 'reason' => $reason, 'until' => $until, 'created_at' => now()]],
            ['workspace_id', 'user_id', 'item_key'],
            ['reason', 'until', 'created_at'],
        );

        return $until;
    }

    public function undo(Workspace $workspace, string $userId, string $key): void
    {
        DB::table('home_dismissals')->where('workspace_id', $workspace->id)->where('user_id', $userId)->where('item_key', $key)->delete();
    }

    /**
     * Lo que la persona tiene descartado ahora, en una consulta.
     *
     * @return array<string, true>
     */
    public static function active(Workspace $workspace, ?string $userId): array
    {
        if ($userId === null) {
            return [];
        }

        return array_fill_keys(DB::table('home_dismissals')->where('workspace_id', $workspace->id)->where('user_id', $userId)
            ->where('until', '>', now())->pluck('item_key')->map(fn ($k) => (string) $k)->all(), true);
    }
}
