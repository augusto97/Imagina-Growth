<?php

use App\Support\Http\WebhookBodyLimit;

/*
 * El tope del cuerpo de los avisos entrantes (0.67.0, auditoría C3), antes de Laravel (`public/index.php`): un cuerpo
 * más grande que el de cualquier proveedor responde 413 sin leerlo ni decodificar su JSON.
 */

it('cada ruta de avisos tiene su tope y lo demás no tiene', function () {
    expect(WebhookBodyLimit::limitFor('/webhooks/meta'))->toBe(4_194_304)
        ->and(WebhookBodyLimit::limitFor('/webhooks/email/brevo/chn_1'))->toBe(4_194_304)
        ->and(WebhookBodyLimit::limitFor('/webhooks/google/lead-forms/glf_x'))->toBe(262_144)
        ->and(WebhookBodyLimit::limitFor('/webhooks/linkedin/leads'))->toBe(262_144)
        ->and(WebhookBodyLimit::limitFor('/legal/meta/borrado'))->toBe(262_144)
        ->and(WebhookBodyLimit::limitFor('/webhooks/ses'))->toBe(1_048_576)
        ->and(WebhookBodyLimit::limitFor('/webhooks/ses/inbound'))->toBe(1_048_576)
        ->and(WebhookBodyLimit::limitFor('/webhooks/mail/clave'))->toBe(27_262_976)
        ->and(WebhookBodyLimit::limitFor('/webhooks/payments/wompi/pay_1'))->toBe(1_048_576)
        ->and(WebhookBodyLimit::limitFor('/api/w/ws_1/contacts/import'))->toBeNull()
        ->and(WebhookBodyLimit::limitFor('/ingest/v1/batch'))->toBeNull()
        ->and(WebhookBodyLimit::limitFor('/'))->toBeNull();
});

it('rechaza por Content-Length, con o sin la consulta en la URL, y deja pasar lo que cabe', function () {
    expect(WebhookBodyLimit::tooLarge(['REQUEST_URI' => '/webhooks/ses', 'CONTENT_LENGTH' => '1048577']))->toBeTrue()
        ->and(WebhookBodyLimit::tooLarge(['REQUEST_URI' => '/webhooks/ses', 'CONTENT_LENGTH' => '1048576']))->toBeFalse()
        ->and(WebhookBodyLimit::tooLarge(['REQUEST_URI' => '/webhooks/linkedin/leads?x=1', 'HTTP_CONTENT_LENGTH' => '300000']))->toBeTrue()
        ->and(WebhookBodyLimit::tooLarge(['REQUEST_URI' => '/webhooks/meta', 'CONTENT_LENGTH' => '3000000']))->toBeFalse()
        ->and(WebhookBodyLimit::tooLarge(['REQUEST_URI' => '//webhooks/zender/chn_1', 'CONTENT_LENGTH' => '20000000']))->toBeTrue()
        ->and(WebhookBodyLimit::tooLarge(['REQUEST_URI' => '/%77ebhooks/ses', 'CONTENT_LENGTH' => '20000000']))->toBeTrue()
        ->and(WebhookBodyLimit::tooLarge(['REQUEST_URI' => '/api/w/ws_1/uploads', 'CONTENT_LENGTH' => '20000000']))->toBeFalse()
        ->and(WebhookBodyLimit::tooLarge(['REQUEST_URI' => '/webhooks/ses']))->toBeFalse()
        ->and(WebhookBodyLimit::tooLarge(['REQUEST_URI' => '/webhooks/ses', 'CONTENT_LENGTH' => 'abc']))->toBeFalse();
});

it('public/index.php revisa el tope antes de arrancar Laravel', function () {
    $index = (string) file_get_contents(base_path('public/index.php'));
    $guard = strpos($index, 'WebhookBodyLimit::tooLarge($_SERVER)');
    expect($guard)->not->toBeFalse()->and($guard)->toBeLessThan((int) strpos($index, 'bootstrap/app.php'));
});
