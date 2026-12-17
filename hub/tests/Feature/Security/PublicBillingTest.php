<?php

use App\Domain\Billing\Usage\UsageCalculator;
use App\Domain\Contacts\Models\Contact;
use App\Ingest\IngestStream;
use App\Support\Tenancy\CurrentWorkspace;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/*
 * 0.67.0, auditoría B16: lo que se cobra no cuenta robots evidentes. Un contacto sin correo ni teléfono que solo abrió el
 * chat de la web (o se suscribió a las notificaciones) no es un contacto activo facturable, y los eventos de un user agent
 * de robot no entran a la analítica.
 */

beforeEach(function () {
    $this->useIngestInfrastructure();
    $this->ws = $this->workspaceFor($this->userWith2fa());
    [$this->site] = $this->connectedSite($this->ws);
});

function pubBillingContact($test, array $attrs, array $channels = []): Contact
{
    $contact = app(CurrentWorkspace::class)->run($test->ws, fn () => Contact::query()->create(['workspace_id' => $test->ws->id, 'last_seen_at' => now()] + $attrs));
    foreach ($channels as $channel) {
        DB::table('messages')->insert(['id' => strtoupper((string) Str::ulid()), 'workspace_id' => $test->ws->id, 'contact_id' => $contact->id,
            'channel' => $channel, 'direction' => 'in', 'kind' => 'service', 'source_type' => 'inbound', 'status' => 'received',
            'created_at' => now(), 'updated_at' => now()]);
    }

    return $contact;
}

it('un visitante del chat de la web sin correo ni teléfono no cuenta como contacto activo', function () {
    for ($i = 0; $i < 5; $i++) {
        pubBillingContact($this, [], ['web']);           // robots del chat de la web
    }
    pubBillingContact($this, [], ['push']);               // suscrito a las notificaciones
    pubBillingContact($this, ['phone_bidx' => str_repeat('1', 64)], ['web']); // dejó su WhatsApp en el chat
    pubBillingContact($this, ['email_bidx' => str_repeat('2', 64)]);          // con correo, visto este mes
    pubBillingContact($this, [], ['instagram']);          // escribió por Instagram

    expect(app(UsageCalculator::class)->compute($this->ws, UsageCalculator::currentPeriod($this->ws))['contacts'])->toBe(3);
});

it('los eventos de un user agent de robot no entran al stream', function () {
    $stream = app(IngestStream::class);
    $key = $stream->browserKey($stream->shardFor((int) $this->ws->ch_id));
    $send = fn (string $ua) => $this->call('POST', '/v1/b', [], [], [], ['CONTENT_TYPE' => 'text/plain', 'HTTP_ORIGIN' => 'https://tienda.co', 'HTTP_USER_AGENT' => $ua],
        (string) json_encode(['k' => $this->site->public_key, 'events' => [$this->envelope($this->site, 'page.viewed', ['page_type' => 'home'],
            ['schema_version' => 2, 'source' => ['type' => 'browser', 'sdk' => 'tracker/0.1.0'], 'identity' => ['anonymous_id' => 'aid-visita-0001']])]]));
    $len = fn () => (int) $stream->connection()->command('xlen', [$key]);

    $send('curl/8.4.0')->assertStatus(202)->assertJsonPath('accepted', 1); // la misma respuesta
    $send('Mozilla/5.0 (X11; Linux x86_64) AppleWebKit/537.36 (KHTML, like Gecko) HeadlessChrome/120.0 Safari/537.36')->assertStatus(202);
    expect($len())->toBe(0);

    $send('Mozilla/5.0 (Linux; Android 14) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/120.0 Mobile Safari/537.36')->assertStatus(202);
    expect($len())->toBe(1);
});
