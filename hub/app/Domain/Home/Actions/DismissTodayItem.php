<?php

declare(strict_types=1);

namespace App\Domain\Home\Actions;

use App\Domain\Workspaces\Models\Workspace;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * «No me sirve» en «Para hoy» (0.15.0, investigación de competencia #12): la persona descarta una sugerencia con un
 * motivo de un toque y no vuelve a verla en 30 días. Es suya (no cambia lo que ven los demás). Deshacer la vuelve a
 * mostrar. Solo las sugerencias (`DISMISSIBLE`): lo urgente (chats que esperan, conexiones, estrategias con problemas)
 * no se descarta.
 */
final class DismissTodayItem
{
    public const REASONS = ['done', 'not_relevant', 'later'];

    public const DAYS = 30;

    /** Tipos de entrada de «Para hoy» que se pueden descartar. */
    public const DISMISSIBLE = ['insight', 'activate_strategy'];

    public function handle(Workspace $workspace, string $userId, string $key, string $reason): CarbonImmutable
    {
        $until = CarbonImmutable::now()->addDays(self::DAYS);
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

    public static function dismissible(string $key): bool
    {
        return in_array(explode(':', $key, 2)[0], self::DISMISSIBLE, true);
    }
}
