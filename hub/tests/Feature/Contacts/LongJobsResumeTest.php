<?php

use App\Domain\Consent\Models\ContactConsent;
use App\Domain\Contacts\Jobs\DeclareHistoryConsent;
use App\Domain\Contacts\Models\Contact;
use App\Domain\Contacts\Models\ContactImport;
use App\Support\Tenancy\CurrentWorkspace;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Support\Facades\File;

/*
 * Un trabajo largo que se corta porque el servidor se reinicia o se queda sin memoria (0.84.0) se retoma solo; si falla por un
 * error, no: se marca como fallido, como antes.
 */

it('los trabajos largos se retoman si el proceso se corta', function () {
    $jobs = collect(File::allFiles(app_path('Domain')))
        ->filter(fn ($f) => str_contains($f->getContents(), "onQueue('analytics')"))
        ->map(fn ($f) => 'App\\'.str_replace(['/', '.php'], ['\\', ''], $f->getRelativePathname()))
        ->map(fn (string $class) => str_replace('App\\', 'App\\Domain\\', $class))
        ->filter(fn (string $class) => is_subclass_of($class, ShouldQueue::class));

    expect($jobs->count())->toBeGreaterThan(8);
    foreach ($jobs as $class) {
        $defaults = (new ReflectionClass($class))->getDefaultProperties();
        // Sin `$tries`, los dos de config/horizon.php.
        expect($defaults['tries'] ?? 2)->toBeGreaterThanOrEqual(2, "{$class} tiene un solo intento: si el servidor se reinicia, se pierde");
    }
});

it('declarar el permiso del historial sigue desde la última tanda', function () {
    $this->useIngestInfrastructure();
    $ws = $this->workspaceFor($this->userWith2fa());
    [$site, $secret] = $this->connectedSite($ws);
    $events = array_map(fn (string $id) => $this->envelope($site, 'order.created', ['order' => $this->orderSnapshot([
        'order_id' => $id, 'number' => $id, 'customer_ref' => null, 'consents' => ['email_marketing' => false, 'whatsapp_marketing' => false, 'text_version' => 'v1'],
        'billing' => ['email' => "persona{$id}@ejemplo.com", 'phone' => ''],
    ])], ['source' => ['type' => 'import']]), ['1', '2', '3']);
    $this->postSigned($site, $secret, $events)->assertJsonPath('accepted', 3);
    $this->runWorker();

    app(CurrentWorkspace::class)->run($ws, function () use ($ws, $site) {
        $ids = Contact::query()->orderBy('id')->pluck('id')->all();
        expect($ids)->toHaveCount(3);
        $import = ContactImport::query()->create([
            'workspace_id' => $ws->id, 'kind' => 'history', 'site_id' => $site->id, 'filename' => 'historial', 'status' => 'running',
            'consent' => ['channels' => ['email'], 'source' => 'La casilla del pago', 'date' => now()->subYear()->toDateString(), 'legal_basis' => 'checkout_checkbox'],
            // La primera ya quedó registrada antes del corte.
            'mapping' => ['after' => $ids[0]], 'totals' => ['rows' => 1, 'created' => 0, 'updated' => 1, 'skipped' => 0, 'invalid' => 0, 'consents' => 1],
        ]);

        dispatch_sync(new DeclareHistoryConsent($ws->id, $import->id));

        $import->refresh();
        expect($import->errors)->toBe([])
            ->and($import->status)->toBe('completed')
            ->and($import->totals)->toMatchArray(['rows' => 3, 'updated' => 3, 'consents' => 3])
            ->and($import->mapping)->toBe([])
            ->and(ContactConsent::query()->orderBy('contact_id')->pluck('contact_id')->all())->toBe([$ids[1], $ids[2]]);
    });
});

it('si no se pudo retomar, la declaración no se queda «en curso»', function () {
    $ws = $this->workspaceFor($this->userWith2fa());
    $import = app(CurrentWorkspace::class)->run($ws, fn () => ContactImport::query()->create([
        'workspace_id' => $ws->id, 'kind' => 'history', 'filename' => 'historial', 'status' => 'running', 'mapping' => [],
        'totals' => ['rows' => 40, 'created' => 0, 'updated' => 40, 'skipped' => 0, 'invalid' => 0, 'consents' => 40],
    ]));

    (new DeclareHistoryConsent($ws->id, $import->id))->failed(new RuntimeException('se acabó el tiempo'));

    $import->refresh();
    expect($import->status)->toBe('failed')
        ->and($import->finished_at)->not->toBeNull()
        ->and($import->totals['consents'])->toBe(40)
        ->and($import->errors[0]['message'])->toContain('Vuelve a intentarlo');
});
