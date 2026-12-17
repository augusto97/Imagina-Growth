<?php

use App\Domain\Reviews\Http\Public\OpenReviewController;
use App\Domain\Reviews\Models\Review;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Storage;
use Tests\Feature\Reviews\Support\ReviewsFixtures;

/*
 * 0.67.0, auditoría B15: las fotos de «Escribir reseña» se miden antes de decodificarlas (25 MP cada una y 60 MP por envío),
 * pocas se decodifican a la vez por servidor y la marca del formulario es de un solo uso. Antes cinco PNG de 7.000 × 7.000
 * (pocos KB comprimidos) pedían cientos de MB a cada hilo y tumbaban el proceso de la app.
 */

uses(ReviewsFixtures::class);

beforeEach(function () {
    $this->reviewsSetUp();
    Storage::fake('local');
    $this->key = $this->site->public_key;
    $this->send = fn (array $files, ?string $stamp = null) => $this->post("/r/escribir/{$this->key}?p=88", [
        't' => $stamp ?? OpenReviewController::stamp($this->site, time() - 10), 'rating' => 5, 'author_name' => 'Ana R.', 'media' => $files,
    ]);
});

/** Solo el encabezado de un PNG enorme: `getimagesize` lo lee; decodificarlo fallaría (no hay píxeles). */
function pubReviewPng(int $w, int $h, string $name = 'bomba.png'): UploadedFile
{
    $chunk = fn (string $type, string $data) => pack('N', strlen($data)).$type.$data.pack('N', crc32($type.$data));
    $png = "\x89PNG\r\n\x1a\n".$chunk('IHDR', pack('NNCCCCC', $w, $h, 8, 2, 0, 0, 0)).$chunk('IDAT', (string) gzcompress('')).$chunk('IEND', '');

    return UploadedFile::fake()->createWithContent($name, $png);
}

function pubReviewJpeg(): UploadedFile
{
    $img = imagecreatetruecolor(40, 30);
    ob_start();
    imagejpeg($img, null, 70);
    imagedestroy($img);

    return UploadedFile::fake()->createWithContent('foto.jpg', (string) ob_get_clean());
}

it('rechaza por sus dimensiones una foto de más de 25 MP sin decodificarla', function () {
    ($this->send)([pubReviewPng(7000, 5000)])->assertStatus(422)->assertSee('La foto es demasiado grande.');
    expect($this->reviewsInWs(fn () => Review::query()->count()))->toBe(0);
});

it('rechaza un envío que suma demasiados píxeles antes de decodificar la primera foto', function () {
    $files = array_map(fn ($i) => pubReviewPng(5000, 4000, "f{$i}.png"), range(1, 4)); // 80 MP en total
    ($this->send)($files)->assertStatus(422)->assertSee('Las fotos son demasiado grandes');
    expect($this->reviewsInWs(fn () => Review::query()->count()))->toBe(0);
});

it('con todos los turnos de decodificación ocupados pide reintentar en lugar de decodificar', function () {
    config(['igr-reviews.uploads.decode_slots' => 1, 'igr-reviews.uploads.decode_wait_seconds' => 0]);
    $busy = Cache::lock('igr-review-decode:'.substr(hash('sha256', (string) gethostname()), 0, 12).':0', 60);
    expect($busy->get())->toBeTrue();

    ($this->send)([pubReviewJpeg()])->assertStatus(422)->assertSee('Estamos recibiendo muchas fotos');
    expect($this->reviewsInWs(fn () => Review::query()->count()))->toBe(0);

    $busy->release();
    ($this->send)([pubReviewJpeg()])->assertRedirect();
    expect($this->reviewsInWs(fn () => Review::query()->count()))->toBe(1);
});

it('la marca del formulario sirve para un solo envío', function () {
    $stamp = OpenReviewController::stamp($this->site, time() - 10);
    ($this->send)([], $stamp)->assertRedirect();
    ($this->send)([], $stamp)->assertRedirect(); // las gracias, sin guardar otra
    expect($this->reviewsInWs(fn () => Review::query()->count()))->toBe(1);
});
