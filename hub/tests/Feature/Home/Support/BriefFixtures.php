<?php

declare(strict_types=1);

namespace Tests\Feature\Home\Support;

use App\Domain\Home\Brief\Brief;
use App\Domain\Home\Brief\BriefContext;
use App\Domain\Home\Brief\BriefPoint;
use App\Domain\Home\Brief\BriefSource;
use App\Domain\Home\Brief\BriefSources;
use App\Domain\Home\Brief\MorningBrief;
use App\Domain\Workspaces\Enums\WorkspaceRole;
use App\Domain\Workspaces\Models\User;
use App\Domain\Workspaces\Models\Workspace;
use App\Support\Tenancy\CurrentWorkspace;
use Illuminate\Container\Container;

/** «Para hoy» con puntos de ejemplo (0.89.0): las fuentes de verdad se cambian por la que se le dé, para probar la lista y sus arreglos sin depender de ellas. */
trait BriefFixtures
{
    /**
     * Deja «Para hoy» con estos puntos y ninguno más.
     *
     * @param  list<BriefPoint>|(callable(Workspace, BriefContext): list<BriefPoint>)  $points
     */
    public function onlyPoints(array|callable $points): void
    {
        $sources = new Container;
        $sources->instance('sample', new class($points) implements BriefSource
        {
            /** @param list<BriefPoint>|callable $points */
            public function __construct(private readonly mixed $points) {}

            public function group(): string
            {
                return 'agent';
            }

            public function points(Workspace $workspace, BriefContext $context): array
            {
                return is_callable($this->points) ? ($this->points)($workspace, $context) : $this->points;
            }
        });
        $sources->tag(['sample'], BriefSource::TAG);
        app()->instance(BriefSources::class, new BriefSources($sources));
    }

    /**
     * Un punto de ejemplo.
     *
     * @param  array<string, mixed>  $payload
     */
    public function point(string $key, string $group = 'agent', string $urgency = BriefPoint::GAIN, string $kind = 'link', ?float $money = null, ?float $magnitude = null,
        array $payload = [], string $to = 'bandeja', ?string $ability = null, bool $dismissible = true, bool $noticeOnly = false, ?string $title = null): BriefPoint
    {
        return new BriefPoint($key, $group, $urgency, $title ?? 'Punto '.$key, 'Por qué '.$key, 'Botón '.$key, ['kind' => $kind, 'to' => $to, 'payload' => $payload],
            $magnitude, $money, $ability, $dismissible, $noticeOnly);
    }

    /** «Para hoy» de esa persona. */
    public function brief(Workspace $ws, ?User $user = null, WorkspaceRole $role = WorkspaceRole::Owner): Brief
    {
        return app(CurrentWorkspace::class)->run($ws, fn () => app(MorningBrief::class)->for($ws, BriefContext::for($ws, $role, $user !== null ? (string) $user->id : null)));
    }

    /**
     * @param  list<BriefPoint>  $points
     * @return list<string>
     */
    public static function keys(array $points): array
    {
        return array_map(fn (BriefPoint $p) => $p->key, $points);
    }
}
