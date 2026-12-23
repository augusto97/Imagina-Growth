<?php

use App\Domain\Templates\Library\TemplateLibrary;
use App\Domain\Templates\Models\Template;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Campaigns\CampaignFixtures;

/*
 * Una campaña no tiene carrito, pedido ni cita (0.84.0, M7): antes ofrecía el recordatorio de carrito, la revisión decía «Todo listo
 * para enviar» y Meta no aceptaba el mensaje de nadie.
 */

uses(CampaignFixtures::class);

beforeEach(function () {
    $this->campaignWorkspace();
    /** Una plantilla de verdad de la biblioteca, en Plantillas y (la de WhatsApp) aprobada por Meta. */
    $this->real = function (string $key): string {
        $id = $this->template(str_starts_with($key, 'wa_') ? 'whatsapp' : 'email', $key);
        $this->inWs(fn () => Template::findByPublicId($id)->forceFill(array_diff_key(TemplateLibrary::attributes($key), ['status' => 1]))->save());

        return $id;
    };
    $this->review = fn ($campaign) => $this->actingAs($this->owner)->postJson($this->api('/'.$campaign->publicId().'/review'))->assertOk()->json('compliance.message_issues');
});

it('no aprueba un mensaje que muestra datos que una campaña no tiene, y dice cuáles', function (string $key, string $channel, string $data) {
    $campaign = $this->readyCampaign([$this->segmentOf('Todos', [$this->contact('Ana')])], ['template_id' => ($this->real)($key)], $channel);
    $issues = ($this->review)($campaign);

    expect($issues[0]['code'])->toBe('data_missing')->and($issues[0]['message'])->toContain("necesita {$data}")->toContain('una campaña no lo tiene');
    $this->actingAs($this->owner)->postJson($this->api('/'.$campaign->publicId().'/schedule'))->assertUnprocessable()->assertJsonValidationErrors('template_id');
})->with([
    'carrito por WhatsApp' => ['wa_abandoned_cart_1', 'whatsapp', 'un carrito'],
    'carrito por correo' => ['abandoned_cart_1', 'email', 'un carrito'],
    'pago pendiente' => ['payment_pending_transfer', 'email', 'un pedido que espera el pago'],
    'cita' => ['wa_appointment_confirm', 'whatsapp', 'una cita'],
]);

it('un mensaje con cupón pide encender el cupón de la campaña', function () {
    $campaign = $this->readyCampaign([$this->segmentOf('Todos', [$this->contact('Ana')])], ['template_id' => ($this->real)('winback_2')], 'email');
    $issues = ($this->review)($campaign);
    expect($issues)->toHaveCount(1)->and($issues[0]['message'])->toContain('Dar un cupón único a cada persona');

    $this->connectedSite($this->ws);
    $this->actingAs($this->owner)->patchJson($this->api('/'.$campaign->publicId()), ['coupon' => ['kind' => 'percent', 'amount' => 10, 'expires_in_days' => 7]])->assertOk();
    expect(($this->review)($campaign))->toBe([]);
});

it('la lista de plantillas dice cuáles son solo para automatizaciones y cuáles sirven aquí', function () {
    foreach (['wa_abandoned_cart_1', 'wa_replenishment', 'wa_welcome'] as $key) {
        if (TemplateLibrary::entry($key) !== null) {
            ($this->real)($key);
        }
    }
    $this->template('whatsapp', 'Mi oferta');
    $own = $this->template('sms', 'Con respaldo');
    DB::table('templates')->where('id', substr($own, 4))->update(['body_text' => 'Tu carrito de {{ carrito.subtotal | default: "siempre" }}. Responde BAJA para salir']);

    $rows = collect($this->actingAs($this->owner)->getJson("/api/w/{$this->ws->publicId()}/templates")->assertOk()->json('data'))->keyBy('name');
    expect($rows['Mi oferta'])->toMatchArray(['about' => [], 'needs' => [], 'automation_only' => false])
        ->and($rows['Con respaldo'])->toMatchArray(['about' => ['carrito'], 'needs' => [], 'automation_only' => false])
        ->and($rows->firstWhere('library_key', 'wa_abandoned_cart_1'))->toMatchArray(['about' => ['carrito'], 'needs' => ['carrito'], 'automation_only' => true])
        ->and($rows->firstWhere('library_key', 'wa_replenishment'))->toMatchArray(['about' => ['producto'], 'needs' => [], 'automation_only' => true]);
});
