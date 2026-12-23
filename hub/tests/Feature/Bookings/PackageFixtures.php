<?php

use App\Domain\Agency\Queries\MoneyGenerated;
use App\Domain\Bookings\Data\BookingOutcome;
use App\Domain\Bookings\Jobs\SyncAppointmentCalendar;
use App\Domain\Bookings\Models\Appointment;
use App\Domain\Bookings\Models\BookingPackage;
use App\Domain\Bookings\Models\BookingService;
use App\Domain\Bookings\Models\PackageMovement;
use App\Domain\Bookings\Models\PackagePurchase;
use App\Domain\Bookings\Packages\ManualSale;
use App\Domain\Bookings\Packages\PackageSale;
use App\Domain\Bookings\Packages\SellPackage;
use App\Domain\Contacts\Models\Contact;
use App\Domain\Messaging\Testing\FakeMessageDispatcher;
use App\Domain\Notices\Jobs\DeliverTeamNotice;
use App\Domain\Payments\Models\PaymentLink;
use App\Domain\Workspaces\Enums\WorkspaceRole;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Sleep;

require_once __DIR__.'/PaidBookingFixtures.php';

/*
 * Ayudas de las pruebas de paquetes (0.83.0). Todas llevan el prefijo `package`. «10 clases de yoga» vale $450.000, dura 90 días y
 * devuelve la sesión si se cancela con 24 horas. La clase suelta vale $50.000 y no se paga antes.
 */

/** Un negocio con ese paquete, su horario, Ana, Luis y el equipo. Es el lunes 4 de enero de 2027 a las 8 de la mañana. */
function packageSetup($test, array $package = [], array $service = []): void
{
    $test->useIngestInfrastructure();
    Queue::fake([SyncAppointmentCalendar::class, DeliverTeamNotice::class]);
    Sleep::fake(syncWithCarbon: true);
    $test->travelTo(CarbonImmutable::parse('2027-01-04 08:00', 'America/Bogota'));
    $test->owner = $test->userWith2fa();
    $test->ws = $test->workspaceFor($test->owner);
    $test->connectedSite($test->ws);
    $test->mailer = FakeMessageDispatcher::install();
    $test->chat = paidMessages();
    paidSetup($test, $service + ['name' => 'Clase de yoga', 'slug' => 'clase-de-yoga', 'location' => 'onsite', 'price' => '50000', 'payment_mode' => 'none', 'max_days_ahead' => 300]);
    bookingHours($test->ws, start: '09:00', end: '17:00');
    $test->ana = bookingContact($test->ws);
    $test->luis = bookingContact($test->ws, ['first_name' => 'Luis', 'last_name' => 'Mora', 'email' => 'luis@example.com', 'phone' => '+573007654321']);
    $test->marketing = $test->addMember($test->ws, WorkspaceRole::Marketing);
    $test->package = packageFor($test, $package);
    $test->at = CarbonImmutable::parse('2027-01-06 15:00', 'America/Bogota');
    $test->base = "/api/w/{$test->ws->publicId()}/bookings";
}

function packageFor($test, array $attrs = [], ?BookingService $service = null): BookingPackage
{
    return bookingIn($test->ws, fn () => BookingPackage::query()->create($attrs + ['workspace_id' => $test->ws->id, 'name' => '10 clases de yoga', 'service_ids' => [($service ?? $test->service)->id],
        'sessions' => 10, 'price' => '450000', 'valid_days' => 90, 'return_hours' => 24]));
}

/** El enlace para comprarlo. */
function packageLink($test, ?BookingPackage $package = null, ?Contact $contact = null, array $more = []): PackageSale
{
    return bookingIn($test->ws, fn () => app(SellPackage::class)->link($test->ws, $package ?? $test->package, $contact ?? $test->ana, ...$more + ['via' => 'booking']));
}

/** Lo compró con un enlace y pagó. */
function packageBought($test, ?BookingPackage $package = null, ?Contact $contact = null, string $id = '9001', array $more = []): PackagePurchase
{
    $sale = packageLink($test, $package, $contact, $more);
    paidPay($test, $sale->link, $id);

    return $sale->purchase->refresh();
}

/** «Registrar una compra». */
function packageManual($test, array $sale = [], ?BookingPackage $package = null, ?Contact $contact = null): PackagePurchase
{
    return bookingIn($test->ws, fn () => app(SellPackage::class)->register($test->ws, $package ?? $test->package, $contact ?? $test->ana,
        new ManualSale(...$sale + ['amount' => '450000', 'method' => 'cash']), $test->marketing->id))->refresh();
}

/** Agenda con el paquete, desde el chat salvo que se diga otra cosa. */
function packageBook($test, ?CarbonImmutable $at = null, array $request = [], ?Contact $contact = null, ?BookingService $service = null): BookingOutcome
{
    return paidBook($test, $contact ?? $test->ana, $at ?? $test->at, $request, $service);
}

/** Lo que queda y cómo está. @return array{0: string, 1: int} */
function packageOf(PackagePurchase $p): array
{
    $p->refresh();

    return [$p->status, $p->remaining];
}

/** @return list<array{0: string, 1: int}> el libro, en orden */
function packageLedgerOf(PackagePurchase $p): array
{
    return array_values(PackageMovement::withoutWorkspaceScope()->where('purchase_id', $p->id)->orderBy('id')->get()->map(fn (PackageMovement $m) => [$m->kind, $m->amount])->all());
}

/** Lo que vendió el negocio este mes. */
function packageMoney($test): string
{
    return app(MoneyGenerated::class)->forWorkspace($test->ws, CarbonImmutable::now()->startOfMonth(), CarbonImmutable::now()->addDay())['store_total'];
}

/** @return list<string> los eventos de paquetes que salieron, en orden */
function packageEvents($test, string $props = 'event'): array
{
    return array_column($test->chRows($test->ws, "SELECT {$props} AS x FROM events WHERE workspace_id = {workspace_id:UInt32} AND event LIKE 'package.%' ORDER BY occurred_at, event"), 'x');
}

/** @return list<string> lo que se le avisó al equipo */
function packageNotices(string $kind = 'package.'): array
{
    return Queue::pushed(DeliverTeamNotice::class)->map(fn ($j) => $j->notice)->filter(fn (array $n) => str_starts_with((string) $n['kind'], $kind))
        ->map(fn (array $n) => $n['title'].' '.$n['body'])->values()->all();
}

/** @return list<PaymentLink> */
function packageCharges($test): array
{
    return bookingIn($test->ws, fn () => PaymentLink::query()->orderBy('id')->get()->all());
}

function packageAppointment($test, BookingOutcome $outcome): Appointment
{
    return bookingIn($test->ws, fn () => Appointment::query()->findOrFail($outcome->appointment->id));
}
