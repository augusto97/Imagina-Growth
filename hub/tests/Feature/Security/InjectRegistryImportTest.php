<?php

use App\Domain\Messaging\Models\Suppression;
use App\Support\Tenancy\CurrentWorkspace;
use Illuminate\Http\UploadedFile;

/*
 * La importación del registro de exclusión RNE/REPEP (0.67.0, seguridad E13): el archivo se lee por trozos (una sola
 * línea de muchos MB no se vuelve millones de celdas en memoria), con tope de peso, de números y de tiempo.
 * Prefijo de las ayudas: «iri».
 */

beforeEach(function () {
    $this->owner = $this->userWith2fa();
    $this->ws = $this->workspaceFor($this->owner);
    $this->api = "/api/w/{$this->ws->publicId()}";
});

function iriImport($test, string $content, string $name = 'rne.csv')
{
    return $test->actingAs($test->owner)->post("{$test->api}/suppressions/registry", ['country' => 'CO', 'file' => UploadedFile::fake()->createWithContent($name, $content)], ['Accept' => 'application/json']);
}

it('lee un archivo de una sola línea larguísima por trozos, sin perder el número partido entre trozos', function () {
    // Unos 6 MB en una sola línea: basura, un número que cae justo en el corte de 8 KB y una celda gigante.
    $filler = str_repeat('x', 8180);
    $content = $filler.';3001234567;'.str_repeat('9', 300000).';'.str_repeat('abc;', 1_500_000).'3105550000';
    $before = memory_get_usage();

    $res = iriImport($this, $content)->assertOk();

    expect($res->json())->toBe(['rows' => 2, 'added' => 4])
        ->and(memory_get_peak_usage() - $before)->toBeLessThan(64 * 1024 * 1024)
        ->and(app(CurrentWorkspace::class)->run($this->ws, fn () => Suppression::query()->where('reason', 'rne')->count()))->toBe(4);
});

it('con más números que el tope importa hasta el tope y avisa que quedó archivo por leer', function () {
    config(['igr-messaging.suppression.registry_max_rows' => 3]);
    $res = iriImport($this, "3001234561\n3001234562\n3001234563\n3001234564\n3001234565\n")->assertOk();

    expect($res->json())->toBe(['rows' => 3, 'added' => 6, 'truncated' => true]);
});

it('rechaza un archivo más pesado que el tope', function () {
    config(['igr-messaging.suppression.registry_max_mb' => 1]);
    iriImport($this, str_repeat("3001234567\n", 120_000))->assertUnprocessable()->assertJsonValidationErrors('file');
});
