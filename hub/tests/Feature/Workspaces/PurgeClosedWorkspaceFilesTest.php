<?php

declare(strict_types=1);

use App\Domain\Workspaces\Actions\CloseWorkspace;
use App\Domain\Workspaces\Actions\PurgeClosedWorkspace;
use App\Domain\Workspaces\Support\WorkspaceClosure;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\Finder\Finder;

/* El borrado definitivo de un negocio se lleva también sus archivos (0.84.0, P22; docs/cumplimiento.md §10). */

it('borra las imágenes de las páginas, las ventanas y la agenda del negocio cerrado, y nada de otro', function (): void {
    Storage::fake('local');
    $owner = $this->userWith2fa();
    $closed = $this->workspaceFor($owner, 'Pinturas La 14');
    $open = $this->workspaceFor($owner, 'Café del Eje');
    $files = ['capture/%s/p1/logo.png', 'onsite/%s/w1/cover.png', 'bookings/%s/cover.png', 'inbox/%s/in/a.jpg', 'reviews/%s/r1/a.jpg'];
    foreach ([$closed, $open] as $ws) {
        foreach ($files as $file) {
            Storage::disk('local')->put(sprintf($file, $ws->id), 'x');
        }
    }
    app(CloseWorkspace::class)->handle($closed, $owner, 'Pinturas La 14');
    $this->travel(WorkspaceClosure::PURGE_DAYS + 1)->days();

    expect(app(PurgeClosedWorkspace::class)->handle($closed->fresh()))->not->toBeNull();

    foreach ($files as $file) {
        Storage::disk('local')->assertMissing(sprintf($file, $closed->id));
        Storage::disk('local')->assertExists(sprintf($file, $open->id));
    }
});

it('una carpeta nueva por negocio no se queda sin borrar', function (): void {
    $known = array_merge(...array_values(PurgeClosedWorkspace::DIRECTORIES));
    $found = [];
    foreach (Finder::create()->files()->name('*.php')->in(app_path())->contains('/Storage::disk|->storeAs\(|->disk\(\)|::disk\(\)/') as $file) {
        // 'carpeta/'.$x->workspace_id, 'carpeta/'.$workspace->id, "carpeta/{$x->workspace_id}".
        preg_match_all('/[\'"]([a-z][a-z-]*(?:\/[a-z][a-z-]*)*)\/(?:\'\s*\.\s*\$|\{\$)(?:\w+->)?(?:workspaceId|workspace_id|workspace->id)\b/', $file->getContents(), $m);
        foreach ($m[1] as $dir) {
            $found[$dir.'/{id}'] = $file->getRelativePathname();
        }
    }

    expect(array_keys($found))->toContain('capture/{id}', 'inbox/{id}', 'imports/{id}', 'agency/reports/{id}');
    expect(array_diff_key($found, array_flip($known)))->toBe([]);
});
