<?php

use App\Domain\Bookings\Models\Appointment;
use App\Domain\Bookings\Models\BookingService;
use App\Domain\Bookings\Models\BookingStaff;
use App\Domain\Messaging\Models\ChannelAccount;
use App\Domain\Messaging\Models\Conversation;
use App\Domain\Messaging\Models\Message;
use App\Domain\Services\Leads\Models\Lead;
use App\Domain\Workspaces\Enums\WorkspaceRole;
use App\Support\Tenancy\CurrentWorkspace;
use Carbon\CarbonImmutable;
use Illuminate\Support\Str;
use Tests\Feature\Flows\Support\FlowFixtures;

/*
 * «Hoy» con lo que escribió el cliente (0.27.0, K3): el último mensaje recortado, la persona para «Abrir chat» y
 * «Llamar», las citas de hoy sin confirmar y quien no asistió ayer.
 */
uses(FlowFixtures::class);

beforeEach(function () {
    $this->flowWorld();
    // Jueves 10 de diciembre de 2026, 10:00 en Bogotá.
    $this->travelTo(CarbonImmutable::parse('2026-12-10 10:00:00', 'America/Bogota'));
    $this->in = fn (callable $fn) => app(CurrentWorkspace::class)->run($this->ws, $fn);
    $this->seller = $this->addMember($this->ws, WorkspaceRole::Agent);
    $this->otherSeller = $this->addMember($this->ws, WorkspaceRole::Agent);
    $this->wa = ($this->in)(fn () => ChannelAccount::query()->where('channel', 'whatsapp')->firstOrFail());
    $this->today = "/api/w/{$this->ws->publicId()}/leads/today";
});

function todayInbound($test, $contact, string $text, CarbonImmutable $at): void
{
    ($test->in)(function () use ($test, $contact, $text, $at) {
        $c = Conversation::query()->firstOrCreate(['contact_id' => $contact->id, 'channel_account_id' => $test->wa->id], [
            'workspace_id' => $test->ws->id, 'status' => 'open', 'window_expires_at' => $at->addDay(), 'last_inbound_at' => $at,
            'last_message_at' => $at, 'awaiting_since' => $at, 'opened_at' => $at,
        ]);
        Message::query()->forceCreate(['workspace_id' => $test->ws->id, 'contact_id' => $contact->id, 'channel_account_id' => $test->wa->id, 'channel' => 'whatsapp',
            'provider' => 'meta_cloud', 'provider_message_id' => 'wamid.'.Str::random(8), 'direction' => 'in', 'kind' => 'service', 'source_type' => 'inbox', 'status' => 'received',
            'payload' => ['text' => $text], 'conversation_id' => $c->id, 'created_at' => $at]);
    });
}

/** @param array<string, mixed> $attrs */
function todayAppointment($test, $contact, array $attrs): Appointment
{
    return ($test->in)(function () use ($test, $contact, $attrs) {
        $service = BookingService::query()->firstOrCreate(['slug' => 'valoracion'], ['workspace_id' => $test->ws->id, 'name' => 'Valoración inicial', 'duration_min' => 60,
            'buffer_min' => 0, 'price' => '80000', 'location' => 'onsite', 'min_notice_hours' => 2, 'max_days_ahead' => 60, 'active' => true]);
        $starts = $attrs['starts_at'];

        return Appointment::query()->create($attrs + ['workspace_id' => $test->ws->id, 'contact_id' => $contact->id, 'service_id' => $service->id,
            'ends_at' => $starts->addHour(), 'channel' => 'page', 'manage_token' => Str::random(40)]);
    });
}

it('dice lo último que escribió el cliente, recortado, con la persona para abrir el chat y llamar', function () {
    $lead = ($this->in)(fn () => Lead::query()->create(['workspace_id' => $this->ws->id, 'contact_id' => $this->contact->id, 'stage' => 'new', 'stage_changed_at' => now(),
        'origin' => 'form', 'service' => 'Pintura', 'score' => 30, 'temperature' => 'warm', 'score_reasons' => [], 'last_activity_at' => now()]));
    todayInbound($this, $this->contact, 'Hola, quería saber el precio', CarbonImmutable::now()->subHours(6));
    todayInbound($this, $this->contact, "¿Tienen   disponibilidad\npara pintar el sábado? ".str_repeat('Es una casa de dos pisos. ', 12), CarbonImmutable::now()->subHours(2));

    $res = $this->actingAs($this->owner)->getJson($this->today)->assertOk();
    $item = $res->json('items.0');
    expect($item['kind'])->toBe('reply')
        ->and($item['lead']['id'])->toBe($lead->publicId())
        ->and($item['contact'])->toBe(['id' => $this->contact->publicId(), 'name' => $this->contact->displayName(), 'phone' => '+573001234567'])
        ->and($item['last_message']['text'])->toStartWith('¿Tienen disponibilidad para pintar el sábado?')
        ->and(mb_strlen($item['last_message']['text']))->toBe(160)
        ->and($item['last_message']['text'])->toEndWith('…')
        ->and($item['last_message']['channel'])->toBe('whatsapp')
        ->and($item['appointment'])->toBeNull();
});

it('suma las citas de hoy sin confirmar y quien no asistió ayer, de quien las atiende', function () {
    $staff = ($this->in)(fn () => BookingStaff::query()->create(['workspace_id' => $this->ws->id, 'user_id' => $this->seller->id, 'name' => 'Laura Gómez',
        'timezone' => 'America/Bogota', 'active' => true]));
    $marta = $this->flowContact('marta@ejemplo.com', '+573005550002');
    $pedro = $this->flowContact('pedro@ejemplo.com', '+573005550003');
    $sara = $this->flowContact('sara@ejemplo.com', '+573005550004');
    $now = CarbonImmutable::now();
    $later = todayAppointment($this, $marta, ['staff_id' => $staff->id, 'status' => 'booked', 'starts_at' => $now->addHours(5)]);
    todayAppointment($this, $sara, ['staff_id' => $staff->id, 'status' => 'confirmed', 'starts_at' => $now->addHours(3)]);      // ya confirmó
    todayAppointment($this, $sara, ['staff_id' => $staff->id, 'status' => 'booked', 'starts_at' => $now->subHour()]);           // ya pasó
    todayAppointment($this, $sara, ['staff_id' => $staff->id, 'status' => 'booked', 'starts_at' => $now->addDay()]);            // mañana
    $missed = todayAppointment($this, $pedro, ['staff_id' => $staff->id, 'status' => 'no_show', 'starts_at' => $now->subDay()->setTime(9, 0)]);
    todayAppointment($this, $sara, ['status' => 'no_show', 'starts_at' => $now->subDays(2)]);                                     // antier
    todayInbound($this, $pedro, 'Perdón, se me complicó', $now->subHours(20));

    $all = $this->actingAs($this->owner)->getJson($this->today)->assertOk();
    expect(collect($all->json('items'))->pluck('kind')->all())->toBe(['confirm_booking', 'no_show'])
        ->and($all->json('counts'))->toMatchArray(['confirm_booking' => 1, 'no_show' => 1])
        ->and($all->json('items.0.appointment'))->toMatchArray(['id' => $later->publicId(), 'status' => 'booked', 'service' => 'Valoración inicial', 'staff' => 'Laura Gómez'])
        ->and($all->json('items.0.contact.phone'))->toBe('+573005550002')
        ->and($all->json('items.0.lead'))->toBeNull()
        ->and($all->json('items.1.appointment.id'))->toBe($missed->publicId())
        ->and($all->json('items.1.last_message.text'))->toBe('Perdón, se me complicó');

    // Quien atiende las citas las ve; otro vendedor no, ni puede marcarlas.
    $mine = $this->actingAs($this->seller)->getJson($this->today)->assertOk();
    expect(collect($mine->json('items'))->pluck('kind')->all())->toBe(['confirm_booking', 'no_show']);
    $this->actingAs($this->otherSeller)->getJson($this->today)->assertOk()->assertJsonCount(0, 'items');
    $key = $mine->json('items.0.key');
    $this->actingAs($this->otherSeller)->postJson($this->today.'/done', ['key' => $key])->assertNotFound();

    // Una cita no tiene mensaje sugerido; se marca hecha y no vuelve.
    $this->actingAs($this->seller)->postJson($this->today.'/suggest', ['key' => $key])->assertOk()->assertJsonPath('reach.reason', 'no_lead');
    $this->actingAs($this->seller)->postJson($this->today.'/send', ['key' => $key, 'text' => 'Hola', 'client_id' => (string) Str::uuid()])->assertStatus(422);
    $this->actingAs($this->seller)->postJson($this->today.'/done', ['key' => $key])->assertOk();
    expect(collect($this->actingAs($this->seller)->getJson($this->today)->json('items'))->pluck('kind')->all())->toBe(['no_show']);

    // Sin persona de la agenda ni dueño del lead, la cita es «sin asignar».
    ($this->in)(fn () => Appointment::query()->whereKey($missed->id)->update(['staff_id' => null]));
    expect(collect($this->actingAs($this->owner)->getJson($this->today.'?owner=none')->json('items'))->pluck('kind')->all())->toBe(['no_show']);
});
