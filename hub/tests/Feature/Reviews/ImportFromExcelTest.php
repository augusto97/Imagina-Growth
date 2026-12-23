<?php

use App\Domain\Reviews\Actions\ImportReviews;
use App\Domain\Reviews\Models\Review;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Tests\Feature\Reviews\Support\ReviewsFixtures;

/*
 * Importar reseñas desde el Excel de la región (0.84.0, S35): separa con punto y coma, escribe día/mes/año y guarda las tildes
 * en otra codificación. Antes el texto se dañaba, la fecha quedaba en la de hoy o con el mes y el día al revés, y subir el
 * mismo archivo otro día repetía las reseñas.
 */

uses(ReviewsFixtures::class);

beforeEach(function () {
    $this->travelTo('2026-12-20 15:22:10');
    $this->reviewsSetUp();
    Storage::fake('local');
    $this->upload = function (string $csv, string $encoding = 'Windows-1252') {
        $file = UploadedFile::fake()->createWithContent('resenas.csv', $encoding === 'UTF-8' ? $csv : mb_convert_encoding($csv, $encoding, 'UTF-8'));

        return $this->actingAs($this->owner)->post("/api/w/{$this->ws->publicId()}/reviews/imports", ['file' => $file, 'format' => 'csv'], ['Accept' => 'application/json'])->assertOk();
    };
    $this->dates = fn (): array => $this->reviewsInWs(fn () => Review::query()->orderBy('id')->get()->map(fn (Review $r) => $r->created_at->setTimezone('America/Bogota')->toDateString())->all());
});

it('lee las tildes, el punto y coma y el día antes del mes, y subirlo otro día no repite nada', function () {
    $csv = "producto;calificación;comentario;nombre;fecha;respuesta\r\n88;5;Muy buena atención;José Peña;15/12/2025;¡Gracias, José!\r\n88;4;Rinde bien;María Núñez;05/11/2025;\r\n";
    ($this->upload)($csv)->assertJsonPath('created', 2)->assertJsonPath('errors', []);
    $reviews = $this->reviewsInWs(fn () => Review::query()->orderBy('id')->get());
    expect($reviews->pluck('body')->all())->toBe(['Muy buena atención', 'Rinde bien'])->and($reviews->pluck('author_name')->all())->toBe(['José P.', 'María N.'])
        ->and($reviews[0]->owner_reply)->toBe('¡Gracias, José!')->and(($this->dates)())->toBe(['2025-12-15', '2025-11-05']);

    $this->travel(3)->days();
    ($this->upload)($csv)->assertJsonPath('created', 0)->assertJsonPath('duplicates', 2);
});

it('entiende las otras formas de escribir la fecha', function () {
    $rows = ['5 de noviembre de 2025', '05-nov-2025', '5.11.25', '2025/11/05', '05/11/2025 3:30 p. m.', 'Nov 5, 2025', '2025-11-05T15:30:00-05:00'];
    $csv = "calificacion,comentario,fecha\n".implode("\n", array_map(fn (string $d, int $i) => "5,Texto {$i},\"{$d}\"", $rows, array_keys($rows)));
    ($this->upload)($csv, 'UTF-8')->assertJsonPath('created', 7)->assertJsonPath('errors', []);
    expect(($this->dates)())->each->toBe('2025-11-05');
});

it('un archivo con el mes primero se lee así si alguna de sus fechas lo demuestra', function () {
    ($this->upload)("rating,body,date\n5,Uno,11/25/2025\n5,Dos,05/11/2025\n", 'UTF-8')->assertJsonPath('created', 2);
    expect(($this->dates)())->toBe(['2025-11-25', '2025-05-11']);
});

it('una fecha que no se entiende no se cambia por la de hoy: dice en qué fila está y cómo escribirla', function () {
    $errors = ($this->upload)("calificacion,comentario,fecha\n5,Uno,hace rato\n5,Dos,31/02/2026\n5,Tres,01/01/2030\n4,Cuatro,20/12/2026\n", 'UTF-8')
        ->assertJsonPath('created', 1)->json('errors');
    expect(array_column($errors, 'row'))->toBe([2, 3, 4])
        ->and($errors[0]['message'])->toBe('No entendimos la fecha «hace rato». Escríbela así: 31/12/2025.')
        ->and($errors[2]['message'])->toContain('todavía no llega');
});

it('sin fecha queda la de hoy, pero subirla otro día no la repite', function () {
    $csv = "calificacion,comentario,nombre\n5,Muy bien,Ana Ruiz\n";
    ($this->upload)($csv, 'UTF-8')->assertJsonPath('created', 1);
    $this->travel(2)->days();
    ($this->upload)($csv, 'UTF-8')->assertJsonPath('created', 0)->assertJsonPath('duplicates', 1);
});

it('dos personas que escribieron lo mismo no se confunden, tengan o no fecha', function () {
    $csv = "calificacion,comentario,nombre,fecha\n5,Excelente,Ana Ruiz,\n5,Excelente,Ana Rodríguez,\n5,Excelente,,05/11/2025\n5,Excelente,,15/11/2025\n";
    ($this->upload)($csv, 'UTF-8')->assertJsonPath('created', 4);
    ($this->upload)($csv, 'UTF-8')->assertJsonPath('created', 0)->assertJsonPath('duplicates', 4)->assertJsonPath('fixed', 0);
    ($this->upload)("calificacion,comentario,nombre,fecha\n5,Excelente,,25/11/2025\n", 'UTF-8')->assertJsonPath('created', 1)->assertJsonPath('fixed', 0);
});

it('las que se dañaron con una versión anterior se corrigen al subir el mismo archivo, sin repetirse', function () {
    // Como quedaban antes: «05/11/2025» en mayo, «15/12/2025» en el momento de la importación y las tildes rotas.
    $old = function (string $author, string $body, string $date, string $keyDate): void {
        $this->reviewsInWs(fn () => (new Review)->forceFill([
            'workspace_id' => $this->ws->id, 'site_id' => $this->site->id, 'external_product_id' => '88', 'rating' => 5, 'body' => $body, 'author_name' => ImportReviews::shortName($author), 'status' => 'published',
            'source' => 'import', 'published_at' => $date, 'created_at' => $date, 'sync_status' => 'skipped',
            'import_key' => hash('sha256', implode('|', [$this->site->id, '88', mb_strtolower($author), $keyDate, 5, md5($body)])),
        ])->save());
    };
    $old('Jos? Pe?a', 'Muy buena atenci?n', '2025-05-11 00:00:00', '2025-05-11');
    $old('Ana Ruiz', 'Todo perfecto', '2026-12-18 14:03:27', '2026-12-18');
    $csv = "producto;calificacion;comentario;nombre;fecha\r\n88;5;Muy buena atención;José Peña;05/11/2025\r\n88;5;Todo perfecto;Ana Ruiz;15/12/2025\r\n";
    ($this->upload)($csv)->assertJsonPath('created', 0)->assertJsonPath('fixed', 2)->assertJsonPath('duplicates', 0);
    $reviews = $this->reviewsInWs(fn () => Review::query()->orderBy('id')->get());
    expect($reviews)->toHaveCount(2)->and($reviews[0]->body)->toBe('Muy buena atención')->and($reviews[0]->author_name)->toBe('José P.')
        ->and(($this->dates)())->toBe(['2025-11-05', '2025-12-15'])->and($reviews[1]->published_at->setTimezone('America/Bogota')->toDateString())->toBe('2025-12-15');
    ($this->upload)($csv)->assertJsonPath('created', 0)->assertJsonPath('fixed', 0)->assertJsonPath('duplicates', 2);
});
