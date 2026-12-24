<?php

declare(strict_types=1);

use App\Domain\Home\Brief\BriefContext;
use App\Domain\Home\Brief\BriefPoint;
use App\Domain\Home\Brief\BriefSource;
use App\Domain\Home\Brief\BriefSources;
use App\Domain\Workspaces\Enums\WorkspaceRole;
use App\Domain\Workspaces\Models\Workspace;
use App\Support\Tenancy\CurrentWorkspace;
use Illuminate\Support\Facades\Exceptions;

/** Una fuente de ejemplo con los puntos que se le den. @param list<BriefPoint>|Throwable $points */
function briefSource(string $group, array|Throwable $points): BriefSource
{
    return new class($group, $points) implements BriefSource
    {
        public function __construct(private readonly string $group, private readonly array|Throwable $points) {}

        public function group(): string
        {
            return $this->group;
        }

        public function points(Workspace $workspace, BriefContext $context): array
        {
            return $this->points instanceof Throwable ? throw $this->points : $this->points;
        }
    };
}

function briefPoint(string $key, ?string $ability = null, string $title = 'Punto'): BriefPoint
{
    return new BriefPoint($key, 'agent', BriefPoint::GAIN, $title, 'Por qué', 'Ver', ['kind' => 'link', 'to' => 'bandeja'], ability: $ability);
}

/** @param array<string, BriefSource> $sources @return list<string> */
function briefKeys(Workspace $ws, WorkspaceRole $role, array $sources): array
{
    foreach ($sources as $name => $source) {
        app()->instance('test.brief.'.$name, $source);
        app()->tag(['test.brief.'.$name], BriefSource::TAG);
    }

    return app(CurrentWorkspace::class)->run($ws, fn () => array_map(fn (BriefPoint $p) => $p->key, app(BriefSources::class)->points($ws, BriefContext::for($ws, $role))));
}

it('junta los puntos de todas las fuentes y cada clave sale una sola vez', function () {
    $ws = $this->workspaceFor($this->userWith2fa());

    expect(briefKeys($ws, WorkspaceRole::Owner, [
        'a' => briefSource('agent', [briefPoint('gap:1'), briefPoint('gap:2')]),
        'b' => briefSource('flows', [briefPoint('gap:2', title: 'Repetido'), briefPoint('flow:1')]),
    ]))->toContain('gap:1', 'gap:2', 'flow:1')->and(array_count_values(briefKeys($ws, WorkspaceRole::Owner, []))['gap:2'])->toBe(1);
});

it('solo muestra lo que esa persona puede atender', function () {
    $ws = $this->workspaceFor($this->userWith2fa());
    $sources = ['a' => briefSource('agent', [briefPoint('libre'), briefPoint('de_quien_administra', 'manageInbox')])];

    expect(briefKeys($ws, WorkspaceRole::Owner, $sources))->toContain('libre', 'de_quien_administra')
        ->and(briefKeys($ws, WorkspaceRole::Viewer, []))->toContain('libre')->not->toContain('de_quien_administra');
});

it('si una fuente falla, las demás siguen y queda en los registros', function () {
    $ws = $this->workspaceFor($this->userWith2fa());
    Exceptions::fake();

    expect(briefKeys($ws, WorkspaceRole::Owner, [
        'mala' => briefSource('flows', new RuntimeException('sin conexión')),
        'buena' => briefSource('agent', [briefPoint('gap:1')]),
    ]))->toContain('gap:1');
    Exceptions::assertReported(RuntimeException::class);
});

it('la hora del contexto va en la zona del negocio', function () {
    $ws = $this->workspaceFor($this->userWith2fa());
    $ws->forceFill(['timezone' => 'America/Mexico_City'])->save();

    expect(BriefContext::for($ws, WorkspaceRole::Owner)->now->timezoneName)->toBe('America/Mexico_City');
});
