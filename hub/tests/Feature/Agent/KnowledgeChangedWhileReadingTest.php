<?php

use App\Domain\Knowledge\Actions\IndexKnowledgeSource;
use App\Domain\Knowledge\Jobs\ProcessKnowledgeSource;
use App\Domain\Knowledge\Models\KnowledgeChunk;
use App\Domain\Knowledge\Models\KnowledgeSource;
use App\Support\Tenancy\CurrentWorkspace;
use Illuminate\Bus\UniqueLock;
use Illuminate\Contracts\Cache\Repository;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;

/*
 * Corregir algo de la biblioteca mientras el agente lo está leyendo (0.84.0, auditoría C32): quedaba «Lista» con lo de antes,
 * porque el trabajo del cambio se descartaba (otro de esa fuente corría) y el que corría guardaba sin mirar si había cambiado.
 */
beforeEach(function () {
    $this->owner = $this->userWith2fa();
    $this->ws = $this->workspaceFor($this->owner);
    $this->api = "/api/w/{$this->ws->publicId()}/agent/knowledge/sources";
    $this->in = fn (callable $fn) => app(CurrentWorkspace::class)->run($this->ws, $fn);
    $this->source = fn (): KnowledgeSource => ($this->in)(fn () => KnowledgeSource::query()->sole());
    $this->knows = fn (): string => ($this->in)(fn () => KnowledgeChunk::query()->orderBy('position')->pluck('text')->implode(' '));
    $this->page = fn (string $title) => Http::response("<html><head><title>{$title}</title></head><body><main><h1>{$title}</h1><p>".str_repeat("Contenido de {$title} con sus precios y horarios. ", 10).'</p></main></body></html>', 200, ['Content-Type' => 'text/html']);
});

/** Lo que la persona hace mientras se lee la página vieja, una sola vez. */
function whileReading($test, callable $change, ?callable $old = null): void
{
    $done = false;
    Http::fake([
        'spa.co/viejo' => function () use ($test, $change, $old, &$done) {
            if (! $done) {
                $done = true;
                $change(($test->source)()->publicId());
            }

            return $old !== null ? $old() : ($test->page)('Precios viejos');
        },
        'spa.co/nuevo' => fn () => ($test->page)('Precios nuevos'),
    ]);
    $test->actingAs($test->owner)->postJson($test->api, ['kind' => 'web', 'url' => 'https://spa.co/viejo'])->assertCreated();
}

it('si corrigen la dirección mientras se lee la anterior, aprende la nueva', function () {
    whileReading($this, fn (string $id) => $this->postJson("{$this->api}/{$id}", ['url' => 'https://spa.co/nuevo'])->assertOk());

    $source = ($this->source)();
    expect($source->url)->toBe('https://spa.co/nuevo')->and($source->status)->toBe('ready')->and($source->title)->toBe('Precios nuevos')
        ->and(($this->knows)())->toContain('Precios nuevos')->not->toContain('Precios viejos');
});

it('si la anterior falla después del cambio, no la marca con error', function () {
    whileReading($this, fn (string $id) => $this->postJson("{$this->api}/{$id}", ['url' => 'https://spa.co/nuevo'])->assertOk(), fn () => Http::response('no existe', 404));

    expect(($this->source)()->only(['status', 'error']))->toBe(['status' => 'ready', 'error' => null])->and(($this->knows)())->toContain('Precios nuevos');
});

it('si la borran mientras se lee, no vuelve a aparecer ni deja nada suelto', function () {
    Queue::fake();
    whileReading($this, fn (string $id) => $this->deleteJson("{$this->api}/{$id}")->assertOk());
    ($this->in)(fn () => app(IndexKnowledgeSource::class)->handle(KnowledgeSource::query()->sole()));

    expect(($this->in)(fn () => [KnowledgeSource::query()->count(), KnowledgeChunk::query()->count()]))->toBe([0, 0]);
});

it('si solo le ponen nombre mientras se lee, el nombre se queda', function () {
    whileReading($this, fn (string $id) => $this->postJson("{$this->api}/{$id}", ['title' => 'Lista de precios'])->assertOk());

    expect(($this->source)()->only(['title', 'status']))->toBe(['title' => 'Lista de precios', 'status' => 'ready'])->and(($this->knows)())->toContain('Precios viejos');
});

it('«Volver a leer» mientras se lee no duplica lo que sabe', function () {
    whileReading($this, fn (string $id) => $this->postJson("{$this->api}/{$id}/resync")->assertOk());

    expect(substr_count(($this->knows)(), 'Contenido de Precios viejos'))->toBe(10)->and(($this->source)()->status)->toBe('ready');
});

it('guardar un cambio con otro trabajo de esa fuente corriendo encola el suyo; mientras espera, no se repite', function () {
    Queue::fake();
    $id = $this->actingAs($this->owner)->postJson($this->api, ['kind' => 'faq', 'question' => '¿Cuánto vale la limpieza?', 'body' => 'Vale $90.000'])->assertCreated()->json('source.id');
    $change = fn (string $body) => $this->postJson("{$this->api}/{$id}", ['question' => '¿Cuánto vale la limpieza?', 'body' => $body])->assertOk();
    $change('Vale $100.000');
    Queue::assertPushedTimes(ProcessKnowledgeSource::class, 1);

    // El primero ya empezó: soltó su turno y leyó «$100.000» antes del cambio.
    $running = ($this->source)();
    (new UniqueLock(app(Repository::class)))->release(new ProcessKnowledgeSource($this->ws->id, $running->id));
    $change('Vale $120.000');
    Queue::assertPushedTimes(ProcessKnowledgeSource::class, 2);
    ($this->in)(fn () => app(IndexKnowledgeSource::class)->handle($running));
    expect(($this->source)()->status)->toBe('processing')->and(($this->knows)())->toBe('');
    ($this->in)(fn () => app()->call([new ProcessKnowledgeSource($this->ws->id, $running->id), 'handle']));
    expect(($this->source)()->status)->toBe('ready')->and(($this->knows)())->toContain('$120.000')->not->toContain('$100.000');
});

it('un archivo cambiado mientras se lee el anterior', function () {
    Storage::fake('local');
    Queue::fake();
    $id = $this->actingAs($this->owner)->postJson($this->api, ['kind' => 'file', 'file' => UploadedFile::fake()->createWithContent('precios.txt', 'La limpieza vale $90.000 en consultorio.')])->assertCreated()->json('source.id');
    $running = ($this->source)();
    $this->postJson("{$this->api}/{$id}", ['file' => UploadedFile::fake()->createWithContent('precios.txt', 'La limpieza vale $120.000 en consultorio.')])->assertOk();
    // El archivo viejo ya no está: antes la dejaba «No se pudo leer».
    ($this->in)(fn () => app(IndexKnowledgeSource::class)->handle($running));
    expect(($this->source)()->only(['status', 'error']))->toBe(['status' => 'processing', 'error' => null]);
    ($this->in)(fn () => app()->call([new ProcessKnowledgeSource($this->ws->id, $running->id), 'handle']));
    expect(($this->source)()->status)->toBe('ready')->and(($this->knows)())->toContain('$120.000');
});
