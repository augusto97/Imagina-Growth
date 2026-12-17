<?php

use App\Ingest\IngestStream;
use App\Support\Net\ClientIp;
use App\Support\Tenancy\RedisKey;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Testing\TestResponse;

/*
 * 0.67.0, auditoría B4, B5, B19 y F1: la ingesta del navegador tiene su propio stream y sus topes. Inundar /v1/b no saca
 * eventos firmados del stream ni los atrasa sin límite; los topes cuentan por red (IPv6 por su /64) desde antes de buscar
 * el sitio; el user agent en tránsito se acota y el dedupe de lo del navegador dura horas, no días.
 */

beforeEach(function () {
    $this->useIngestInfrastructure();
    $this->ws = $this->workspaceFor($this->userWith2fa());
    [$this->site, $this->secret] = $this->connectedSite($this->ws);
    $this->stream = app(IngestStream::class);
    $this->shard = $this->stream->shardFor((int) $this->ws->ch_id);
});

function pubIngestBrowser($test, array $server = [], ?string $key = null, int $events = 1): TestResponse
{
    $list = [];
    for ($i = 0; $i < $events; $i++) {
        $list[] = $test->envelope($test->site, 'page.viewed', ['page_type' => 'home'], ['schema_version' => 2, 'source' => ['type' => 'browser', 'sdk' => 'tracker/0.1.0'], 'identity' => ['anonymous_id' => 'aid-visita-0001']]);
    }

    return $test->call('POST', '/v1/b', [], [], [], $server + ['CONTENT_TYPE' => 'text/plain', 'HTTP_ORIGIN' => 'https://tienda.co', 'REMOTE_ADDR' => '181.50.3.3', 'HTTP_USER_AGENT' => 'Mozilla/5.0'],
        (string) json_encode(['k' => $key ?? $test->site->public_key, 'events' => $list]));
}

function pubIngestLen(string $key): int
{
    return (int) app(IngestStream::class)->connection()->command('xlen', [$key]);
}

it('los eventos del navegador van a su stream y el MAXLEN no saca los firmados', function () {
    config(['igr.ingest.stream_maxlen' => 10]);
    $this->postSigned($this->site, $this->secret, [$this->envelope($this->site, 'catalog.product_deleted', ['product_id' => '88'])])->assertStatus(202);
    for ($i = 0; $i < 4; $i++) {
        pubIngestBrowser($this, [], null, 10)->assertStatus(202);
    }

    expect(pubIngestLen($this->stream->key($this->shard)))->toBe(1)
        ->and(pubIngestLen($this->stream->browserKey($this->shard)))->toBeGreaterThan(0);

    $this->runWorker();
    expect(DB::table('ingest_rejections')->count())->toBe(0);
});

it('con el stream atrasado /v1/s responde 503 y /v1/b 429, sin escribir nada', function () {
    config(['igr-public.ingest.server_backlog' => 3, 'igr-public.ingest.browser_backlog' => 3]);
    $redis = $this->stream->connection();
    for ($i = 0; $i < 3; $i++) {
        $redis->command('xadd', [$this->stream->key($this->shard), '*', ['e' => 'x']]);
        $redis->command('xadd', [$this->stream->browserKey($this->shard), '*', ['e' => 'x']]);
    }

    $this->postSigned($this->site, $this->secret, [$this->envelope($this->site, 'catalog.product_deleted', ['product_id' => '88'])])
        ->assertStatus(503)->assertHeader('Retry-After', '60')->assertJsonPath('error', 'busy');
    pubIngestBrowser($this)->assertStatus(429)->assertHeader('Retry-After')->assertJsonPath('error', 'rate_limited');

    expect(pubIngestLen($this->stream->key($this->shard)))->toBe(3)
        ->and(pubIngestLen($this->stream->browserKey($this->shard)))->toBe(3);
});

it('las claves inventadas cuentan en el tope por red y no consultan la base cada vez', function () {
    config(['igr-public.ingest.per_network_per_minute' => 5]);
    $fake = 'pk_'.str_repeat('a', 32);
    DB::enableQueryLog();
    for ($i = 0; $i < 5; $i++) {
        pubIngestBrowser($this, [], $fake)->assertStatus(401);
    }
    $lookups = collect(DB::getQueryLog())->filter(fn (array $q) => str_contains($q['query'], '`public_key`'))->count();
    DB::disableQueryLog();

    expect($lookups)->toBe(1);
    // La sexta, ya con la clave buena, desde la misma red: 429 con Retry-After.
    pubIngestBrowser($this)->assertStatus(429)->assertHeader('Retry-After');
});

it('una IPv6 cuenta por su /64: rotar la dirección no esquiva el tope', function () {
    config(['igr-public.ingest.per_network_per_minute' => 3]);
    foreach (['2001:db8:1:2::1', '2001:db8:1:2::2', '2001:db8:1:2:ffff::9'] as $ip) {
        pubIngestBrowser($this, ['REMOTE_ADDR' => $ip])->assertStatus(202);
    }
    pubIngestBrowser($this, ['REMOTE_ADDR' => '2001:db8:1:2:abcd::1'])->assertStatus(429);
    pubIngestBrowser($this, ['REMOTE_ADDR' => '2001:db8:1:3::1'])->assertStatus(202);

    expect(RateLimiter::attempts('igr-b-net:'.ClientIp::key('2001:db8:1:2::77')))->toBe(3);
});

it('acota el user agent en tránsito y el dedupe del navegador dura horas (F1)', function () {
    $response = pubIngestBrowser($this, ['HTTP_USER_AGENT' => 'Mozilla/5.0 '.str_repeat('x', 5000)])->assertStatus(202);
    $entries = (array) $this->stream->connection()->command('xrange', [$this->stream->browserKey($this->shard), '-', '+']);
    expect(mb_strlen((string) array_values($entries)[0]['ua']))->toBe(512);

    $eventId = json_decode((string) array_values($entries)[0]['e'], true)['event_id'];
    $this->postSigned($this->site, $this->secret, [$server = $this->envelope($this->site, 'catalog.product_deleted', ['product_id' => '88'])])->assertStatus(202);
    $this->runWorker();

    $redis = $this->stream->connection();
    $browserTtl = (int) $redis->command('ttl', [RedisKey::for($this->ws->id, 'evt:'.$eventId)]);
    $serverTtl = (int) $redis->command('ttl', [RedisKey::for($this->ws->id, 'evt:'.$server['event_id'])]);
    expect($browserTtl)->toBeGreaterThan(0)->toBeLessThanOrEqual(6 * 3600)
        ->and($serverTtl)->toBeGreaterThan(3 * 86400);
});
