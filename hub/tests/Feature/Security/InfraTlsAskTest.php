<?php

use App\Domain\Agency\Domains\CustomDomains;
use App\Domain\Agency\Models\CustomDomain;
use App\Support\Net\TlsAsk;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/*
 * 0.67.0 (auditoría F4 y F25): el «ask» de Caddy recibe cada nombre nuevo del TLS; tiene que ser barato, recordar los
 * «no» sin que un atacante llene la caché con sus claves y nunca recordar los «sí». Y una cuenta no agrega dominios
 * propios sin tope (cada uno gasta los límites de Let's Encrypt del servidor).
 */

$internal = ['REMOTE_ADDR' => '127.0.0.1'];

it('recuerda los «no» un minuto: el mismo nombre al azar no vuelve a la base', function () use ($internal) {
    $this->call('GET', '/internal/caddy/ask?domain=r4nd0m.atacante.co', [], [], [], $internal)->assertNotFound();

    DB::flushQueryLog();
    DB::enableQueryLog();
    $this->call('GET', '/internal/caddy/ask?domain=r4nd0m.atacante.co', [], [], [], $internal)->assertNotFound();
    $queries = collect(DB::getQueryLog())->pluck('query')->filter(fn (string $q) => str_contains($q, 'tracking_domain') || str_contains($q, 'custom_domains'));
    DB::disableQueryLog();

    expect($queries)->toBeEmpty();
});

it('los «sí» no se recuerdan y un dominio verificado no espera a que venza el «no»', function () use ($internal) {
    $ws = $this->workspaceFor($this->userWith2fa());
    $this->call('GET', '/internal/caddy/ask?domain=panel.agencia.co', [], [], [], $internal)->assertNotFound();

    $domain = CustomDomain::query()->create(['account_id' => $ws->account_id, 'host' => 'panel.agencia.co', 'purpose' => 'panel', 'status' => 'verified', 'verification_token' => Str::random(32)]);
    // Sin olvidar el «no», sigue en 404 un rato (por eso CustomDomains::verify lo olvida).
    $this->call('GET', '/internal/caddy/ask?domain=panel.agencia.co', [], [], [], $internal)->assertNotFound();
    TlsAsk::forget('panel.agencia.co');
    $this->call('GET', '/internal/caddy/ask?domain=panel.agencia.co', [], [], [], $internal)->assertOk();

    $domain->delete();
    $this->call('GET', '/internal/caddy/ask?domain=panel.agencia.co', [], [], [], $internal)->assertNotFound();
});

it('con nombres al azar sin fin solo guarda unos pocos «no» por minuto', function () {
    config(['igr.tls_ask.miss_cache_per_minute' => 2]);
    foreach (['a1.atacante.co', 'a2.atacante.co', 'a3.atacante.co'] as $host) {
        expect(TlsAsk::allows($host))->toBeFalse();
    }

    $cached = fn (string $host) => cache()->has('igr:tls-ask:miss:'.hash('sha256', $host));
    expect($cached('a1.atacante.co'))->toBeTrue()
        ->and($cached('a2.atacante.co'))->toBeTrue()
        ->and($cached('a3.atacante.co'))->toBeFalse()
        ->and(TlsAsk::allows('no es un dominio'))->toBeFalse();
});

it('una cuenta tiene un tope de dominios propios', function () {
    config(['igr.custom_domains.max_per_account' => 2]);
    $a = $this->workspaceFor($this->userWith2fa());
    $b = $this->workspaceFor($this->userWith2fa(), 'Otra tienda');
    $domains = app(CustomDomains::class);

    $domains->add((string) $a->account_id, null, 'uno.agencia.co', 'panel');
    $domains->add((string) $a->account_id, null, 'dos.agencia.co', 'links');

    expect(fn () => $domains->add((string) $a->account_id, null, 'tres.agencia.co', 'booking'))->toThrow(ValidationException::class)
        ->and(CustomDomain::query()->where('host', 'tres.agencia.co')->exists())->toBeFalse();
    // Otra cuenta tiene su propio tope.
    expect($domains->add((string) $b->account_id, null, 'tres.agencia.co', 'booking')->host)->toBe('tres.agencia.co');
});
