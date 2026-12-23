<?php

use App\Domain\Bookings\Chat\ChatBookingIds;
use App\Domain\Bookings\Models\Appointment;
use App\Domain\Bookings\Models\BookingPackage;
use App\Domain\Bookings\Models\BookingService;
use App\Domain\Bookings\Models\PackagePurchase;
use App\Domain\Bookings\Packages\ManualSale;
use App\Domain\Bookings\Packages\SellPackage;
use App\Domain\Bookings\Rules\BookingDecision;
use App\Domain\Bookings\Rules\BookingRules;
use App\Domain\Messaging\Forms\Actions\SendChatForm;
use App\Domain\Messaging\Forms\Exceptions\ChatFormFailed;
use App\Domain\Messaging\Forms\Support\ChatForms;
use App\Domain\Payments\Models\PaymentLink;
use Carbon\CarbonImmutable;
use Tests\Feature\Messaging\Support\MessagingFixtures;

require_once __DIR__.'/ChatBookingFixtures.php';

/*
 * Un paquete de sesiones en el chat (0.83.0, docs/diseno/paquetes-sesiones.md §4 y §7): quien tiene uno agenda sin pagar, el agente recibe
 * los textos y las cifras hechos, y al cancelar se le dice si recupera la sesión.
 */
uses(MessagingFixtures::class);

beforeEach(function () {
    $this->setUpMessaging();
    cbrSetUp($this);
    $this->buy = fn (array $package = [], array $sale = []): PackagePurchase => ($this->in)(function () use ($package, $sale) {
        $p = BookingPackage::query()->create($package + ['workspace_id' => $this->ws->id, 'name' => '5 horas de soporte', 'service_ids' => [$this->hours->id], 'sessions' => 5, 'price' => '350000', 'valid_days' => 90, 'return_hours' => 24]);

        return app(SellPackage::class)->register($this->ws, $p, $this->contact, new ManualSale(...$sale + ['amount' => '350000', 'method' => 'cash']), $this->userWith2fa()->id);
    });
    $this->one = fn (): Appointment => ($this->in)(fn () => Appointment::query()->sole());
});

it('agenda sin pagar y gasta una sesión, aunque el servicio se pague antes', function () {
    $p = ($this->buy)();
    $before = ($this->in)(fn () => PaymentLink::query()->count());
    cbrTap($this, ChatBookingIds::book($this->hours->id, cbrAt('2027-01-07 15:00')));
    expect(cbrLast($this)['text'])->not->toContain('paga')->not->toContain('$')
        ->and(($this->one)()->only(['payment_status', 'package_purchase_id', 'status']))->toBe(['payment_status' => 'package', 'package_purchase_id' => $p->id, 'status' => 'booked'])
        ->and($p->refresh()->remaining)->toBe(4)->and(($this->in)(fn () => PaymentLink::query()->count()))->toBe($before);
});

it('al agente le llega que no paga y cuántas le quedan, ya escrito', function () {
    ($this->buy)();
    $row = collect(cbrTool($this, 'list_booking_services')[0]['services'])->firstWhere('name', 'Soporte por horas');
    expect($row)->toMatchArray(['payment' => 'package', 'package' => '5 horas de soporte', 'package_note' => 'Te quedan 5 de 5.'])->not->toHaveKeys(['price', 'deposit', 'pay_within_min']);
    [$out] = cbrTool($this, 'offer_appointment_slots', ['service_id' => $this->hours->publicId()]);
    expect($out)->toMatchArray(['payment' => 'package', 'package_note' => 'Te quedan 5 de 5.'])->and($out['note'])->toContain('Usa una sesión de su paquete: no le cobres.')->not->toContain('Se paga antes');
});

it('una hora después de que vence no se agenda y se le dice hasta cuándo; al usar todas, vuelve a pagar', function () {
    $p = ($this->buy)([], ['alreadyUsed' => 4, 'expiresOn' => CarbonImmutable::parse('2027-01-08')]);
    cbrTap($this, ChatBookingIds::book($this->hours->id, cbrAt('2027-01-12 15:00')));
    expect(cbrLast($this)['text'])->toBe('Tu paquete vence el 8 de enero. Elige una fecha antes.')->and($p->refresh()->remaining)->toBe(1);
    cbrTap($this, ChatBookingIds::book($this->hours->id, cbrAt('2027-01-07 15:00')));
    $a = ($this->one)();
    cbrTap($this, ChatBookingIds::reschedule($a->id, cbrAt('2027-01-12 15:00')));
    expect(cbrLast($this)['text'])->toBe('Tu paquete vence el 8 de enero. Elige una fecha antes.')->and($p->refresh()->only(['status', 'remaining']))->toBe(['status' => 'used', 'remaining' => 0]);
    cbrTap($this, ChatBookingIds::book($this->hours->id, cbrAt('2027-01-08 15:00')));
    expect(cbrLast($this)['text'])->toContain('paga $80.000 aquí');
});

it('al cancelar se le dice antes y después si recupera la sesión', function () {
    $p = ($this->buy)();
    foreach (['2027-01-07 15:00', '2027-01-08 15:00'] as $at) {
        cbrTap($this, ChatBookingIds::book($this->hours->id, cbrAt($at)));
    }
    [$early, $late] = ($this->in)(fn () => Appointment::query()->orderBy('starts_at')->get()->all());
    $asked = cbrTool($this, 'cancel_appointment', ['appointment_id' => $early->publicId()])[0];
    expect(json_encode($asked, JSON_UNESCAPED_UNICODE))->toContain('recuperas la sesión de tu paquete');
    cbrTap($this, ChatBookingIds::cancel($early->id));
    expect(cbrLast($this)['text'])->toContain('Recuperaste la sesión. Te quedan 4 de 5.')->and($p->refresh()->remaining)->toBe(4);
    $this->travelTo(CarbonImmutable::parse('2027-01-08 09:00', 'America/Bogota'));
    cbrTap($this, ChatBookingIds::cancel($late->id));
    expect(cbrLast($this)['text'])->toContain('No recuperas la sesión de tu paquete.')->and($p->refresh()->remaining)->toBe(4);
});

it('al confirmar dice cuántas le quedan y, al elegir el servicio, que va con su paquete', function () {
    ($this->buy)();
    ($this->in)(fn () => BookingService::query()->whereKey($this->hours->id)->update(['max_per_contact' => null]));
    cbrTap($this, ChatBookingIds::service($this->hours->id));
    expect(cbrLast($this)['text'])->toContain('Estos son los horarios libres para Soporte por horas (60 min). Elige el que te sirva:')->not->toContain('$')
        ->and(json_encode(cbrOptions($this), JSON_UNESCAPED_UNICODE))->toContain('60 min · Con tu paquete');
    cbrTap($this, ChatBookingIds::book($this->hours->id, cbrAt('2027-01-07 15:00')));
    expect(cbrLast($this)['text'])->toStartWith('¡Listo! Tu cita quedó agendada.')->toContain("\nUsa una sesión de tu paquete. Te quedan 4 de 5.");
    [$out] = cbrTool($this, 'my_appointments');
    expect($out['appointments'][0]['package_note'])->toBe('Es la 1 de 5 de tu paquete.');

    // La que no usa un paquete se confirma igual que siempre.
    cbrTap($this, ChatBookingIds::book($this->web->id, cbrAt('2027-01-08 15:00')));
    expect(cbrLast($this)['text'])->toStartWith('¡Listo! Tu cita quedó agendada.')->not->toContain('paquete');
});

it('no ofrece horarios después de que vence su paquete, tampoco al ver otros días ni al mover la cita', function () {
    $p = ($this->buy)([], ['expiresOn' => CarbonImmutable::parse('2027-01-06')]);
    $days = fn (): array => array_values(array_unique(array_filter(array_map(fn (array $o) => ($c = ChatBookingIds::parse($o['id'])) !== null && in_array($c['action'], ['book', 'reschedule'], true)
        ? $c['start']?->setTimezone('America/Bogota')->toDateString() : null, cbrOptions($this)))));
    cbrTap($this, ChatBookingIds::service($this->hours->id));
    expect($days())->toBe(['2027-01-04', '2027-01-05', '2027-01-06']);
    cbrTap($this, ChatBookingIds::more($this->hours->id, cbrAt('2027-01-06 16:00')));
    expect(cbrLast($this)['text'])->toStartWith('Tu paquete vence el 6 de enero y no hay más horarios antes.')->and(max($days()))->toBe('2027-01-06');

    cbrTap($this, ChatBookingIds::book($this->hours->id, cbrAt('2027-01-05 15:00')));
    $a = ($this->one)();
    [$out] = cbrTool($this, 'reschedule_appointment', ['appointment_id' => $a->publicId()]);
    expect(max(array_column($out['options'], 'date')))->toBe('2027-01-06');

    [$out] = cbrTool($this, 'offer_appointment_slots', ['service_id' => $this->hours->publicId(), 'date' => '2027-01-08']);
    expect($out)->toMatchArray(['available' => false, 'package_expires' => 'Vence el 6 de enero.'])->and($out['message'])->toContain('ofrécele otro día antes de esa fecha')->and($out)->not->toHaveKey('booking_url');

    // Hoy vence y ya cerraron: se le dice por qué y sigue una persona.
    $this->travelTo(CarbonImmutable::parse('2027-01-06 18:00', 'America/Bogota'));
    [$out] = cbrTool($this, 'offer_appointment_slots', ['service_id' => $this->hours->publicId()]);
    expect($out['package_limit'])->toBe('Tu paquete vence el 6 de enero y no hay horarios libres antes.');
    cbrTap($this, ChatBookingIds::service($this->hours->id));
    expect(cbrLast($this)['text'])->toBe('Tu paquete vence el 6 de enero y no hay horarios libres antes. Una persona del equipo te ayuda en breve.')->and($this->chat->refresh()->ai_mode)->toBe('off');

    // Si el negocio deja agendar después, salen los que siguen.
    $p->refresh()->forceFill(['book_after_expiry' => true])->save();
    cbrTap($this, ChatBookingIds::service($this->hours->id));
    expect($days()[0])->toBe('2027-01-07');
});

it('el formulario de WhatsApp dice «Con tu paquete» y solo trae horarios que le sirven', function () {
    ($this->buy)([], ['expiresOn' => CarbonImmutable::parse('2027-01-05')]);
    $decision = ($this->in)(fn () => app(BookingRules::class)->decide($this->ws, $this->hours, $this->contact, 'chat', 'chat'));
    expect(ChatForms::bookingName($this->hours, $decision))->toBe('Soporte por horas · Con tu paquete')
        ->and(ChatForms::bookingName($this->web, new BookingDecision(allowed: true)))->toBe('Asesoría para tu página web');
    $built = fn (): array => ($this->in)(fn () => (new ReflectionMethod(SendChatForm::class, 'booking'))->invoke(app(SendChatForm::class), $this->ws, $this->chat, $this->hours->publicId()));
    $days = array_unique(array_map(fn ($s) => CarbonImmutable::createFromTimestamp((int) $s, 'America/Bogota')->toDateString(), $built()['data']['slots']));
    expect(array_values($days))->toBe(['2027-01-04', '2027-01-05']);
    $this->travelTo(CarbonImmutable::parse('2027-01-05 18:00', 'America/Bogota'));
    expect($built)->toThrow(ChatFormFailed::class, 'Su paquete vence el 5 de enero y no hay horarios libres antes.');
});
