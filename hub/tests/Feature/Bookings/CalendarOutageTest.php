<?php

use App\Domain\Bookings\Google\BusyTimes;
use App\Domain\Bookings\Models\BookingStaff;
use App\Domain\Connections\Models\OAuthConnection;
use App\Domain\Sites\Models\Site;
use App\Domain\Workspaces\Models\Workspace;
use Carbon\CarbonImmutable;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;

require_once __DIR__.'/BookingFixtures.php';

/*
 * Si Google u Outlook no responden (0.84.0, K29): la página pregunta por todos a la vez y espera poco, no insiste en un minuto, no ofrece
 * lo que ya sabía ocupado y, si sigue así, la agenda lo dice.
 */

beforeEach(function () {
    $this->useIngestInfrastructure();
    $this->travelTo(CarbonImmutable::parse('2026-11-30 08:00', 'America/Bogota'));
    config(['igr-bookings.google.client_id' => 'cliente', 'igr-bookings.google.client_secret' => 'secreto', 'igr-connections.microsoft.client_id' => 'cliente', 'igr-connections.microsoft.client_secret' => 'secreto',
        'igr-connections.microsoft.graph_url' => 'https://graph.ms.test/v1.0']);
    $this->owner = $this->userWith2fa();
    $this->ws = $this->workspaceFor($this->owner);
    $this->ws->forceFill(['timezone' => 'America/Bogota', 'country' => 'CO'])->save();
    $this->connectedSite($this->ws);
    $this->ws->refresh();
    $this->service = bookingService($this->ws);
    bookingHours($this->ws);
    [$this->calls, $this->seconds, $this->mode] = [0, [], 'ok'];
    Http::fake(function (Request $r, array $options) {
        if (! str_contains($r->url(), 'freeBusy') && ! str_contains($r->url(), 'calendarView')) {
            return Http::response([]);
        }
        $this->calls++;
        $this->seconds[] = $options['timeout'];
        if ($this->mode === 'caído') {
            throw new ConnectionException('cURL error 28: Operation timed out');
        }
        if ($this->mode === '503') {
            return Http::response('', 503);
        }

        // El martes 1 de diciembre, de 9 a 11: solo queda libre la última hora.
        return str_contains($r->url(), 'freeBusy')
            ? Http::response(['calendars' => ['primary' => ['busy' => [['start' => '2026-12-01T14:00:00Z', 'end' => '2026-12-01T16:00:00Z']]]]])
            : Http::response(['value' => [['start' => ['dateTime' => '2026-12-01T14:00:00.0000000', 'timeZone' => 'UTC'], 'end' => ['dateTime' => '2026-12-01T16:00:00.0000000', 'timeZone' => 'UTC'], 'showAs' => 'busy']]]);
    });
});

/** @return list<BookingStaff> */
function outagePeople(Workspace $ws, int $count, string $provider = 'google'): array
{
    return array_map(function (int $i) use ($ws, $provider) {
        $person = bookingStaff($ws, ['name' => 'Persona '.$i]);
        $calendar = ['access_token' => 'tok-'.$i, 'refresh_token' => 'rt-'.$i, 'expires_at' => now()->addDays(9)->getTimestamp(), 'calendar_id' => 'primary'];
        if ($provider === 'microsoft') {
            $connection = OAuthConnection::withoutWorkspaceScope()->forceCreate(['workspace_id' => $ws->id, 'provider' => 'microsoft', 'subject' => 'staff:'.$person->id, 'external_id' => 'oid-'.$i,
                'status' => OAuthConnection::ACTIVE, 'credentials' => ['access_token' => 'ms-'.$i, 'refresh_token' => 'rt'], 'expires_at' => now()->addDays(9)]);
            $calendar = ['provider' => 'microsoft', 'connection_id' => $connection->id];
        }
        $person->forceFill(['calendar' => $calendar])->save();

        return $person;
    }, range(1, $count));
}

/** @return list<string> las horas del martes que ofrece la página */
function outageHours($test): array
{
    $site = Site::withoutWorkspaceScope()->where('workspace_id', $test->ws->id)->firstOrFail();
    $test->calls = 0;
    $html = (string) $test->get('/p/'.$site->public_key.'/reservar/'.$test->service->slug.'?dia=2026-12-01')->assertOk()->getContent();
    preg_match_all('/hora=(2026-12-01T\d\d)/', html_entity_decode($html), $hours);

    return array_values(array_unique($hours[1]));
}

it('pregunta por todas las personas, espera 3 segundos y no insiste en un minuto', function () {
    outagePeople($this->ws, 5);
    $this->mode = 'caído';
    expect(outageHours($this))->toHaveCount(3)->and($this->calls)->toBe(5)
        ->and(array_unique($this->seconds))->toBe([BusyTimes::SECONDS]);
    // Las visitas siguientes no esperan otra vez a un calendario que no contesta.
    outageHours($this);
    expect($this->calls)->toBe(0);
    $this->travel(61)->seconds();
    outageHours($this);
    expect($this->calls)->toBe(5);
});

it('si el calendario deja de responder, no ofrece lo que ya sabía ocupado', function (string $provider, string $mode) {
    outagePeople($this->ws, 1, $provider);
    expect(outageHours($this))->toBe(['2026-12-01T16'])->and($this->calls)->toBe(1);
    $this->travel(6)->minutes(); // la respuesta guardada ya no está al día
    $this->mode = $mode;
    expect(outageHours($this))->toBe(['2026-12-01T16'])->and($this->calls)->toBe(1);
})->with([['google', 'caído'], ['google', '503'], ['microsoft', 'caído'], ['microsoft', '503']]);

it('al elegir la hora también cuenta lo último que se supo, aunque se pregunte por otras fechas', function () {
    [$person] = outagePeople($this->ws, 1);
    outageHours($this); // pregunta por el mes
    $this->travel(6)->minutes();
    $this->mode = 'caído';
    $busy = bookingIn($this->ws, fn () => app(BusyTimes::class)->forStaff($person, CarbonImmutable::parse('2026-12-01T05:00:00Z'), CarbonImmutable::parse('2026-12-02T05:00:00Z')));
    expect(array_map(fn ($b) => $b[0]->toIso8601ZuluString().'/'.$b[1]->toIso8601ZuluString(), $busy))->toBe(['2026-12-01T14:00:00Z/2026-12-01T16:00:00Z']);
    // De otro día no hay nada.
    expect(bookingIn($this->ws, fn () => app(BusyTimes::class)->forStaff($person, CarbonImmutable::parse('2026-12-03T05:00:00Z'), CarbonImmutable::parse('2026-12-04T05:00:00Z'))))->toBe([]);
});

it('si sigue sin responder media hora, la agenda lo dice; al volver, se quita', function () {
    outagePeople($this->ws, 1);
    $api = "/api/w/{$this->ws->publicId()}/bookings";
    $problem = fn () => $this->actingAs($this->owner)->getJson($api)->assertOk()->json('staff.0.busy_problem');
    outageHours($this);
    $this->mode = 'caído';
    $this->travel(6)->minutes();
    outageHours($this);
    expect($problem())->toBeNull(); // un tropiezo no se avisa
    $this->travel(20)->minutes();
    outageHours($this);
    $this->travel(11)->minutes();
    outageHours($this);
    expect($problem())->toBe('down');

    $this->mode = 'ok';
    $this->travel(2)->minutes();
    outageHours($this);
    expect($problem())->toBeNull();
});

it('lo último que se supo es del calendario conectado: al cambiarlo no se usa', function () {
    [$person] = outagePeople($this->ws, 1);
    outageHours($this);
    $this->mode = 'caído';
    $person->forceFill(['calendar' => ['connected_at' => now()->toIso8601String()] + $person->calendar])->save();
    expect(outageHours($this))->toHaveCount(3);
});
