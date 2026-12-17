<?php

use App\Analytics\Ch;
use Illuminate\Support\Facades\DB;

/*
 * 0.67.0, F15/B20: /health y /health/ready en público tienen tope por IP y reutilizan la respuesta unos segundos, así
 * una lluvia de consultas ya no toca MariaDB, ClickHouse y Redis cada vez. Desde la máquina (el actualizador) y con el
 * token, sin tope y medido en el momento.
 */

function infraHealthPublic(string $ip): array
{
    return ['REMOTE_ADDR' => '10.0.0.5', 'HTTP_X_FORWARDED_FOR' => $ip, 'HTTP_ACCEPT' => 'application/json'];
}

beforeEach(function () {
    config(['trustedproxy.proxies' => ['10.0.0.5']]);
});

it('en público, pasado el tope por IP responde 429 con Retry-After y el mensaje en español', function () {
    config(['igr.health.public_per_minute' => 3]);
    foreach (range(1, 3) as $_) {
        $this->call('GET', '/health/ready', [], [], [], infraHealthPublic('190.85.12.34'))->assertOk();
    }
    $res = $this->call('GET', '/health/ready', [], [], [], infraHealthPublic('190.85.12.34'))->assertStatus(429);
    expect($res->headers->get('Retry-After'))->not->toBeNull()
        ->and($res->json('message'))->toBe('Demasiadas consultas. Espera un momento y vuelve a intentarlo.');
    // /health comparte el mismo tope.
    $this->call('GET', '/health', [], [], [], infraHealthPublic('190.85.12.34'))->assertStatus(429);

    // Otra IP no paga por la primera.
    $this->call('GET', '/health/ready', [], [], [], infraHealthPublic('181.50.7.8'))->assertOk();
});

it('desde la máquina y con el token nunca hay tope (el actualizador y Better Stack)', function () {
    config(['igr.health.public_per_minute' => 1, 'igr.health.token' => 'token-de-monitoreo-123']);
    foreach (range(1, 5) as $_) {
        $this->getJson('/health/ready')->assertOk()->assertJsonStructure(['version', 'checks']);
        $this->call('GET', '/health/ready', [], [], [], infraHealthPublic('190.85.12.34') + ['HTTP_X_IGR_HEALTH_TOKEN' => 'token-de-monitoreo-123'])
            ->assertOk()->assertJsonStructure(['version', 'checks']);
    }
});

it('en público reutiliza la respuesta unos segundos y no vuelve a consultar la base', function () {
    $this->useIngestInfrastructure();
    $this->call('GET', '/health/ready', [], [], [], infraHealthPublic('190.85.12.34'))->assertOk()->assertExactJson(['status' => 'ok']);
    $this->call('GET', '/health', [], [], [], infraHealthPublic('190.85.12.34'))->assertOk()->assertExactJson(['status' => 'ok']);

    DB::flushQueryLog();
    DB::enableQueryLog();
    // ClickHouse cae: el público sigue viendo la respuesta guardada, sin tocar MariaDB.
    config(['igr.clickhouse.url' => 'http://127.0.0.1:1']);
    app()->forgetInstance(Ch::class);
    $this->call('GET', '/health/ready', [], [], [], infraHealthPublic('181.50.7.8'))->assertOk()->assertExactJson(['status' => 'ok']);
    $this->call('GET', '/health', [], [], [], infraHealthPublic('181.50.7.8'))->assertOk();
    expect(collect(DB::getQueryLog())->filter(fn (array $q): bool => str_contains((string) $q['query'], 'SELECT 1'))->count())->toBe(0);

    // El actualizador siempre mide en el momento.
    $this->getJson('/health/ready')->assertStatus(503)->assertJsonPath('checks.clickhouse', false);

    // Pasados los segundos, el público ve el cambio.
    $this->travel(6)->seconds();
    $this->call('GET', '/health/ready', [], [], [], infraHealthPublic('181.50.7.8'))->assertStatus(503)->assertExactJson(['status' => 'degraded']);
});
