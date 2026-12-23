<?php

use App\Domain\Bookings\Jobs\SyncAppointmentCalendar;
use App\Domain\Messaging\Testing\FakeMessageDispatcher;
use App\Domain\Notices\Jobs\DeliverTeamNotice;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Queue;

require_once __DIR__.'/../Feature/Bookings/PaidBookingFixtures.php';

/*
 * Las citas que se pagan antes (0.79.0) no cruzan negocios: ni la lista, ni los conteos, ni reenviar, soltar, poner hora o
 * devolver lo de otro, ni su página con la clave de otro sitio.
 */

it('lo apartado y lo pagado de un negocio no se ve ni se toca desde otro', function () {
    Queue::fake([SyncAppointmentCalendar::class, DeliverTeamNotice::class]);
    $this->travelTo(CarbonImmutable::parse('2027-01-04 08:00', 'America/Bogota'));
    FakeMessageDispatcher::install();
    paidMessages();
    $me = $this->userWith2fa();
    $mine = $this->workspaceFor($me);
    [$mySite] = $this->connectedSite($mine);

    // El otro negocio: una hora que espera el pago y un pago que se quedó sin hora.
    $this->ws = $this->workspaceFor($this->userWith2fa(), 'Otro negocio');
    [$site] = $this->connectedSite($this->ws);
    paidSetup($this);
    bookingHours($this->ws, start: '09:00', end: '17:00');
    $held = paidBook($this, bookingContact($this->ws), CarbonImmutable::parse('2027-01-05 15:00', 'America/Bogota'))->hold;
    $unplaced = bookingHold($this->ws, bookingContact($this->ws, ['email' => 'luis@example.com', 'phone' => '+573007654321']), $this->service, ['status' => 'unplaced']);

    $api = "/api/w/{$mine->publicId()}/bookings";
    $this->actingAs($me);
    foreach (['held', 'unplaced', 'refund_due', 'balance'] as $filter) {
        $this->getJson("{$api}/appointments?payment={$filter}")->assertOk()->assertJsonPath('data', [])->assertJsonPath('holds', [])->assertJsonPath('counts', ['held' => 0, 'unplaced' => 0, 'refund_due' => 0, 'balance' => 0]);
    }
    $this->getJson("{$api}/metrics")->assertOk()->assertJsonPath('payments.paid', 0)->assertJsonPath('payments.unpaid', 0);
    foreach ([['resend', $held], ['release', $held], ['place', $unplaced], ['refunded', $unplaced]] as [$action, $hold]) {
        $this->postJson("{$api}/holds/{$hold->publicId()}/{$action}", ['start' => '2027-01-06T15:00:00Z'])->assertNotFound();
        // Tampoco por la ruta de su propio negocio.
        $this->postJson("/api/w/{$this->ws->publicId()}/bookings/holds/{$hold->publicId()}/{$action}", ['start' => '2027-01-06T15:00:00Z'])->assertNotFound();
    }
    expect(paidHoldOf($this, $held->id)->status)->toBe('held')->and(paidHoldOf($this, $unplaced->id)->status)->toBe('unplaced');

    $this->get("/p/{$site->public_key}/cita/{$held->manage_token}")->assertOk();
    $this->get("/p/{$mySite->public_key}/cita/{$held->manage_token}")->assertNotFound();
});
