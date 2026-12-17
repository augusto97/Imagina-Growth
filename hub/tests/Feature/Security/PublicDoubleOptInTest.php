<?php

use App\Domain\Consent\Models\ContactConsent;
use App\Domain\Contacts\Actions\CaptureContact;
use App\Domain\Contacts\Data\CaptureInput;
use App\Domain\Onsite\Support\OptInToken;
use App\Support\Tenancy\CurrentWorkspace;

/*
 * 0.67.0, auditoría B11 y B22: el enlace del doble opt-in no confirma con solo abrirlo (los escáneres de enlaces de los
 * correos corporativos lo abren solos y «suscribían» a cualquiera); confirma el botón, por POST, y los dos tienen tope
 * por red.
 */

beforeEach(function () {
    $this->useIngestInfrastructure();
    $this->ws = $this->workspaceFor($this->userWith2fa());
    [$this->site] = $this->connectedSite($this->ws);
    $this->in = fn (callable $fn) => app(CurrentWorkspace::class)->run($this->ws->fresh(), $fn);
    $this->contact = ($this->in)(fn () => app(CaptureContact::class)->handle($this->ws->fresh(), $this->site, new CaptureInput(
        source: 'widget:prueba', email: 'eva@ejemplo.com', consents: ['email' => true], doubleOptInEmail: true, country: 'CO',
    ))->contact);
    $this->path = '/p/'.$this->site->public_key.'/confirmar/'.OptInToken::make($this->ws->id, $this->contact->id, 'prueba');
    $this->status = fn () => ($this->in)(fn () => ContactConsent::query()->where('contact_id', $this->contact->id)->where('channel', 'email')->value('status'));
});

it('abrir el enlace no confirma; el botón sí', function () {
    expect(($this->status)())->toBe('pending_double_optin');

    $this->get($this->path)->assertOk()->assertSee('Confirmar mi suscripción')->assertSee('action="'.$this->path.'"', false);
    $this->get($this->path)->assertOk();
    expect(($this->status)())->toBe('pending_double_optin');

    $this->post($this->path)->assertOk()->assertSee('Confirmaste tu suscripción');
    expect(($this->status)())->toBe('granted');
});

it('la confirmación tiene tope por red', function () {
    config(['igr-public.forms.confirm_per_network_per_minute' => 3]);
    for ($i = 0; $i < 3; $i++) {
        $this->get($this->path)->assertOk();
    }
    $this->post($this->path)->assertStatus(429)->assertHeader('Retry-After');
    expect(($this->status)())->toBe('pending_double_optin');
});
