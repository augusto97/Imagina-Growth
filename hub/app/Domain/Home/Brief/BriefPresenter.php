<?php

declare(strict_types=1);

namespace App\Domain\Home\Brief;

use App\Domain\Home\Brief\Fixes\FixHandlers;
use App\Domain\Workspaces\Models\User;
use App\Domain\Workspaces\Models\Workspace;

/** «Para hoy» como sale de la API (0.89.0): sin lo que el servidor necesita para el arreglo (`fix.payload`) y con lo que la persona ya vio hoy. */
final class BriefPresenter
{
    /**
     * @param  bool  $markSeen  los tres primeros quedan como vistos (el Inicio los muestra; los demás van plegados)
     * @return array{points: list<array<string, mixed>>, more: list<array<string, mixed>>}
     */
    public static function present(Workspace $workspace, BriefContext $context, Brief $brief, bool $markSeen = false): array
    {
        $states = BriefStates::of($workspace, $context->userId, $brief->all());
        $seen = fn (BriefPoint $p): bool => BriefStates::seen($states[$p->key] ?? null, $context->now);
        if ($markSeen && $context->userId !== null) {
            BriefStates::markSeen($workspace, $context->userId, array_values(array_map(fn (BriefPoint $p) => $p->key, array_filter($brief->top, fn (BriefPoint $p) => ! $seen($p)))));
        }

        $names = $brief->requested === [] ? [] : User::query()->whereIn('id', array_values($brief->requested))->pluck('name', 'id')->all();
        $show = fn (BriefPoint $p): array => self::point($p, $seen($p), $names[$brief->requested[$p->key] ?? ''] ?? null);

        return ['points' => array_map($show, $brief->top), 'more' => array_map($show, $brief->more)];
    }

    /**
     * @param  string|null  $requestedBy  quien se lo dejó a quien administra
     * @return array<string, mixed> `fix.kind`: `link` también si nadie en la app sabe dejar listo ese arreglo: entonces el botón lleva al lugar
     */
    public static function point(BriefPoint $p, bool $seen = false, ?string $requestedBy = null): array
    {
        return ['key' => $p->key, 'group' => $p->group, 'urgency' => $p->urgency, 'title' => $p->title, 'why' => $p->why, 'action' => $p->action,
            'fix' => ['kind' => app(FixHandlers::class)->kind($p), 'to' => $p->fix['to']], 'dismissible' => $p->dismissible, 'seen' => $seen, 'requested_by' => $requestedBy];
    }
}
