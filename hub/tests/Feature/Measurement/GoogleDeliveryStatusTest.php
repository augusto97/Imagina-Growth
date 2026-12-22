<?php

use App\Analytics\Ch;
use App\Domain\Measurement\Enums\Platform;
use App\Domain\Measurement\Jobs\CheckGoogleDelivery;
use App\Domain\Measurement\Jobs\DeliverConversion;
use App\Domain\Measurement\Models\AdDestination;
use App\Support\Tenancy\CurrentWorkspace;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Tests\Support\MeasurementFixtures;

/*
 * Google Ads (0.80.0): «Entregada» quiere decir que Google la aceptó. Primero la recibe y da un número de solicitud; con
 * él se le pregunta después (requestStatus:retrieve de la Data Manager API) si la contó o por qué no.
 */

uses(MeasurementFixtures::class);

beforeEach(function () {
    $this->useIngestInfrastructure();
    $this->ws = $this->workspaceFor($this->owner = $this->userWith2fa());
    $this->google = $this->destination($this->ws, Platform::Google);
    $this->answer = ['requestStatus' => 'PROCESSING'];
    Http::fake([
        'oauth2.googleapis.com/*' => Http::response(['access_token' => 'ya29.x', 'expires_in' => 3600]),
        'datamanager.googleapis.com/v1/events:ingest' => Http::response(['requestId' => 'req-123']),
        'datamanager.googleapis.com/v1/requestStatus:retrieve*' => fn () => is_int($this->answer)
            ? Http::response(['error' => ['code' => $this->answer, 'status' => $this->answer === 403 ? 'PERMISSION_DENIED' : 'UNAVAILABLE', 'message' => 'x']], $this->answer)
            : Http::response(['requestStatusPerDestination' => [$this->answer]]),
    ]);
    Queue::fake();
});

function gdsRun(object $test, object $job): void
{
    app(CurrentWorkspace::class)->run($test->ws, fn () => app()->call([$job, 'handle']));
}

/** Envía una compra y devuelve la consulta que quedó en la cola. */
function gdsSend(object $test, array $payload = []): ?CheckGoogleDelivery
{
    gdsRun($test, new DeliverConversion($test->ws->id, $test->google->id, 'google_data_manager',
        $payload + ['events' => [['userData' => ['userIdentifiers' => [['emailAddress' => hash('sha256', 'ana@ejemplo.com')]]]]]],
        ['source_event_id' => 'ev-1', 'source_event' => 'order.paid', 'conversion' => 'purchase', 'contact_id' => 'CONTACT1', 'match_keys' => ['email'], 'first_attempt_at' => time(), 'attempt' => 1]));

    return Queue::pushed(CheckGoogleDelivery::class)->last();
}

function gdsFresh(object $test): AdDestination
{
    return app(CurrentWorkspace::class)->run($test->ws, fn () => $test->google->fresh());
}

/** @return list<array<string, mixed>> la bitácora, con el estado definitivo de cada envío al final */
function gdsLog(object $test): array
{
    return Ch::forWorkspace($test->ws)->select('SELECT status, final, error, error_code FROM conversion_deliveries WHERE workspace_id = {workspace_id:UInt32} ORDER BY delivered_at, final');
}

function gdsPart(object $test): array
{
    $list = $test->actingAs($test->owner)->getJson("/api/w/{$test->ws->publicId()}/measurement/destinations")->assertOk()->json('destinations');

    return collect($list[0]['parts'])->firstWhere('key', 'google_data_manager');
}

it('al enviarla queda «Recibida» y se pregunta a los 30 minutos; «Entregada» es cuando Google dice que la contó', function () {
    $check = gdsSend($this);
    expect($check?->requestId)->toBe('req-123')
        ->and(gdsLog($this))->toHaveCount(1)->and(gdsLog($this)[0])->toMatchArray(['status' => 'processing', 'final' => 0])
        ->and(gdsFresh($this)->last_delivered_at)->toBeNull()
        ->and(gdsPart($this))->toMatchArray(['delivered_at' => null, 'error' => null])
        ->and(gdsPart($this)['sent_at'])->not->toBeNull();
    $delay = (int) round(now()->diffInSeconds($check->delay));
    expect($delay)->toBeGreaterThanOrEqual(1799)->toBeLessThanOrEqual(1920);
    // En la cola no viajan datos de la persona, solo el número de la solicitud y qué era.
    expect(serialize($check))->not->toContain('emailAddress')->not->toContain(hash('sha256', 'ana@ejemplo.com'));

    // Google todavía la procesa: se vuelve a preguntar un poco después, sin escribir nada.
    gdsRun($this, $check);
    $again = Queue::pushed(CheckGoogleDelivery::class)->last();
    expect(Queue::pushed(CheckGoogleDelivery::class))->toHaveCount(2)->and($again->check)->toBe(2)->and(gdsLog($this))->toHaveCount(1);

    $this->answer = ['requestStatus' => 'SUCCESS'];
    gdsRun($this, $again);
    expect(last(gdsLog($this)))->toMatchArray(['status' => 'delivered', 'final' => 1, 'error' => ''])
        ->and(gdsFresh($this)->last_delivered_at)->not->toBeNull()
        ->and(gdsPart($this)['delivered_at'])->not->toBeNull()
        ->and($this->chRows($this->ws, "SELECT count() AS c FROM events WHERE workspace_id = {workspace_id:UInt32} AND event = 'conversion.delivered'")[0]['c'])->toBe(1);
    Http::assertSent(fn (Request $r) => $r->method() === 'GET' && str_contains($r->url(), '/v1/requestStatus:retrieve?requestId=req-123') && $r->hasHeader('Authorization', 'Bearer ya29.x'));
    expect(Queue::pushed(CheckGoogleDelivery::class))->toHaveCount(2);
});

it('si Google la rechaza pasa a «Rechazado por Google» con el motivo, y se queda así hasta que Google acepte otra', function () {
    $check = gdsSend($this);
    $this->answer = ['requestStatus' => 'FAILED', 'errorInfo' => ['errorCounts' => [['recordCount' => '1', 'reason' => 'PROCESSING_ERROR_REASON_DESTINATION_ACCOUNT_ENHANCED_CONVERSIONS_TERMS_NOT_SIGNED']]]];
    gdsRun($this, $check);
    expect(last(gdsLog($this)))->toMatchArray(['status' => 'failed', 'final' => 1])
        ->and(last(gdsLog($this))['error'])->toStartWith('Rechazado por Google:')->toContain('términos')
        ->and(gdsFresh($this)->last_error)->toContain('Rechazado por Google')
        ->and(gdsPart($this)['error'])->toContain('Rechazado por Google');

    // Que reciba la siguiente no quiere decir que ya se arregló.
    $next = gdsSend($this);
    expect(gdsPart($this)['error'])->toContain('Rechazado por Google');
    $this->answer = ['requestStatus' => 'SUCCESS'];
    gdsRun($this, $next);
    expect(gdsPart($this)['error'])->toBeNull()->and(gdsFresh($this)->last_error)->toBeNull();
});

it('no encontrar el clic es «No contada», no una falla; y una repetida ya estaba contada', function (string $reason, string $status, string $text) {
    $check = gdsSend($this);
    $this->answer = ['requestStatus' => 'FAILED', 'errorInfo' => ['errorCounts' => [['recordCount' => '1', 'reason' => "PROCESSING_ERROR_REASON_{$reason}"]]]];
    gdsRun($this, $check);
    expect(last(gdsLog($this)))->toMatchArray(['status' => $status, 'final' => 1])->and(last(gdsLog($this))['error'])->toContain($text)
        ->and(gdsFresh($this)->last_error)->toBeNull();
    // Se puede filtrar en «Envíos» y no cuenta como falla en la calidad de los datos.
    $this->actingAs($this->owner)->getJson("/api/w/{$this->ws->publicId()}/measurement/deliveries?status={$status}")->assertOk()->assertJsonCount(1, 'data');
    $stats = $this->actingAs($this->owner)->getJson("/api/w/{$this->ws->publicId()}/measurement/quality?days=7")->assertOk()->json("destinations.{$this->google->publicId()}");
    expect($stats['failed'])->toBe(0)->and($stats['not_counted'])->toBe($status === 'not_counted' ? 1 : 0)->and($stats['delivered'])->toBe($status === 'delivered' ? 1 : 0);
})->with([
    'sin clic' => ['CLICK_NOT_FOUND', 'not_counted', 'no llegó por un anuncio'],
    'clic vencido' => ['EXPIRED_CLICK', 'not_counted', 'no llegó por un anuncio'],
    'repetida' => ['DUPLICATE_TRANSACTION_ID', 'delivered', 'ya la tenía contada'],
]);

it('si Google no confirma en 24 horas o no deja preguntar, no se dice «Entregada» ni que falló', function () {
    $check = gdsSend($this);
    $this->answer = 503;
    gdsRun($this, $check);
    expect(Queue::pushed(CheckGoogleDelivery::class))->toHaveCount(2)->and(gdsLog($this))->toHaveCount(1);
    $this->travel(24)->hours();
    gdsRun($this, Queue::pushed(CheckGoogleDelivery::class)->last());
    expect(Queue::pushed(CheckGoogleDelivery::class))->toHaveCount(2)
        ->and(last(gdsLog($this)))->toMatchArray(['status' => 'processing', 'final' => 1])
        ->and(last(gdsLog($this))['error'])->toContain('no confirmó')
        ->and(gdsFresh($this)->last_error)->toBeNull()->and(gdsFresh($this)->last_delivered_at)->toBeNull();

    // Sin permiso para preguntar no se insiste.
    $this->answer = 403;
    $pushed = Queue::pushed(CheckGoogleDelivery::class)->count();
    gdsRun($this, gdsSend($this));
    expect(Queue::pushed(CheckGoogleDelivery::class)->count())->toBe($pushed + 1)->and(gdsFresh($this)->last_error)->toBeNull();
});

it('una prueba no se consulta y la respuesta de la cuenta de antes no mancha la nueva', function () {
    expect(gdsSend($this, ['validateOnly' => true]))->toBeNull()->and(gdsLog($this)[0])->toMatchArray(['status' => 'delivered', 'final' => 1]);

    $check = gdsSend($this);
    $this->actingAs($this->owner)->patchJson("/api/w/{$this->ws->publicId()}/measurement/destinations/{$this->google->publicId()}", ['credentials' => ['ads_customer_id' => '555-000-1111', 'conversion_action_purchase' => '900']])->assertOk();
    $this->answer = ['requestStatus' => 'FAILED', 'errorInfo' => ['errorCounts' => [['reason' => 'PROCESSING_ERROR_REASON_INTERNAL_ERROR']]]];
    gdsRun($this, $check);
    expect(last(gdsLog($this)))->toMatchArray(['status' => 'failed'])->and(gdsFresh($this)->last_error)->toBeNull();
});

it('la consulta de otro espacio de trabajo no usa esta cuenta ni escribe en ella', function () {
    $check = gdsSend($this);
    $other = $this->workspaceFor($this->userWith2fa());
    $stolen = new CheckGoogleDelivery($other->id, $this->google->id, 'req-123', $check->account, $check->meta, $check->sentAt);
    $asked = Http::recorded(fn (Request $r) => str_contains($r->url(), 'requestStatus'))->count();
    app(CurrentWorkspace::class)->run($other, fn () => app()->call([$stolen, 'handle']));
    expect(Http::recorded(fn (Request $r) => str_contains($r->url(), 'requestStatus'))->count())->toBe($asked)
        ->and(gdsLog($this))->toHaveCount(1)
        ->and(gdsFresh($this)->last_delivered_at)->toBeNull();
});
