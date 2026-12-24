<?php

use App\Domain\Capture\Support\QrImage;

/* El QR de «App en el celular» (0.85.0): sin sesión y con el dominio por el que se entró. */
it('el QR abre /celular en el mismo dominio', function () {
    $qr = fn (string $host) => $this->get("https://{$host}/marca/app-qr.svg")->assertOk()->assertHeader('Content-Type', 'image/svg+xml')->getContent();

    expect($qr('growth.example.com'))->toBe(QrImage::svg('https://growth.example.com/celular'))
        ->and($qr('panel.agencia.example.com'))->toBe(QrImage::svg('https://panel.agencia.example.com/celular'));
});

it('/celular lo atiende la app, con o sin sesión', function () {
    $this->withoutVite();
    $this->get('/celular')->assertOk()->assertSee('id="root"', false);
});
