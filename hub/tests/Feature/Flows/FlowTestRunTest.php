<?php

use App\Domain\Messaging\Contracts\MessageDispatcher;
use App\Domain\Messaging\Data\DispatchResult;
use App\Domain\Messaging\Data\OutboundMessage;
use App\Domain\Messaging\Testing\FakeMessageDispatcher;
use Tests\Feature\Flows\Support\FlowFixtures;

uses(FlowFixtures::class);

/* «Probar» una automatización dice qué pasó (0.84.0, revisión M17): el teléfono como se marca, datos de ejemplo de lo que trae el comienzo y el motivo en palabras. */

beforeEach(function () {
    $this->flowWorld();
    $this->id = $this->actingAs($this->owner)->postJson($this->api('/library/abandoned_cart'))->assertCreated()->json('id');
    $this->try = fn (?string $phone) => $this->actingAs($this->owner)->postJson($this->api("/{$this->id}/test"), ['contact_id' => $this->contact->publicId(), 'phone' => $phone]);
});

it('acepta el teléfono como se marca en el país del negocio y dice cómo escribirlo si no sirve', function () {
    $fake = FakeMessageDispatcher::install();
    ($this->try)('300 555 0000')->assertOk();
    expect($fake->dispatched[0]->to)->toBe('+573005550000');

    ($this->try)('12')->assertUnprocessable()->assertJsonPath('errors.phone.0', 'Revisa el número: escríbelo como lo marcas o con el indicativo del país (+57…).');
});

it('los mensajes llevan datos de ejemplo de lo que trae el comienzo, porque a la prueba nadie llegó por él', function () {
    $fake = FakeMessageDispatcher::install();
    ($this->try)('+573005550000')->assertOk();
    expect($fake->dispatched[0]->context['carrito']['cantidad_items'])->toBe(3)
        ->and($fake->dispatched[0]->context)->not->toHaveKeys(['cita', 'lead']) // solo lo de este comienzo
        ->and($fake->dispatched[2]->context['cupon']['codigo'])->toStartWith('PRUEBA-'); // el del paso, no el de ejemplo
});

it('si un mensaje no se puede armar, dice qué le falta', function () {
    app()->instance(MessageDispatcher::class, new class implements MessageDispatcher
    {
        public function dispatch(OutboundMessage $message): DispatchResult
        {
            return DispatchResult::denied('template_error', 'Falta un dato en el botón 1.');
        }
    });
    $step = collect(($this->try)('+573005550000')->assertOk()->json('steps'))->firstWhere('outcome', 'denied');
    expect($step['details'])->toMatchArray(['reason' => 'template_error', 'error' => 'Falta un dato en el botón 1.']);
});
