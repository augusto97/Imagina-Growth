<?php

use App\Domain\Capture\Models\LandingSubmission;
use App\Domain\Messaging\Testing\FakeMessageDispatcher;
use App\Domain\Services\Leads\Jobs\QualifyLeadWithAi;
use App\Domain\Services\Leads\Jobs\RescoreLeadHistory;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Queue;

require_once __DIR__.'/../Capture/CaptureFixtures.php';

/*
 * 0.67.0, auditoría B14: el tope por página de una página de captura cuenta solo los envíos que pasaron la trampa y el
 * token. Antes cualquier POST vacío lo gastaba y una sola red cerraba el formulario para todos durante una hora.
 */

beforeEach(function () {
    $this->useIngestInfrastructure();
    Queue::fake([QualifyLeadWithAi::class, RescoreLeadHistory::class]);
    $this->travelTo(CarbonImmutable::parse('2026-11-30 10:00', 'America/Bogota'));
    $this->owner = $this->userWith2fa();
    $this->ws = $this->workspaceFor($this->owner, 'Clínica Sonrisa');
    $this->ws->forceFill(['country' => 'CO', 'timezone' => 'America/Bogota', 'privacy_policy_url' => 'https://sonrisa.co/privacidad'])->save();
    $this->api = "/api/w/{$this->ws->publicId()}";
    FakeMessageDispatcher::install();
});

it('los POST vacíos o con la trampa llena no cierran la página para las personas', function () {
    config(['igr-capture.limits.submits_per_hour_per_page' => 3, 'igr-capture.limits.submits_per_minute' => 1000]);
    $page = capturePublishedPage($this);

    for ($i = 0; $i < 10; $i++) {
        $this->post('/p/'.$page->slug, [])->assertStatus(422); // sin token
        $this->post('/p/'.$page->slug, ['website' => 'http://spam.example', 'f' => ['name' => 'x']])->assertStatus(303); // trampa
    }

    captureSubmit($this, $page, ['f' => ['name' => 'Ana', 'phone' => '3001234567']])
        ->assertStatus(303)->assertRedirect('http://localhost/p/'.$page->slug.'/gracias');
    expect(captureIn($this->ws, fn () => LandingSubmission::query()->count()))->toBe(1);
});

it('una sola red no gasta todo el tope de la página', function () {
    config(['igr-capture.limits.submits_per_hour_per_page' => 5, 'igr-capture.limits.submits_per_minute' => 1000,
        'igr-public.forms.landing_per_network_per_hour' => 2]);
    $page = capturePublishedPage($this);
    $form = fn (int $i) => ['f' => ['name' => 'Persona '.$i, 'phone' => '30012345'.str_pad((string) $i, 2, '0', STR_PAD_LEFT)]];

    captureSubmit($this, $page, $form(1))->assertStatus(303);
    captureSubmit($this, $page, $form(2))->assertStatus(303);
    captureSubmit($this, $page, $form(3))->assertStatus(429)->assertHeader('Retry-After')->assertSee('Recibimos muchos envíos seguidos');

    // Otra red sigue pudiendo enviar.
    $this->serverVariables = ['REMOTE_ADDR' => '181.50.9.9'];
    captureSubmit($this, $page, $form(4))->assertStatus(303);
    expect(captureIn($this->ws, fn () => LandingSubmission::query()->count()))->toBe(3);
});
