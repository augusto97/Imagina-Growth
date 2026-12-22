<?php

use App\Domain\Bookings\Models\Appointment;
use App\Domain\Bookings\Models\BookingService;
use App\Domain\Contacts\Models\Contact;
use App\Domain\Payments\Models\PaymentAccount;
use App\Domain\Segments\Models\Segment;
use App\Domain\Workspaces\Models\Workspace;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

require_once __DIR__.'/BookingFixtures.php';

/*
 * Ayudas de las reglas de la agenda (0.79.0): la cuenta de cobros, los grupos y las citas que ya tuvo una persona.
 */

/** @param array<string, mixed> $attrs */
function rulesAccount(Workspace $ws, array $attrs = []): PaymentAccount
{
    return bookingIn($ws, fn () => PaymentAccount::query()->create($attrs + ['workspace_id' => $ws->id, 'provider' => 'mercadopago', 'mode' => 'production', 'currency' => 'COP',
        'country' => 'CO', 'is_default' => true, 'status' => 'active', 'config' => ['access_token' => 'token-de-prueba']]));
}

/** @param array<string, mixed> $attrs */
function rulesSegment(Workspace $ws, array $attrs = []): Segment
{
    return bookingIn($ws, fn () => Segment::query()->create($attrs + ['workspace_id' => $ws->id, 'name' => 'Clientes del plan', 'kind' => 'static']));
}

function rulesMember(Segment $segment, Contact $contact): void
{
    DB::table('segment_memberships')->insert(['segment_id' => $segment->id, 'contact_id' => $contact->id, 'workspace_id' => $contact->workspace_id, 'entered_at' => now()]);
}

function rulesAppointment(Workspace $ws, BookingService $service, Contact $contact, string $at, string $status = 'booked'): Appointment
{
    $start = CarbonImmutable::parse($at, 'America/Bogota')->utc();

    return bookingIn($ws, fn () => Appointment::query()->create(['workspace_id' => $ws->id, 'contact_id' => $contact->id, 'service_id' => $service->id, 'starts_at' => $start,
        'ends_at' => $start->addMinutes(60), 'status' => $status, 'manage_token' => str_repeat('a', 20).random_int(1000000000, 9999999999).random_int(1000000000, 9999999999)]));
}
