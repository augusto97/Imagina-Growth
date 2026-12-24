<?php

use App\Domain\Payments\Models\PaymentAccount;
use App\Domain\SalesQuotes\Support\QuoteSettings;
use App\Domain\Templates\Models\Template;
use App\Domain\Workspaces\Models\AuditLog;
use Illuminate\Support\Facades\Http;

require_once __DIR__.'/QuotePanelFixtures.php';

/*
 * Los ajustes de las cotizaciones (0.92.0, docs/diseno/venta-en-el-chat.md §2.1): los impuestos y las condiciones se escriben una vez y con eso empiezan
 * todas las que vengan.
 */

beforeEach(fn () => sqtSetup($this));

it('de fábrica no suma impuestos ni prende nada', function () {
    $state = sqpCall($this, 'GET', 'settings')->assertOk()->json();
    expect($state['settings'])->toBe(['taxes' => 'none', 'tax_rate' => null, 'first_number' => 1, 'verify' => false, 'win_on_accept' => false, 'pay_by_hand' => null, 'terms' => null])
        ->and($state)->toMatchArray(['next_number' => 1, 'last_number' => null, 'gateway' => ['provider' => 'Mercado Pago', 'currency' => 'COP'], 'can_edit' => true])
        ->and($state['template'])->toHaveKeys(['status', 'advice']);
});

it('los impuestos y las condiciones se escriben una vez, y con eso empieza la que sigue', function () {
    $terms = "El precio vale por 15 días.\nEl anticipo aparta la fecha.";
    sqpCall($this, 'PUT', 'settings', ['taxes' => 'added', 'tax_rate' => 19, 'terms' => '  '.$terms.' ', 'first_number' => 1042])->assertOk()
        ->assertJsonPath('settings.tax_rate', '19.00')->assertJsonPath('settings.terms', $terms)->assertJsonPath('next_number', 1042);
    $start = fn (): array => sqpCall($this, 'GET', 'start?contact='.$this->ana->publicId())->assertOk()->json('defaults');
    expect($start())->toMatchArray(['taxes' => 'added', 'tax_rate' => '19.00', 'terms' => $terms, 'deposit_type' => 'none', 'valid_days' => 15]);

    // La que se manda recuerda el anticipo y los días; las condiciones siguen siendo las del negocio.
    $this->ws->refresh();
    $sent = sqtSent($this, ['valid_days' => 8]);
    expect($sent->number)->toBe(1042)->and($start())->toMatchArray(['terms' => $terms, 'deposit_type' => 'percent', 'deposit' => '50.00', 'valid_days' => 8])
        ->and(sqpCall($this, 'GET', 'settings')->json())->toMatchArray(['next_number' => 1043, 'last_number' => 1042]);

    // Sin condiciones del negocio, las de la última.
    sqpCall($this, 'PUT', 'settings', ['terms' => ''])->assertOk()->assertJsonPath('settings.terms', null)->assertJsonPath('settings.tax_rate', '19.00');
    expect($start()['terms'])->toBe('El anticipo aparta la fecha.');
    // Queda en la auditoría qué cambió, sin copiar los textos.
    expect(sqpIn($this, fn () => AuditLog::query()->where('action', 'sales_quote.settings_updated')->orderBy('id')->get()->map(fn ($a) => $a->changes)->all()))->toEqual([
        ['before' => ['taxes' => 'none', 'tax_rate' => null, 'first_number' => 1], 'after' => ['taxes' => 'added', 'tax_rate' => '19.00', 'first_number' => 1042], 'fields' => ['terms']],
        ['fields' => ['terms']],
    ]);
    // Guardar lo mismo no deja otra línea.
    sqpCall($this, 'PUT', 'settings', ['terms' => ''])->assertOk();
    expect(sqpIn($this, fn () => AuditLog::query()->where('action', 'sales_quote.settings_updated')->count()))->toBe(2);
});

it('dice qué falta con palabras de todos los días', function (array $body, string $field, string $says) {
    expect(sqpCall($this, 'PUT', 'settings', $body)->assertUnprocessable()->json("errors.{$field}.0"))->toBe($says);
})->with([
    [['taxes' => 'added'], 'tax_rate', 'Escribe cuánto es el impuesto.'], [['taxes' => 'added', 'tax_rate' => 190], 'tax_rate', 'El impuesto va de 0 a 100 %.'],
    [['first_number' => 0], 'first_number', 'Escribe un número entre 1 y 99.999.999.'], [['terms' => str_repeat('a', 4001)], 'terms', 'Las condiciones pueden tener hasta 4.000 letras.'],
]);

it('los ve quien usa el embudo y los cambia quien administra los servicios', function () {
    $agent = sqpAgent($this);
    expect(sqpCall($this, 'GET', 'settings', as: $agent)->assertOk()->json('can_edit'))->toBeFalse();
    sqpCall($this, 'PUT', 'settings', ['verify' => true], $agent)->assertForbidden();
    sqpCall($this, 'POST', 'settings/template', [], $agent)->assertForbidden();
    expect(sqpIn($this, fn () => QuoteSettings::for($this->ws->refresh())['verify']))->toBeFalse();
    sqpIn($this, fn () => PaymentAccount::query()->delete());
    expect(sqpCall($this, 'GET', 'settings')->json('gateway'))->toBeNull();
});

it('pide la plantilla de WhatsApp desde los ajustes; sin un número conectado, dice qué falta', function () {
    Http::fake();
    expect(sqpCall($this, 'POST', 'settings/template')->assertUnprocessable()->json('message'))->toBe('Conecta tu WhatsApp en Conexiones y vuelve aquí.')
        ->and(sqpIn($this, fn () => Template::query()->count()))->toBe(0)->and(sqpCall($this, 'GET', 'settings')->json('template.status'))->toBe('none');
    Http::assertNothingSent();
});
