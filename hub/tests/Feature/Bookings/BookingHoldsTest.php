<?php

use App\Domain\Bookings\Actions\BookAppointment;
use App\Domain\Bookings\Exceptions\BookingBusy;
use App\Domain\Bookings\Exceptions\BookingNotAllowed;
use App\Domain\Bookings\Exceptions\PaymentLinkFailed;
use App\Domain\Bookings\Holds\ConfirmPaidHold;
use App\Domain\Bookings\Holds\PlacePaidHold;
use App\Domain\Bookings\Jobs\SyncAppointmentCalendar;
use App\Domain\Bookings\Models\BookingHold;
use App\Domain\Bookings\Models\BookingService;
use App\Domain\Bookings\Rules\BookingDecision;
use App\Domain\Bookings\Rules\BookingRules;
use App\Domain\Bookings\Support\ManageToken;
use App\Domain\Bookings\Support\SlotFinder;
use App\Domain\Bookings\Support\SlotTaken;
use App\Domain\Contacts\Models\Contact;
use App\Domain\Messaging\Testing\FakeMessageDispatcher;
use App\Domain\Notices\Jobs\DeliverTeamNotice;
use App\Domain\Payments\Actions\CheckPaymentLink;
use App\Domain\Payments\Models\PaymentLink;
use App\Domain\Payments\Support\PaymentLinks;
use App\Domain\Privacy\Actions\DeleteContactData;
use App\Domain\Workspaces\Models\Workspace;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Sleep;
use Illuminate\Support\Str;

require_once __DIR__.'/PaidBookingFixtures.php';

/*
 * Apartar, cobrar y no perder ningún pago (0.79.0, docs/diseno/acciones-chat-citas-pago.md §7, §8.1–8.3 y §9): la hora
 * queda apartada con su enlace, al llegar el pago nace la cita una sola vez, y si no llega se suelta sola. Mercado Pago es
 * de mentiras.
 */

beforeEach(function () {
    $this->useIngestInfrastructure();
    Queue::fake([SyncAppointmentCalendar::class, DeliverTeamNotice::class]);
    // Esperar un candado gasta el reloj de la prueba, no el de verdad.
    Sleep::fake(syncWithCarbon: true);
    $this->travelTo(CarbonImmutable::parse('2027-01-04 08:00', 'America/Bogota'));
    $this->owner = $this->userWith2fa();
    $this->ws = $this->workspaceFor($this->owner);
    $this->connectedSite($this->ws);
    $this->mailer = FakeMessageDispatcher::install();
    $this->chat = paidMessages();
    paidSetup($this);
    bookingHours($this->ws, start: '09:00', end: '17:00');
    $this->ana = bookingContact($this->ws);
    $this->luis = bookingContact($this->ws, ['first_name' => 'Luis', 'last_name' => 'Mora', 'email' => 'luis@example.com', 'phone' => '+573007654321']);
    $this->at = CarbonImmutable::parse('2027-01-05 15:00', 'America/Bogota');
    $this->free = fn (CarbonImmutable $at) => bookingIn($this->ws, fn () => app(SlotFinder::class)->freeAt($this->ws, $this->service, $at, null) !== false);
});

it('aparta la hora con su enlace de pago y, al pagarse, nace una sola cita con el mismo ID y el mismo token', function () {
    $held = paidBook($this, $this->ana, $this->at);

    expect($held->kind)->toBe('held')->and($held->appointment)->toBeNull()
        ->and($held->hold->only(['status', 'price', 'currency', 'channel']))->toBe(['status' => 'held', 'price' => '80000.00', 'currency' => 'COP', 'channel' => 'agent'])
        ->and($held->hold->pay_until->equalTo(now()->addMinutes(30)))->toBeTrue()->and($held->hold->held_until->equalTo(now()->addMinutes(35)))->toBeTrue()
        ->and($held->link->only(['status', 'booking_id', 'created_via', 'amount']))->toMatchArray(['status' => 'pending', 'booking_id' => $held->hold->id, 'created_via' => 'booking'])
        ->and($held->link->expires_at->equalTo($held->hold->pay_until))->toBeTrue()
        ->and(paidAppointments($this))->toBe([])->and(($this->free)($this->at))->toBeFalse();
    // El enlace de la cita no ofrece efectivo y vuelve a su página.
    $body = $this->mp->calls[0]['body'];
    expect($body['payment_methods'])->toBe(['excluded_payment_types' => [['id' => 'ticket']]])->and($body['external_reference'])->toBe($held->link->publicId())
        ->and(paidMails($this))->toBe(['Paga para confirmar tu cita: Soporte por horas']);

    paidPay($this, $held->link);

    $a = paidAppointments($this)[0];
    expect(paidAppointments($this))->toHaveCount(1)->and($a->id)->toBe($held->hold->id)->and($a->manage_token)->toBe($held->hold->manage_token)
        ->and($a->only(['status', 'payment_status', 'price', 'currency', 'payment_link_id']))->toBe(['status' => 'confirmed', 'payment_status' => 'paid', 'price' => '80000.00', 'currency' => 'COP', 'payment_link_id' => $held->link->id])
        ->and($a->starts_at->equalTo($this->at))->toBeTrue()
        ->and(paidHoldOf($this, $held->hold->id)->only(['status']))->toBe(['status' => 'booked'])->and(paidHoldOf($this, $held->hold->id)->finished_at)->not->toBeNull()
        ->and(bookingIn($this->ws, fn () => app(ManageToken::class)->find($this->ws->id, (string) $held->hold->manage_token)?->id))->toBe($a->id)
        ->and(paidMails($this))->toHaveCount(2)
        ->and($this->mp->closed())->toBe([$held->link->external_id])
        ->and(paidAudits($this, 'booking_hold.'))->toBe(['booking_hold.created', 'booking_hold.paid']);
});

it('el cobro que guarda una hora lo dice, para avisar antes de anularlo; pagado ya no guarda nada (0.84.0)', function () {
    $held = paidBook($this, $this->ana, $this->at);
    expect(PaymentLinks::present($held->link)['holds_slot'])->toBeTrue();

    paidPay($this, $held->link);
    expect(PaymentLinks::present($held->link->fresh())['holds_slot'])->toBeFalse();

    $plain = new PaymentLink(['kind' => 'payment', 'concept' => 'Consulta', 'amount' => '50000', 'currency' => 'COP', 'provider' => 'mercadopago', 'status' => 'pending']);
    expect(PaymentLinks::present($plain)['holds_slot'])->toBeFalse();
});

it('dos avisos del mismo pago, la revisión y la tarea de cada minuto dejan una cita, un evento y un mensaje', function () {
    $chat = paidChat($this, $this->ana);
    $held = paidBook($this, $this->ana, $this->at, ['conversation' => $chat]);
    paidPay($this, $held->link);
    paidNotify($this)->assertOk();
    bookingIn($this->ws, function () use ($held) {
        ConfirmPaidHold::dispatchSync($this->ws->id, $held->link->id);
        app(CheckPaymentLink::class)->handle(PaymentLink::query()->findOrFail($held->link->id));
    });
    $this->travel(5)->minutes();
    paidMinute($this);

    $this->runWorker();
    expect(paidAppointments($this))->toHaveCount(1)
        ->and(array_column($this->chat->sent, 0))->toBe(['held', 'confirmed'])
        ->and($this->chRows($this->ws, "SELECT event FROM events WHERE workspace_id = {workspace_id:UInt32} AND event = 'appointment.booked'"))->toHaveCount(1)
        ->and(paidAudits($this, 'booking_hold.paid'))->toHaveCount(1)
        // El correo de la cita sale igual que en una sin pago; el de «Paga» no, porque el chat ya lo dijo.
        ->and(array_filter(paidMails($this), fn (string $s) => str_contains($s, 'Paga')))->toBe([]);
});

it('si la confirmación se cae a la mitad, la cita ya existe y la tarea de cada minuto termina lo que faltó sin repetir', function () {
    $held = paidBook($this, $this->ana, $this->at, ['conversation' => paidChat($this, $this->ana)]);
    paidPayment($this, $held->link);
    // El chat se cae la primera vez, después de crear la cita.
    $this->chat->during = function (string $what): void {
        if ($what === 'confirmed') {
            throw new RuntimeException('se cayó');
        }
    };
    rescue(fn () => paidNotify($this), report: false);
    expect(paidAppointments($this))->toHaveCount(1)->and(paidHoldOf($this, $held->hold->id)->finished_at)->toBeNull();

    $this->chat->during = null;
    paidMinute($this); // muy pronto: puede que siga en curso
    expect(paidHoldOf($this, $held->hold->id)->finished_at)->toBeNull();
    $this->travel(3)->minutes();
    paidMinute($this);
    paidMinute($this);
    expect(paidAppointments($this))->toHaveCount(1)->and(paidHoldOf($this, $held->hold->id)->finished_at)->not->toBeNull()
        ->and(array_column($this->chat->sent, 0))->toBe(['held', 'confirmed']);
});

it('si el pago se registró pero nadie lo confirmó, la tarea de cada minuto lo hace', function () {
    $held = paidBook($this, $this->ana, $this->at);
    Queue::fake([SyncAppointmentCalendar::class, DeliverTeamNotice::class, ConfirmPaidHold::class]);
    paidPay($this, $held->link);
    expect(paidAppointments($this))->toBe([])->and(paidHoldOf($this, $held->hold->id)->status)->toBe('held');

    $this->travel(3)->minutes();
    paidMinute($this);
    Queue::assertPushed(ConfirmPaidHold::class, 2);
    bookingIn($this->ws, fn () => app()->call([new ConfirmPaidHold($this->ws->id, $held->link->id), 'handle']));
    expect(paidAppointments($this))->toHaveCount(1);
});

it('dos personas tocan la misma hora: una la aparta y la otra ve que ya no está', function () {
    paidBook($this, $this->ana, $this->at);

    expect(fn () => paidBook($this, $this->luis, $this->at))->toThrow(SlotTaken::class)
        ->and($this->mp->created())->toBe(1)
        ->and(bookingIn($this->ws, fn () => BookingHold::query()->live()->count()))->toBe(1);
    // Media hora después se cruza con la de Ana.
    expect(fn () => paidBook($this, $this->luis, $this->at->addMinutes(30)))->toThrow(SlotTaken::class);
});

it('mientras alguien más reserva dice que hay varias a la vez, sin guardar nada', function () {
    Cache::lock('igr:booking:'.$this->ws->id, 60)->get();
    expect(fn () => paidBook($this, $this->ana, $this->at))->toThrow(BookingBusy::class, 'Hay varias reservas a la vez. Inténtalo de nuevo.')
        ->and(bookingIn($this->ws, fn () => BookingHold::query()->count()))->toBe(0)->and($this->mp->calls)->toBe([]);
});

it('la misma persona del equipo en dos servicios no queda con dos a la misma hora: apartado contra cita y cita contra apartado', function () {
    $laura = bookingStaff($this->ws);
    $free = bookingService($this->ws, ['name' => 'Asesoría', 'slug' => 'asesoria', 'payment_mode' => 'none', 'staff_ids' => [$laura->id]]);
    bookingIn($this->ws, fn () => $this->service->forceFill(['staff_ids' => [$laura->id]])->save());

    paidBook($this, $this->ana, $this->at);
    expect(fn () => paidBook($this, $this->luis, $this->at->addMinutes(30), service: $free))->toThrow(SlotTaken::class);
    paidBook($this, $this->luis, $this->at->addHours(1), service: $free);
    expect(fn () => paidBook($this, $this->ana, $this->at->addHours(1)->addMinutes(30)))->toThrow(SlotTaken::class)
        ->and(paidAppointments($this))->toHaveCount(1);
});

it('entre mirar la hora y guardarla se vuelve a revisar: quien llegó primero gana', function () {
    // La cita de Luis entra justo después de que Ana vio la hora libre y antes de que tome el candado.
    $done = false;
    DB::listen(function ($query) use (&$done) {
        if (! $done && str_contains($query->sql, 'booking_availabilit')) {
            $done = true;
            $start = $this->at->utc();
            DB::table('appointments')->insert(['id' => strtoupper((string) Str::ulid()), 'workspace_id' => $this->ws->id, 'contact_id' => $this->luis->id,
                'service_id' => $this->service->id, 'starts_at' => $start, 'ends_at' => $start->addHour(), 'status' => 'booked', 'channel' => 'manual', 'created_at' => now(), 'updated_at' => now()]);
        }
    });
    expect(fn () => paidBook($this, $this->ana, $this->at))->toThrow(SlotTaken::class)
        ->and($done)->toBeTrue()->and(bookingIn($this->ws, fn () => BookingHold::query()->count()))->toBe(0);
});

it('en un servicio con máximo 1, dos toques casi a la vez dejan una sola; el apartado sin pagar no impide elegir otra hora', function () {
    bookingIn($this->ws, fn () => $this->service->forceFill(['max_per_contact' => 1, 'payment_mode' => 'none'])->save());
    paidBook($this, $this->ana, $this->at);
    expect(fn () => paidBook($this, $this->ana, $this->at->addHours(1)))->toThrow(BookingNotAllowed::class)
        ->and(paidAppointments($this))->toHaveCount(1);
    // Aunque la primera revisión no la haya visto (iban a la vez), dentro del candado se vuelve a contar.
    $late = new class extends BookingRules
    {
        public function __construct() {}

        public function decide(Workspace $ws, BookingService $service, ?Contact $contact, string $identity, ?string $place = null): BookingDecision
        {
            return new BookingDecision(allowed: true);
        }
    };
    app()->instance(BookingRules::class, $late);
    expect(fn () => paidBook($this, $this->ana, $this->at->addHours(1)))->toThrow(BookingNotAllowed::class)
        ->and(paidAppointments($this))->toHaveCount(1);
});

it('vencida, la hora vuelve a salir aunque la tarea no haya corrido; cuando corre, avisa y cierra el enlace', function () {
    $held = paidBook($this, $this->ana, $this->at);
    expect(($this->free)($this->at))->toBeFalse();
    $this->travel(36)->minutes();
    expect(($this->free)($this->at))->toBeTrue()->and(paidHoldOf($this, $held->hold->id)->status)->toBe('held');

    paidMinute($this);
    paidMinute($this);
    expect(paidHoldOf($this, $held->hold->id)->status)->toBe('expired')
        ->and($this->mp->closed())->toBe([$held->link->external_id])
        // El enlace del hub sigue pendiente: se revisa una hora más por si el aviso se perdió.
        ->and($held->link->fresh()->status)->toBe('pending')
        ->and(paidMails($this))->toBe(['Paga para confirmar tu cita: Soporte por horas', 'Liberamos tu hora: Soporte por horas'])
        ->and(paidAudits($this, 'booking_hold.'))->toBe(['booking_hold.created', 'booking_hold.expired']);
});

it('si el aviso se perdió, al vencer se pregunta en la pasarela y la cita queda confirmada', function () {
    $held = paidBook($this, $this->ana, $this->at);
    paidPayment($this, $held->link);
    $this->travel(35)->minutes();
    paidMinute($this);
    expect(paidAppointments($this))->toHaveCount(1)->and(paidHoldOf($this, $held->hold->id)->status)->toBe('booked');
});

it('si la pasarela no responde al vencer, la hora se suelta igual y el pago que llega después no se pierde', function () {
    $held = paidBook($this, $this->ana, $this->at);
    paidPayment($this, $held->link);
    $this->mp->down = true;
    $this->travel(36)->minutes();
    paidMinute($this);
    expect(paidHoldOf($this, $held->hold->id)->status)->toBe('expired');

    $this->mp->down = false;
    paidNotify($this)->assertOk();
    expect(paidAppointments($this))->toHaveCount(1)->and(paidHoldOf($this, $held->hold->id)->status)->toBe('booked');
});

it('el pago entra mientras vence: gana uno solo y nunca quedan las dos cosas', function () {
    $held = paidBook($this, $this->ana, $this->at);
    $this->travel(36)->minutes();
    // La pasarela dice «nada» y, antes de que se suelte, llega el aviso.
    $this->mp->during = function (string $path) use ($held): void {
        if ($path === '/v1/payments/search') {
            $this->mp->during = null;
            paidPay($this, $held->link);
            $this->mp->search = false;
        }
    };
    paidMinute($this);
    expect(paidAppointments($this))->toHaveCount(1)->and(paidHoldOf($this, $held->hold->id)->status)->toBe('booked')
        ->and(paidMails($this))->not->toContain('Liberamos tu hora: Soporte por horas');

    // Y al revés: mientras se confirma, la tarea no la toca.
    $other = paidBook($this, $this->luis, $this->at->addHours(1));
    $this->travel(36)->minutes();
    $lock = Cache::lock('igr:booking:hold:'.$other->hold->id, 60);
    $lock->get();
    paidMinute($this);
    expect(paidHoldOf($this, $other->hold->id)->status)->toBe('held');
    $lock->release();
});

it('un pago tardío con la hora libre confirma la cita; el aviso mínimo se mide desde que la apartó', function () {
    bookingIn($this->ws, fn () => $this->service->forceFill(['min_notice_hours' => 3])->save());
    $today = CarbonImmutable::parse('2027-01-04 11:15', 'America/Bogota');
    $held = paidBook($this, $this->ana, $today);
    $this->travel(60)->minutes();
    paidMinute($this);
    paidPay($this, $held->link);
    expect(paidAppointments($this))->toHaveCount(1)->and(paidAppointments($this)[0]->starts_at->equalTo($today))->toBeTrue();
});

it('un pago tardío con la hora ocupada queda «sin hora», avisa una vez y luego se usa sin cobrar otra vez', function () {
    $held = paidBook($this, $this->ana, $this->at);
    $this->travel(36)->minutes();
    paidMinute($this);
    paidBook($this, $this->luis, $this->at);
    paidPay($this, $held->link);
    paidNotify($this)->assertOk();

    $hold = paidHoldOf($this, $held->hold->id);
    expect($hold->status)->toBe('unplaced')->and(paidAppointments($this))->toBe([])->and($hold->finished_at)->not->toBeNull()
        ->and(paidMails($this))->toContain('Recibimos tu pago: elige otra hora para Soporte por horas');
    Queue::assertPushed(DeliverTeamNotice::class, fn (DeliverTeamNotice $j) => $j->notice['kind'] === 'appointment.unplaced' && str_contains($j->notice['body'], '$80.000'));

    $place = fn (CarbonImmutable $at) => bookingIn($this->ws, fn () => app(PlacePaidHold::class)->handle($this->ws, BookingHold::query()->findOrFail($hold->id), $at));
    expect(fn () => $place($this->at))->toThrow(SlotTaken::class);
    $a = $place($this->at->addHours(1));
    expect($a->id)->toBe($hold->id)->and($a->payment_status)->toBe('paid')->and($a->payment_link_id)->toBe($held->link->id)
        ->and($a->starts_at->equalTo($this->at->addHours(1)))->toBeTrue()->and($this->mp->created())->toBe(2);
    expect(fn () => $place($this->at->subHours(2)))->toThrow(InvalidArgumentException::class, 'Ese pago ya tiene su cita.')
        ->and(paidAppointments($this))->toHaveCount(1)->and(paidAudits($this, 'booking_hold.placed'))->toHaveCount(1);
});

it('un pago que llega cuando la hora ya pasó queda sin hora, no crea una cita en el pasado', function () {
    $today = CarbonImmutable::parse('2027-01-04 11:00', 'America/Bogota');
    $held = paidBook($this, $this->ana, $today);
    $this->travelTo(CarbonImmutable::parse('2027-01-04 16:00', 'America/Bogota'));
    paidMinute($this);
    paidPay($this, $held->link);
    expect(paidAppointments($this))->toBe([])->and(paidHoldOf($this, $held->hold->id)->status)->toBe('unplaced');
});

it('un pago de la hora anterior se muda a la que tiene apartada ahora y no se procesa dos veces', function () {
    $first = paidBook($this, $this->ana, $this->at);
    $this->travel(25)->minutes(); // le quedan menos de 10: la siguiente es otra, con su enlace
    $second = paidBook($this, $this->ana, $this->at->addHours(1));
    expect($second->hold->id)->not->toBe($first->hold->id)->and(paidHoldOf($this, $first->hold->id)->only(['status', 'end_reason']))->toBe(['status' => 'released', 'end_reason' => 'replaced'])
        ->and($this->mp->closed())->toBe([$first->link->external_id]);

    paidPay($this, $first->link);
    $a = paidAppointments($this);
    expect($a)->toHaveCount(1)->and($a[0]->id)->toBe($second->hold->id)->and($a[0]->payment_link_id)->toBe($first->link->id)
        ->and($first->link->fresh()->booking_id)->toBe($second->hold->id)
        ->and(paidHoldOf($this, $first->hold->id)->payment_link_id)->toBeNull()
        ->and($this->mp->closed())->toContain($second->link->external_id);

    $this->travel(5)->minutes();
    paidMinute($this);
    paidNotify($this)->assertOk();
    expect(paidAppointments($this))->toHaveCount(1);

    // Y si además paga el otro enlace: ni otra cita ni otra venta, y el equipo sabe cuál devolver.
    paidPay($this, $second->link, '9002');
    expect(paidAppointments($this))->toHaveCount(1)->and($second->link->fresh()->only(['status', 'counts_in']))->toBe(['status' => 'paid', 'counts_in' => null])
        ->and(paidAudits($this, 'payments.duplicate'))->toHaveCount(1);
});

it('otra hora del mismo servicio con tiempo por delante mueve la misma y sirve el mismo enlace', function () {
    $first = paidBook($this, $this->ana, $this->at);
    $this->travel(5)->minutes();
    $moved = paidBook($this, $this->ana, $this->at->addHours(1));
    expect($moved->hold->id)->toBe($first->hold->id)->and($moved->link->id)->toBe($first->link->id)->and($this->mp->created())->toBe(1)
        ->and($moved->hold->starts_at->equalTo($this->at->addHours(1)))->toBeTrue()->and($moved->hold->pay_until->equalTo($first->hold->pay_until))->toBeTrue()
        ->and(($this->free)($this->at))->toBeTrue();
    // Tocar dos veces la misma: el mismo apartado y ningún enlace nuevo.
    $again = paidBook($this, $this->ana, $this->at->addHours(1));
    expect($again->hold->id)->toBe($first->hold->id)->and($this->mp->created())->toBe(1)->and(bookingIn($this->ws, fn () => BookingHold::query()->count()))->toBe(1);
    // Si la hora nueva está ocupada, la que tenía no se pierde.
    paidBook($this, $this->luis, $this->at);
    expect(fn () => paidBook($this, $this->ana, $this->at))->toThrow(SlotTaken::class)
        ->and(paidHoldOf($this, $first->hold->id)->starts_at->equalTo($this->at->addHours(1)))->toBeTrue();
});

it('lo que alguien escribe en la página no toca la hora que esa persona apartó por el chat', function () {
    $mine = paidBook($this, $this->ana, $this->at);
    $typed = ['identity' => 'typed', 'channel' => 'page'];
    $page = paidBook($this, $this->ana, $this->at->addHours(1), $typed);
    expect($page->hold->id)->not->toBe($mine->hold->id)->and(paidHoldOf($this, $mine->hold->id)->status)->toBe('held');
    expect(fn () => paidBook($this, $this->ana, $this->at, $typed))->toThrow(SlotTaken::class);
    // Otra desde la página reemplaza la de la página, con otro enlace; el doble clic no.
    $other = paidBook($this, $this->ana, $this->at->addHours(-1), $typed);
    expect(paidHoldOf($this, $page->hold->id)->status)->toBe('released')->and(paidBook($this, $this->ana, $this->at->addHours(-1), $typed)->hold->id)->toBe($other->hold->id)
        ->and($this->mp->created())->toBe(3)->and(paidHoldOf($this, $mine->hold->id)->status)->toBe('held');
});

it('un PSE en proceso guarda la hora 30 minutos más, una sola vez', function () {
    $held = paidBook($this, $this->ana, $this->at);
    $this->travel(28)->minutes();
    paidPay($this, $held->link, extra: ['status' => 'pending']);
    expect($held->link->fresh()->processing_at)->not->toBeNull();
    $this->travelTo($held->hold->held_until->toImmutable()->subSeconds(30));
    paidMinute($this);
    $hold = paidHoldOf($this, $held->hold->id);
    expect($hold->status)->toBe('held')->and($hold->extended_at)->not->toBeNull()->and($hold->pay_until->equalTo(now()->addMinutes(30)->startOfSecond()))->toBeTrue()
        ->and(paidMails($this))->toContain('Tu pago está en proceso: Soporte por horas')->and(($this->free)($this->at))->toBeFalse();

    $this->travel(36)->minutes();
    paidMinute($this);
    expect(paidHoldOf($this, $held->hold->id)->status)->toBe('expired');
    // El banco lo aprueba después: la hora sigue libre.
    paidPay($this, $held->link);
    expect(paidAppointments($this))->toHaveCount(1);
});

it('si el PSE lo rechazan, no se guarda más tiempo; si otro tomó la hora justo al vencer, tampoco', function () {
    $held = paidBook($this, $this->ana, $this->at);
    paidPay($this, $held->link, extra: ['status' => 'in_process']);
    paidPay($this, $held->link, extra: ['status' => 'rejected']);
    expect($held->link->fresh()->processing_at)->toBeNull();
    $this->travel(36)->minutes();
    paidMinute($this);
    expect(paidHoldOf($this, $held->hold->id)->status)->toBe('expired');

    $other = paidBook($this, $this->ana, $this->at);
    paidPay($this, $other->link, '9002', ['status' => 'pending']);
    $this->travel(36)->minutes();
    paidBook($this, $this->luis, $this->at);
    paidMinute($this);
    expect(paidHoldOf($this, $other->hold->id)->only(['status', 'extended_at']))->toBe(['status' => 'expired', 'extended_at' => null]);
});

it('si la pasarela no crea el enlace, la hora se suelta y se dice', function () {
    $this->mp->down = true;
    expect(fn () => paidBook($this, $this->ana, $this->at))->toThrow(PaymentLinkFailed::class);
    $hold = bookingIn($this->ws, fn () => BookingHold::query()->sole());
    expect($hold->only(['status', 'end_reason', 'payment_link_id']))->toBe(['status' => 'released', 'end_reason' => 'link_failed', 'payment_link_id' => null])
        ->and(($this->free)($this->at))->toBeTrue()->and(paidMails($this))->toBe([])->and(bookingIn($this->ws, fn () => PaymentLink::query()->count()))->toBe(0);
    $this->mp->down = false;
    expect(paidBook($this, $this->ana, $this->at)->kind)->toBe('held');
});

it('el pago de alguien que borraron avisa al equipo para devolverlo', function () {
    $held = paidBook($this, $this->ana, $this->at);
    bookingIn($this->ws, fn () => app(DeleteContactData::class)->handle($this->ws, $this->ana));
    expect(bookingIn($this->ws, fn () => BookingHold::query()->count()))->toBe(0)->and($this->mp->closed())->toContain($held->link->external_id);
    paidPay($this, $held->link);
    paidNotify($this)->assertOk();
    expect(paidAppointments($this))->toBe([])->and($held->link->fresh()->status)->toBe('paid');
    Queue::assertPushed(DeliverTeamNotice::class, fn (DeliverTeamNotice $j) => $j->notice['title'] === 'Hay un pago por devolver de alguien que borraron' && str_contains($j->notice['body'], '9001'));
});

it('recuerda una vez, 10 minutos antes, solo por el chat y si el plazo daba para eso', function () {
    paidBook($this, $this->ana, $this->at, ['conversation' => paidChat($this, $this->ana)]);
    $this->travel(19)->minutes();
    paidMinute($this);
    expect(array_column($this->chat->sent, 0))->toBe(['held']);
    $this->travel(2)->minutes();
    paidMinute($this);
    $this->travel(1)->minutes();
    paidMinute($this);
    expect(array_column($this->chat->sent, 0))->toBe(['held', 'reminder']);

    bookingIn($this->ws, fn () => $this->service->forceFill(['hold_minutes' => 15])->save());
    paidBook($this, $this->luis, $this->at->addHours(1), ['conversation' => paidChat($this, $this->luis)]);
    $this->travel(7)->minutes();
    paidMinute($this);
    expect(array_count_values(array_column($this->chat->sent, 0))['reminder'])->toBe(1);
});

it('la cita pagada nace aunque el plan ya no incluya la agenda o hayan desconectado la cuenta de cobros', function () {
    $held = paidBook($this, $this->ana, $this->at);
    paidPayment($this, $held->link);
    paidNotify($this)->assertOk();
    expect(paidAppointments($this))->toHaveCount(1);
    bookingIn($this->ws, fn () => $this->account->delete());
    expect(fn () => paidBook($this, $this->luis, $this->at->addHours(1)))->toThrow(BookingNotAllowed::class)
        ->and(paidAppointments($this))->toHaveCount(1);
});

it('la agenda de un negocio no ve ni frena la de otro', function () {
    $held = paidBook($this, $this->ana, $this->at);
    $other = $this->workspaceFor($this->userWith2fa(), 'Otro negocio');
    bookingHours($other, start: '09:00', end: '17:00');
    $service = bookingService($other, ['staff_ids' => null]);
    Cache::lock('igr:booking:'.$this->ws->id, 60)->get();
    $a = bookingIn($other, fn () => app(BookAppointment::class)->handle($other, $service, $this->at, null, bookingContact($other)->id, 'manual'));
    expect($a->workspace_id)->toBe($other->id)
        ->and(bookingIn($other, fn () => [BookingHold::query()->count(), app(ManageToken::class)->findHold($other->id, (string) $held->hold->manage_token)]))->toBe([0, null]);
    // Un trabajo con el espacio equivocado no confirma nada.
    paidPayment($this, $held->link);
    ConfirmPaidHold::dispatchSync($other->id, $held->link->id);
    expect(paidHoldOf($this, $held->hold->id)->status)->toBe('held');
});
