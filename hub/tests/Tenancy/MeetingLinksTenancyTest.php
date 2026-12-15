<?php

use App\Domain\Bookings\Jobs\SyncAppointmentCalendar;
use App\Domain\Bookings\Microsoft\OutlookCalendar;
use App\Domain\Bookings\Models\BookingStaff;
use App\Domain\Connections\Models\OAuthConnection;
use App\Domain\Connections\Support\ConnectionError;
use App\Support\Tenancy\CurrentWorkspace;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;

require_once __DIR__.'/../Feature/Bookings/BookingFixtures.php';

/*
 * El calendario de Microsoft de la agenda (0.60.0) no cruza negocios: conectar o quitar el calendario de una persona
 * solo se puede desde su espacio de trabajo y un calendario solo usa una conexión de su mismo negocio. Prefijo: «mlt».
 */

beforeEach(function () {
    Queue::fake([SyncAppointmentCalendar::class]);
    config([
        'igr-connections.microsoft.client_id' => '0f8fad5b-d9cb-469f-a165-70867728950e',
        'igr-connections.microsoft.client_secret' => 'ms-secret',
        'igr-connections.microsoft.graph_url' => 'https://graph.ms.test/v1.0',
    ]);
    $this->owner = $this->userWith2fa();
    $this->a = $this->workspaceFor($this->owner);
    $this->bOwner = $this->userWith2fa();
    $this->b = $this->workspaceFor($this->bOwner, 'Otro negocio');
    $this->aConnection = mltConnection($this->a);
    $this->bConnection = mltConnection($this->b);
    $this->bStaff = bookingStaff($this->b, ['calendar' => ['provider' => 'microsoft', 'connection_id' => $this->bConnection->id, 'email' => 'equipo@otro.co', 'teams' => true]]);
});

function mltConnection($ws): OAuthConnection
{
    return app(CurrentWorkspace::class)->run($ws, fn () => OAuthConnection::query()->create([
        'workspace_id' => $ws->id, 'provider' => 'microsoft', 'subject' => 'staff:x', 'status' => 'active', 'account_name' => 'equipo@'.$ws->id.'.co',
        'credentials' => ['access_token' => 'eyJ.'.$ws->id, 'refresh_token' => 'rt'], 'scopes' => ['Calendars.ReadWrite'], 'expires_at' => now()->addHour(),
    ]));
}

it('no se conecta ni se quita el calendario de una persona de otro negocio', function () {
    $api = "/api/w/{$this->a->publicId()}/bookings/staff/{$this->bStaff->publicId()}";
    $this->actingAs($this->owner)->postJson("{$api}/calendar/microsoft")->assertNotFound();
    $this->actingAs($this->owner)->postJson("{$api}/calendar/google")->assertNotFound();
    $this->actingAs($this->owner)->deleteJson("{$api}/calendar")->assertNotFound();
    // Ni entrando a la ruta del otro negocio.
    $this->actingAs($this->owner)->deleteJson("/api/w/{$this->b->publicId()}/bookings/staff/{$this->bStaff->publicId()}/calendar")->assertNotFound();

    expect($this->bConnection->fresh()?->status)->toBe('active')
        ->and(app(CurrentWorkspace::class)->run($this->b, fn () => BookingStaff::query()->findOrFail($this->bStaff->id))->calendarProvider())->toBe('microsoft');
    // El correo de su calendario no aparece en la agenda de A.
    expect(json_encode($this->actingAs($this->owner)->getJson("/api/w/{$this->a->publicId()}/bookings")->assertOk()->json()))->not->toContain('equipo@otro.co');
});

it('un calendario no usa la conexión de otro negocio aunque tenga su ID', function () {
    Http::fake();
    $staff = bookingStaff($this->b, ['name' => 'Intrusa', 'calendar' => ['provider' => 'microsoft', 'connection_id' => $this->aConnection->id]]);

    expect(fn () => app(CurrentWorkspace::class)->run($this->b, fn () => app(OutlookCalendar::class)
        ->busy($staff, CarbonImmutable::parse('2026-12-01T00:00:00Z'), CarbonImmutable::parse('2026-12-02T00:00:00Z'))))->toThrow(ConnectionError::class);
    Http::assertNothingSent();
});
