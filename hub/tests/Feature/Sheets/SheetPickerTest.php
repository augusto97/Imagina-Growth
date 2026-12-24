<?php

use App\Domain\Connections\Enums\ConnectionProvider;
use App\Domain\Connections\Models\OAuthConnection;
use App\Domain\Sheets\Support\SheetsConnection;
use App\Domain\Sheets\Support\SheetsPicker;
use App\Support\Tenancy\CurrentWorkspace;
use Illuminate\Support\Facades\Http;

/*
 * «Elegir una de tu Google» (0.90.0, docs/diseno/conexiones-abiertas.md §2.1): la ventana de Google para escoger un archivo. Sin la clave de
 * la plataforma no se ofrece; la ficha que recibe el navegador es la de las hojas, dura lo que dure la ventana y no se guarda.
 */

beforeEach(function () {
    $this->owner = $this->userWith2fa();
    $this->ws = $this->workspaceFor($this->owner);
    $this->api = "/api/w/{$this->ws->publicId()}/sheets";
    config(['igr-connections.google.client_id' => '123456789012-abc.apps.googleusercontent.com', 'igr-connections.google.client_secret' => 'secreto', 'igr-connections.google.picker_key' => 'AIza-de-prueba',
        'igr-connections.google.project_number' => null]);
    $this->connect = fn (array $more = []) => app(CurrentWorkspace::class)->run($this->ws, fn () => OAuthConnection::query()->create($more + ['workspace_id' => $this->ws->id, 'provider' => ConnectionProvider::Google,
        'subject' => SheetsConnection::SUBJECT, 'status' => 'active', 'account_name' => 'tienda@gmail.com', 'scopes' => [SheetsConnection::SCOPE], 'credentials' => ['access_token' => 'ya29.hojas', 'refresh_token' => 'rt'],
        'expires_at' => now()->addHour()]));
    $this->actingAs($this->owner);
});

it('da la ficha de las hojas, la clave y el número del proyecto, sin que nadie la guarde en caché', function () {
    ($this->connect)();
    // La de anuncios del mismo negocio no tiene nada que ver.
    ($this->connect)(['subject' => 'ads', 'credentials' => ['access_token' => 'ya29.anuncios']]);
    $this->getJson($this->api)->assertOk()->assertJsonPath('picker', true);
    $res = $this->postJson("{$this->api}/picker")->assertOk()->assertExactJson(['token' => 'ya29.hojas', 'key' => 'AIza-de-prueba', 'app_id' => '123456789012']);
    expect($res->headers->get('Cache-Control'))->toContain('no-store');

    // El número que se escribió en los ajustes manda sobre el del ID de cliente.
    config(['igr-connections.google.project_number' => '999999999999']);
    $this->postJson("{$this->api}/picker")->assertJsonPath('app_id', '999999999999');
});

it('sin la clave o sin saber el proyecto no se ofrece, y al negocio no se le habla de eso', function () {
    ($this->connect)();
    config(['igr-connections.google.picker_key' => '']);
    $this->getJson($this->api)->assertOk()->assertJsonPath('picker', false)->assertJsonPath('connected', true);
    $this->postJson("{$this->api}/picker")->assertNotFound();

    config(['igr-connections.google.picker_key' => 'AIza-de-prueba', 'igr-connections.google.client_id' => 'otro-cliente.apps.googleusercontent.com']);
    expect(SheetsPicker::ready())->toBeFalse();
});

it('en el dominio propio de una agencia no se ofrece: la clave solo sirve en las direcciones que puso la plataforma', function () {
    ($this->connect)();
    config(['app.url' => 'https://growth.imagina.cloud']);
    $this->getJson("https://panel.agencia.com{$this->api}")->assertOk()->assertJsonPath('picker', false)->assertJsonPath('connected', true);
    $this->postJson("https://panel.agencia.com{$this->api}/picker")->assertNotFound();
    $this->getJson("https://growth.imagina.cloud{$this->api}")->assertOk()->assertJsonPath('picker', true);
    $this->withoutVite();
    expect($this->get('https://panel.agencia.com/login')->headers->get('Content-Security-Policy'))->not->toContain('apis.google.com')
        ->and($this->get('https://growth.imagina.cloud/login')->headers->get('Content-Security-Policy'))->toContain('https://apis.google.com');
});

it('renueva la ficha vencida y, si Google ya no da permiso, pide volver a conectar', function () {
    $this->postJson("{$this->api}/picker")->assertUnprocessable()->assertJsonPath('reason', 'auth');

    ($this->connect)(['expires_at' => now()->subMinute()]);
    Http::fake(['oauth2.googleapis.com/token' => Http::sequence()->push(['access_token' => 'ya29.nueva', 'expires_in' => 3599])->push(['error' => 'invalid_grant'], 400)]);
    $this->postJson("{$this->api}/picker")->assertOk()->assertJsonPath('token', 'ya29.nueva');
    OAuthConnection::withoutWorkspaceScope()->where('subject', SheetsConnection::SUBJECT)->update(['expires_at' => now()->subMinute()]);
    $this->postJson("{$this->api}/picker")->assertUnprocessable()->assertJsonPath('reason', 'auth');
});
