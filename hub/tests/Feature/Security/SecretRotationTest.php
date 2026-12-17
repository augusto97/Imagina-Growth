<?php

use App\Domain\Sites\Actions\RotateSiteSecret;
use App\Domain\Sites\Models\Site;
use App\Domain\Sites\Support\RotationInProgress;
use App\Domain\Sites\Support\SecretBox;
use App\Domain\Sites\Support\SiteCommandRejected;
use App\Support\Tenancy\CurrentWorkspace;
use Illuminate\Http\Client\Request as ClientRequest;
use Illuminate\Support\Facades\Http;

/*
 * 0.67.0, auditoría de seguridad G3 (api-connector.md §6): el secreto nuevo de `secret.rotate` va cifrado con el que
 * firma al plugin 0.1.23, no se encadenan dos rotaciones y una rotación sin respuesta del sitio no deja al hub fuera.
 */

beforeEach(function () {
    $this->owner = $this->userWith2fa();
    $this->ws = $this->workspaceFor($this->owner);
    [$this->site, $this->secret] = $this->connectedSite($this->ws);
    $this->site->forceFill(['plugin_version' => '0.1.23'])->save();
    $this->rotate = fn (): Site => app(CurrentWorkspace::class)->run($this->ws, fn () => app(RotateSiteSecret::class)->handle($this->site->refresh()));
    /** @return array<string, mixed> los argumentos del último comando enviado */
    $this->lastArgs = fn (): array => json_decode(Http::recorded()->last()[0]->body(), true)['args'];
});

it('al plugin 0.1.23 el secreto nuevo viaja cifrado con el que firma, nunca en claro', function () {
    Http::fake(['tienda.co/*' => Http::response(['ok' => true, 'data' => ['rotated' => true]])]);

    $site = ($this->rotate)();

    /** @var ClientRequest $request */
    $request = Http::recorded()->last()[0];
    $args = ($this->lastArgs)();
    expect($args)->toHaveKey('secret_box')->not->toHaveKey('secret')
        ->and(SecretBox::open($args['secret_box'], $this->secret))->toBe($site->secret)
        ->and($request->body())->not->toContain($site->secret)
        ->and($site->previous_secret)->toBe($this->secret)
        ->and($site->pending_secret)->toBeNull()
        ->and($site->verificationSecrets())->toBe([$site->secret, $this->secret]);
});

it('a un plugin anterior le manda el secreto como siempre', function () {
    Http::fake(['tienda.co/*' => Http::response(['ok' => true, 'data' => ['rotated' => true]])]);
    $this->site->forceFill(['plugin_version' => '0.1.22'])->save();

    $site = ($this->rotate)();

    expect(($this->lastArgs)())->toBe(['secret' => $site->secret]);
});

it('no encadena otra rotación mientras la anterior está en curso', function () {
    Http::fake(['tienda.co/*' => Http::response(['ok' => true, 'data' => ['rotated' => true]])]);
    $site = ($this->rotate)();
    $sent = count(Http::recorded());

    expect(fn () => ($this->rotate)())->toThrow(RotationInProgress::class);
    expect(Http::recorded())->toHaveCount($sent)
        ->and($site->refresh()->previous_secret)->toBe($this->secret);

    // Por el panel: 409 con el mensaje, sin tocar el sitio.
    $this->actingAs($this->owner)->postJson("/api/w/{$this->ws->publicId()}/sites/{$site->publicId()}/rotate-secret")
        ->assertStatus(409)->assertJsonPath('message', fn (string $m) => str_contains($m, '24 horas'));

    // Pasadas las 24 h se puede volver a rotar.
    $current = $site->secret;
    $site->forceFill(['previous_secret_expires_at' => now()->subMinute()])->save();
    expect(($this->rotate)()->previous_secret)->toBe($current);
});

it('si el sitio no contestó, acepta también el secreto nuevo y el reintento manda el mismo', function () {
    Http::fakeSequence('tienda.co/*')
        ->pushFailedConnection('cURL error 28: timeout')
        ->push(['ok' => true, 'data' => ['rotated' => true]]);

    expect(fn () => ($this->rotate)())->toThrow(RuntimeException::class);
    $site = $this->site->refresh();
    $pending = $site->pending_secret;
    expect($site->secret)->toBe($this->secret)
        ->and($pending)->not->toBeNull()
        // Si el sitio sí la aplicó, sus lotes ya vienen firmados con la nueva.
        ->and($site->verificationSecrets())->toBe([$this->secret, $pending]);

    $site = ($this->rotate)();
    expect(SecretBox::open(($this->lastArgs)()['secret_box'], $this->secret))->toBe($pending)
        ->and($site->secret)->toBe($pending)
        ->and($site->previous_secret)->toBe($this->secret)
        ->and($site->pending_secret)->toBeNull();
});

it('si el sitio la rechazó se olvida el secreto nuevo; con un 5xx se guarda para reintentar', function () {
    Http::fakeSequence('tienda.co/*')
        ->push(['ok' => false, 'error' => ['code' => 'rotation_in_progress', 'message' => 'en curso']], 409)
        ->push(['ok' => false, 'error' => ['code' => 'internal', 'message' => 'x']], 500);
    expect(fn () => ($this->rotate)())->toThrow(SiteCommandRejected::class);
    expect($this->site->refresh()->pending_secret)->toBeNull()
        ->and($this->site->secret)->toBe($this->secret);

    expect(fn () => ($this->rotate)())->toThrow(SiteCommandRejected::class);
    expect($this->site->refresh()->pending_secret)->not->toBeNull()
        ->and($this->site->secret)->toBe($this->secret);
});

it('si pasaron más de 24 h sin respuesta, el reintento firma con el secreto nuevo', function () {
    $this->site->forceFill(['pending_secret' => $pending = 'sk_'.str_repeat('P', 43), 'pending_secret_at' => now()->subDays(2)])->save();
    Http::fakeSequence('tienda.co/*')
        ->push(['ok' => false, 'error' => ['code' => 'signature', 'message' => 'Firma inválida']], 401)
        ->push(['ok' => true, 'data' => ['rotated' => true]]);

    $site = ($this->rotate)();

    expect(Http::recorded())->toHaveCount(2)
        ->and(SecretBox::open(($this->lastArgs)()['secret_box'], $pending))->toBe($pending)
        ->and($site->secret)->toBe($pending)
        ->and($site->pending_secret)->toBeNull();
});

it('el secreto cifrado coincide con los vectores del plugin', function () {
    $data = json_decode((string) file_get_contents(base_path('tests/fixtures/signature/secret-box.json')), true, 512, JSON_THROW_ON_ERROR);
    expect($data['info'])->toBe(SecretBox::INFO);
    foreach ($data['vectors'] as $vector) {
        expect(SecretBox::seal($vector['secret'], $vector['signing_secret'], (string) hex2bin($vector['nonce_hex'])))->toBe($vector['box'])
            ->and(SecretBox::open($vector['box'], $vector['signing_secret']))->toBe($vector['secret'])
            ->and(SecretBox::open($vector['box'], $vector['signing_secret'].'x'))->toBeNull();
    }
});

it('al desconectar o reconectar se olvida una rotación pendiente', function () {
    $this->site->forceFill(['pending_secret' => 'sk_'.str_repeat('P', 43), 'pending_secret_at' => now()])->save();
    $this->actingAs($this->owner)->postJson("/api/w/{$this->ws->publicId()}/sites/{$this->site->publicId()}/disconnect")->assertOk();
    expect($this->site->refresh()->pending_secret)->toBeNull();
});
