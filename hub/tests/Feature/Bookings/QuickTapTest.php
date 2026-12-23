<?php

use App\Domain\Bookings\Access\SendRequestedLink;
use App\Domain\Bookings\Jobs\SyncAppointmentCalendar;
use App\Domain\Bookings\Models\Appointment;
use App\Domain\Bookings\Models\PackagePurchase;
use App\Domain\Bookings\Support\BookingSettings;
use App\Domain\Messaging\Testing\FakeMessageDispatcher;
use App\Domain\Notices\Jobs\DeliverTeamNotice;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;

require_once __DIR__.'/PackageFixtures.php';

/*
 * Tocar «Agendar» enseguida (0.84.0, K17): con el enlace personal no hay nada que llenar, así que el tiempo no dice si es un
 * robot; en los demás formularios, un envío en menos de dos segundos vuelve con los datos y un aviso (antes volvía al
 * calendario sin decir nada, o decía «revisa tu correo» sin mandarlo), y al enviarlo otra vez entra.
 */

/** El sello del formulario que se pintó. */
function quickTapStamp(string $html): string
{
    preg_match('/name="t" value="([^"]+)"/', $html, $m);

    return $m[1] ?? '';
}

describe('la reserva', function () {
    beforeEach(function () {
        Queue::fake([SyncAppointmentCalendar::class, DeliverTeamNotice::class, SendRequestedLink::class]);
        $this->travelTo(CarbonImmutable::parse('2026-11-30 07:00', 'America/Bogota'));
        $this->ws = $this->workspaceFor($this->userWith2fa());
        $this->ws->forceFill(['timezone' => 'America/Bogota', 'country' => 'CO'])->save();
        [$site] = $this->connectedSite($this->ws);
        FakeMessageDispatcher::install();
        bookingFakeLeads();
        bookingService($this->ws);
        bookingHours($this->ws);
        $this->base = '/p/'.$site->public_key.'/reservar';
        $this->at = '?dia=2026-12-01&hora='.urlencode('2026-12-01T15:00:00Z');
        $this->count = fn (): int => bookingIn($this->ws, fn () => Appointment::query()->count());
    });

    it('con el enlace personal agenda aunque se toque enseguida; el campo trampa sigue contando', function () {
        [, $token] = bookingAccessLink($this->ws, bookingContact($this->ws));
        $mine = "{$this->base}/mi/{$token}/valoracion";
        $stamp = quickTapStamp((string) $this->get($mine.$this->at)->assertOk()->getContent());

        $this->post($mine, ['start' => '2026-12-01T15:00:00Z', 't' => $stamp, 'website' => 'https://spam.example'])->assertStatus(303);
        expect(($this->count)())->toBe(0);

        $done = $this->post($mine, ['start' => '2026-12-01T15:00:00Z', 't' => $stamp])->assertStatus(303);
        expect($done->headers->get('Location'))->toContain('/cita/')->and(($this->count)())->toBe(1);
    });

    it('sin enlace, un envío instantáneo vuelve con los datos y un aviso, y al enviarlo otra vez agenda', function () {
        $page = "{$this->base}/valoracion";
        $form = ['start' => '2026-12-01T15:00:00Z', 'name' => 'Ana Ruiz', 'phone' => '300 123 4567', 'notes' => 'Es para mi mamá'];
        $first = quickTapStamp((string) $this->get($page.$this->at)->assertOk()->getContent());

        $back = $this->post($page, $form + ['t' => $first])->assertStatus(422)
            ->assertSee('Tus datos llegaron demasiado rápido y no se guardaron. Revísalos y envíalos otra vez.')
            ->assertSee('value="Ana Ruiz"', false)->assertSee('300 123 4567')->assertSee('Es para mi mamá');
        expect(($this->count)())->toBe(0);

        // El segundo toque no empieza a contar de cero.
        $this->travel(3)->seconds();
        $this->post($page, $form + ['t' => quickTapStamp((string) $back->getContent())])->assertStatus(303);
        expect(($this->count)())->toBe(1);
    });

    it('pedir el enlace enseguida no dice «revisa tu correo» sin mandarlo', function () {
        bookingService($this->ws, ['slug' => 'control', 'name' => 'Control', 'access' => 'restricted', 'access_rule' => ['tags' => ['plan de soporte']]]);
        $ask = "{$this->base}/mi-enlace";
        $stamp = quickTapStamp((string) $this->get($ask)->assertOk()->getContent());

        $back = $this->post($ask, ['email' => 'ana@example.com', 't' => $stamp])->assertStatus(422)
            ->assertSee('Tus datos llegaron demasiado rápido')->assertSee('value="ana@example.com"', false);
        Queue::assertNotPushed(SendRequestedLink::class);

        $this->travel(3)->seconds();
        $this->post($ask, ['email' => 'ana@example.com', 't' => quickTapStamp((string) $back->getContent())])->assertRedirectContains('listo=1');
        Queue::assertPushed(SendRequestedLink::class, 1);
    });
});

describe('un paquete', function () {
    beforeEach(function () {
        config(['app.url' => 'https://growth.example.test']); // la pasarela solo vuelve a una dirección https
        packageSetup($this);
        $this->buy = '/reservar/paquete/'.$this->package->publicId();
        $this->sold = fn (): int => bookingIn($this->ws, fn () => PackagePurchase::query()->count());
    });

    it('con el enlace personal se compra aunque se toque enseguida', function () {
        [, $token] = bookingAccessLink($this->ws, $this->ana);
        $key = BookingSettings::publicKey($this->ws);
        $mine = "/p/{$key}/reservar/mi/{$token}/paquete/{$this->package->publicId()}";
        $stamp = quickTapStamp((string) $this->get($mine)->assertOk()->getContent());

        $this->post($mine, ['t' => $stamp])->assertStatus(303)->assertRedirectContains('/cita/paquete/');
        expect(($this->sold)())->toBe(1);
    });

    it('sin enlace, un envío instantáneo vuelve con los datos y un aviso, y al enviarlo otra vez se compra', function () {
        $page = '/p/'.BookingSettings::publicKey($this->ws).$this->buy;
        $form = ['name' => 'Rosa Gil', 'phone' => '300 999 1122', 'email' => 'rosa@example.com', 'client_id' => (string) Str::uuid()];
        $stamp = quickTapStamp((string) $this->get($page)->assertOk()->getContent());

        $back = $this->post($page, $form + ['t' => $stamp])->assertStatus(422)->assertSee('Tus datos llegaron demasiado rápido')->assertSee('value="Rosa Gil"', false);
        expect(($this->sold)())->toBe(0);

        $this->travel(3)->seconds();
        $this->post($page, $form + ['t' => quickTapStamp((string) $back->getContent())])->assertStatus(303);
        expect(($this->sold)())->toBe(1);
    });
});
