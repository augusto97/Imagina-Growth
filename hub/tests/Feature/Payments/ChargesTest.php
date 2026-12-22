<?php

use App\Domain\Bookings\Models\Appointment;
use App\Domain\Bookings\Models\BookingHold;
use App\Domain\Bookings\Models\BookingService;
use App\Domain\Consent\Models\ContactConsent;
use App\Domain\Contacts\Models\Contact;
use App\Domain\Identity\IdentityResolver;
use App\Domain\Inbox\Models\ConversationEvent;
use App\Domain\Messaging\Models\Conversation;
use App\Domain\Messaging\Models\Message;
use App\Domain\Payments\Models\PaymentAccount;
use App\Domain\Payments\Models\PaymentLink;
use App\Domain\Payments\Queries\ChargeList;
use App\Domain\Services\Leads\Models\Lead;
use App\Domain\Services\Leads\Support\Pipelines;
use App\Domain\Workspaces\Enums\WorkspaceRole;
use App\Domain\Workspaces\Models\AuditLog;
use App\Support\Pii\BlindIndex;
use App\Support\Tenancy\CurrentWorkspace;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Tests\Feature\Messaging\Support\MessagingFixtures;

uses(MessagingFixtures::class);

/*
 * La pantalla «Cobros» (0.81.0, modulos.md M11): todos los enlaces con sus totales por moneda, cada quien los suyos, buscar
 * por persona o valor, el archivo, «Ya lo revisé» y «Recordar» (por SendPolicy, una vez por enlace y por día).
 */

beforeEach(function () {
    $this->setUpMessaging();
    // Un jueves a las 10 de la mañana: dentro del horario legal de Colombia.
    $this->travelTo(CarbonImmutable::parse('2026-12-10 10:00:00', 'America/Bogota'));
    $this->ws->forceFill(['currency' => 'COP'])->save();
    $this->in = fn (callable $fn) => app(CurrentWorkspace::class)->run($this->ws, $fn);
    $this->api = "/api/w/{$this->ws->publicId()}/payments/links";
    Http::fake(['https://graph.test/*' => fn () => Http::response(['messages' => [['id' => 'wamid.OUT'.Str::random(6)]]])]);
    $this->gateway = ($this->in)(fn () => PaymentAccount::query()->create(['workspace_id' => $this->ws->id, 'provider' => 'mercadopago', 'name' => 'MP', 'mode' => 'production', 'currency' => 'COP',
        'country' => 'CO', 'is_default' => true, 'status' => 'active', 'config' => ['access_token' => 'x'], 'external_id' => '1']));
    $this->link = fn (array $more = []) => ($this->in)(fn () => PaymentLink::query()->forceCreate($more + ['workspace_id' => $this->ws->id, 'payment_account_id' => $this->gateway->id, 'provider' => 'mercadopago',
        'contact_id' => $this->contact->id, 'kind' => 'payment', 'concept' => 'Asesoría', 'amount' => '80000.00', 'currency' => 'COP', 'status' => 'pending', 'created_via' => 'inbox',
        'url' => 'https://www.mercadopago.com.co/checkout/v1/redirect?pref_id=1', 'expires_at' => now()->addDays(2), 'created_at' => now()->subHours(5)]));
    $this->chat = fn (array $more = []) => ($this->in)(fn () => Conversation::query()->forceCreate($more + ['workspace_id' => $this->ws->id, 'channel_account_id' => $this->wa->id, 'contact_id' => $this->contact->id,
        'status' => 'open', 'last_inbound_at' => now()->subHours(3), 'last_message_at' => now()->subHours(3), 'window_expires_at' => now()->addHours(21)]));
    $this->remind = fn (PaymentLink $link, $user = null) => $this->actingAs($user ?? $this->owner)->postJson("{$this->api}/{$link->publicId()}/remind");
});

it('lista todos los cobros por estado con sus totales, sin mezclar monedas, y dice quién lo mandó y de qué es', function () {
    $chat = ($this->chat)();
    $sent = ($this->link)(['created_by' => $this->owner->id, 'conversation_id' => $chat->id]);
    $ai = ($this->link)(['created_via' => 'ai', 'concept' => 'Curso', 'amount' => '120000.00', 'received_amount' => '100000.00', 'review_reason' => 'short']);
    ($this->link)(['status' => 'paid', 'paid_at' => now()->subDay(), 'paid_amount' => '80000.00', 'created_via' => 'api']);
    ($this->link)(['status' => 'paid', 'paid_at' => now()->subDay(), 'paid_amount' => '50.00', 'amount' => '50.00', 'currency' => 'USD']);
    // De hace más de un año, pero lo pagaron ayer: cuenta por la fecha del pago.
    ($this->link)(['status' => 'paid', 'paid_at' => now()->subDay(), 'paid_amount' => '10000.00', 'amount' => '10000.00', 'created_at' => now()->subDays(400)]);
    ($this->link)(['status' => 'expired', 'created_at' => now()->subDays(200)]);
    ($this->link)(['status' => 'refunded', 'paid_amount' => '80000.00']);

    $page = $this->actingAs($this->owner)->getJson($this->api)->assertOk();
    expect(array_column($page->json('data'), 'id'))->toBe([$ai->publicId(), $sent->publicId()])
        ->and($page->json('data.0'))->toMatchArray(['sent_by' => ['kind' => 'ai', 'name' => null], 'review' => 'short', 'received_amount' => '100000.00', 'missing_amount' => '20000.00'])
        ->and($page->json('data.1'))->toMatchArray(['sent_by' => ['kind' => 'user', 'name' => $this->owner->name], 'conversation_id' => $chat->publicId(), 'remind_blocked' => null])
        ->and($page->json('totals.pending'))->toBe(['count' => 2, 'amounts' => [['currency' => 'COP', 'amount' => '100000.00']]])
        ->and($page->json('totals.review'))->toBe(['count' => 1, 'amounts' => [['currency' => 'COP', 'amount' => '20000.00']]])
        ->and($page->json('totals.paid'))->toBe(['count' => 3, 'amounts' => [['currency' => 'COP', 'amount' => '90000.00'], ['currency' => 'USD', 'amount' => '50.00']]])
        ->and($page->json('totals.expired.count'))->toBe(0)
        ->and($page->json('totals.refunded.count'))->toBe(1);
    $this->getJson("{$this->api}?state=expired&days=365")->assertOk()->assertJsonCount(1, 'data');
    $this->getJson("{$this->api}?state=review")->assertOk()->assertJsonPath('data.0.id', $ai->publicId())->assertJsonCount(1, 'data');
    $this->getJson("{$this->api}?state=otro")->assertStatus(422);
});

it('un enlace de una cita lleva a la cita, y la reserva en línea dice que la persona la hizo sola', function () {
    [$hold, $appointment] = ($this->in)(function () {
        $service = BookingService::query()->create(['workspace_id' => $this->ws->id, 'name' => 'Consulta', 'slug' => 'consulta', 'duration_min' => 30, 'price' => 80000, 'active' => true]);
        $hold = BookingHold::query()->forceCreate(['workspace_id' => $this->ws->id, 'contact_id' => $this->contact->id, 'service_id' => $service->id, 'starts_at' => now()->addDays(3), 'ends_at' => now()->addDays(3)->addMinutes(30),
            'status' => 'held', 'price' => 80000, 'currency' => 'COP', 'channel' => 'web', 'pay_until' => now()->addMinutes(30), 'held_until' => now()->addMinutes(40)]);
        $appointment = Appointment::query()->forceCreate(['workspace_id' => $this->ws->id, 'contact_id' => $this->contact->id, 'service_id' => $service->id, 'starts_at' => now()->addDays(4), 'ends_at' => now()->addDays(4)->addMinutes(30),
            'status' => 'confirmed', 'channel' => 'web']);

        return [$hold, $appointment];
    });
    ($this->link)(['created_via' => 'booking', 'booking_id' => $hold->id]);
    ($this->link)(['created_via' => 'booking', 'booking_id' => $appointment->id, 'status' => 'paid', 'paid_at' => now(), 'paid_amount' => '80000.00']);
    $held = $this->actingAs($this->owner)->getJson($this->api)->assertOk()->json('data.0');
    expect($held['origin'])->toBe('booking')->and($held['sent_by'])->toBe(['kind' => 'booking', 'name' => null])
        ->and($held['booking'])->toMatchArray(['appointment_id' => null, 'date' => '2026-12-13'])->and($held['remind_blocked'])->toBe('no_chat');
    $booked = $this->getJson("{$this->api}?state=paid")->assertOk()->json('data.0');
    expect($booked['booking'])->toMatchArray(['appointment_id' => $appointment->publicId(), 'date' => '2026-12-14']);
});

it('busca por la persona, por lo que se cobra o por el valor escrito con puntos', function () {
    $other = ($this->in)(fn () => Contact::query()->create(['workspace_id' => $this->ws->id, 'first_name' => 'Beatriz', 'last_name' => 'Lozano', 'country' => 'CO', 'phone' => '+573009998877',
        'phone_bidx' => BlindIndex::phone($this->ws->id, '+573009998877'), 'name_prefix_bidx' => IdentityResolver::namePrefixes($this->ws->id, 'Beatriz Lozano')]));
    $hers = ($this->link)(['contact_id' => $other->id, 'concept' => 'Logo 50% final', 'amount' => '150000.00']);
    $his = ($this->link)(['amount' => '1500.00']);
    $ids = fn (string $q): array => array_column($this->actingAs($this->owner)->getJson("{$this->api}?q=".urlencode($q))->assertOk()->json('data'), 'id');
    expect($ids('Beatriz'))->toBe([$hers->publicId()])
        ->and($ids('300 999 8877'))->toBe([$hers->publicId()])
        ->and($ids('$ 150.000'))->toBe([$hers->publicId()])
        ->and($ids('150000'))->toBe([$hers->publicId()])
        ->and($ids('1.500'))->toBe([$his->publicId()])
        ->and($ids('50% final'))->toBe([$hers->publicId()])
        ->and($ids('nadie'))->toBe([])
        ->and($this->getJson("{$this->api}?q=Beatriz")->json('totals.pending'))->toBe(['count' => 1, 'amounts' => [['currency' => 'COP', 'amount' => '150000.00']]]);
});

it('lee el valor como lo escribe la gente', function (string $raw, ?string $amount) {
    expect(ChargeList::amount($raw))->toBe($amount);
})->with([['150.000', '150000.00'], ['$1.250.000,50', '1250000.50'], ['99.90', '99.90'], ['99,9', '99.90'], ['1,250,000', '1250000.00'], ['Ana', null], ['+57 300', null], ['', null]]);

it('un asesor solo ve sus cobros: los que creó, los de sus chats y los de sus leads; otro negocio no ve nada', function () {
    $agent = $this->addMember($this->ws, WorkspaceRole::Agent, true);
    $chat = ($this->chat)(['assignee_id' => $agent->id]);
    $lead = ($this->in)(function () use ($agent) {
        $pipeline = Pipelines::default($this->ws->id);

        return Lead::query()->create(['workspace_id' => $this->ws->id, 'pipeline_id' => $pipeline->id, 'contact_id' => $this->contact->id, 'stage' => Pipelines::firstOpen($pipeline), 'origin' => 'whatsapp', 'score' => 40,
            'temperature' => 'warm', 'score_reasons' => [], 'source' => [], 'last_activity_at' => now(), 'owner_id' => $agent->id]);
    });
    $mine = [($this->link)(['created_by' => $agent->id]), ($this->link)(['conversation_id' => $chat->id]), ($this->link)(['lead_id' => $lead->id])];
    $foreign = ($this->link)(['created_by' => $this->owner->id, 'amount' => '999.00']);

    $page = $this->actingAs($agent)->getJson($this->api)->assertOk();
    expect(collect($page->json('data'))->pluck('id')->sort()->values()->all())->toBe(collect($mine)->map->publicId()->sort()->values()->all())
        ->and($page->json('totals.pending'))->toBe(['count' => 3, 'amounts' => [['currency' => 'COP', 'amount' => '240000.00']]]);
    ($this->remind)($foreign, $agent)->assertNotFound();
    $this->postJson("{$this->api}/{$foreign->publicId()}/reviewed")->assertNotFound();
    $this->get("{$this->api}/export")->assertForbidden();

    $this->actingAs($this->addMember($this->ws, WorkspaceRole::Viewer, true))->getJson($this->api)->assertForbidden();
    $otherOwner = $this->userWith2fa();
    $otherWs = $this->workspaceFor($otherOwner, 'Otro negocio');
    $this->actingAs($otherOwner)->getJson("/api/w/{$otherWs->publicId()}/payments/links?state=all")->assertOk()->assertJsonCount(0, 'data');
    $this->postJson("/api/w/{$otherWs->publicId()}/payments/links/{$foreign->publicId()}/remind")->assertNotFound();
});

it('descarga la lista con los filtros de la pantalla y queda en la auditoría', function () {
    ($this->link)(['concept' => '=HYPERLINK("x")', 'created_by' => $this->owner->id, 'received_amount' => '30000.00', 'review_reason' => 'short']);
    ($this->link)(['status' => 'paid', 'paid_at' => now(), 'paid_amount' => '80000.00', 'concept' => 'Pagado']);
    $csv = $this->actingAs($this->owner)->get("{$this->api}/export?state=pending")->assertOk()->streamedContent();
    $rows = array_map(fn ($l) => str_getcsv($l, ',', '"', ''), array_filter(explode("\n", trim($csv))));
    expect($rows)->toHaveCount(2)
        ->and(array_combine(array_map(fn ($h) => ltrim($h, "\xEF\xBB\xBF"), $rows[0]), $rows[1]))->toMatchArray(['estado' => 'Pendiente', 'concepto' => '\'=HYPERLINK("x")', 'valor' => '80000.00', 'moneda' => 'COP',
            'recibido' => '30000.00', 'falta' => '50000.00', 'lo_mando' => $this->owner->name, 'por_revisar' => 'Pagó menos'])
        ->and(($this->in)(fn () => AuditLog::query()->where('action', 'payments.links_exported')->sole()->changes))->toMatchArray(['count' => 1, 'state' => 'pending']);
});

it('«Recordar» manda el enlace por el chat una vez al día y no apaga la espera del cliente', function () {
    $waiting = now()->subHours(3)->startOfSecond();
    $chat = ($this->chat)(['awaiting_since' => $waiting]);
    $link = ($this->link)(['conversation_id' => $chat->id]);
    $res = ($this->remind)($link)->assertOk();
    expect($res->json('data.remind_blocked'))->toBe('already_today');
    $message = ($this->in)(fn () => Message::query()->where('conversation_id', $chat->id)->where('direction', 'out')->sole());
    expect((string) data_get($message->payload, 'text'))->toContain('Te recuerdo el pago de Asesoría')->toContain('80.000')->toContain('Lo puedes hacer aquí:')
        ->and(data_get($message->payload, 'sell.link'))->toBe($link->id)
        ->and(($this->in)(fn () => ConversationEvent::query()->where('conversation_id', $chat->id)->where('kind', 'message')->sole()->actor))->toBe($this->owner->id)
        ->and($chat->fresh()?->awaiting_since?->equalTo($waiting))->toBeTrue()
        ->and(($this->in)(fn () => AuditLog::query()->where('action', 'payments.link_reminded')->count()))->toBe(1);

    ($this->remind)($link)->assertStatus(422)->assertJsonPath('reason', 'already_today');
    $this->travel(1)->days();
    ($this->in)(fn () => $chat->forceFill(['last_inbound_at' => now()->subHour(), 'window_expires_at' => now()->addHours(23)])->save());
    ($this->remind)($link)->assertOk();
});

it('«Recordar» no le escribe a quien se dio de baja, fuera del horario legal ni con la ventana de 24 horas cerrada', function () {
    $chat = ($this->chat)();
    $link = ($this->link)(['conversation_id' => $chat->id]);
    // Un domingo no se le puede cobrar a nadie en Colombia: dice desde cuándo sí.
    $this->travelTo(CarbonImmutable::parse('2026-12-13 10:00:00', 'America/Bogota'));
    ($this->in)(fn () => $chat->forceFill(['last_inbound_at' => now()->subHour(), 'window_expires_at' => now()->addHours(23)])->save());
    $link->forceFill(['expires_at' => now()->addDays(5)])->save();
    $res = ($this->remind)($link)->assertStatus(409);
    expect($res->json('message'))->toContain('Domingo')->toContain('desde el lunes 14 de diciembre');

    $this->travelTo(CarbonImmutable::parse('2026-12-14 10:00:00', 'America/Bogota'));
    ($this->in)(fn () => $chat->forceFill(['last_inbound_at' => now()->subDays(2), 'window_expires_at' => now()->subDay()])->save());
    ($this->remind)($link)->assertStatus(422)->assertJsonPath('reason', 'outside_24h_window');

    ($this->in)(function () use ($chat) {
        $chat->forceFill(['last_inbound_at' => now()->subHour(), 'window_expires_at' => now()->addHours(23)])->save();
        ContactConsent::query()->updateOrCreate(['contact_id' => $this->contact->id, 'channel' => 'whatsapp'], ['workspace_id' => $this->ws->id, 'status' => 'revoked', 'revoked_at' => now(), 'source' => 'test']);
    });
    ($this->remind)($link)->assertStatus(422)->assertJsonPath('reason', 'unsubscribed');
    expect(($this->in)(fn () => Message::query()->where('direction', 'out')->count()))->toBe(0)->and($link->fresh()?->reminded_at)->toBeNull();
});

it('por un WhatsApp no oficial, pasadas 24 horas el recordatorio cumple las reglas de un mensaje comercial', function () {
    ($this->in)(fn () => $this->wa->forceFill(['provider' => 'zender', 'config' => ['base_url' => 'https://zender.test', 'secret' => 'x', 'account' => '1']])->save());
    $chat = ($this->chat)(['last_inbound_at' => now()->subDays(2), 'last_message_at' => now()->subDays(2), 'window_expires_at' => null]);
    $link = ($this->link)(['conversation_id' => $chat->id]);
    ($this->in)(fn () => ContactConsent::query()->where('contact_id', $this->contact->id)->where('channel', 'whatsapp')->delete());
    ($this->remind)($link)->assertStatus(422)->assertJsonPath('reason', 'no_consent');
    // Si acaba de escribir, el recordatorio es parte de la conversación.
    ($this->in)(fn () => $chat->forceFill(['last_inbound_at' => now()->subHour()])->save());
    ($this->remind)($link)->assertOk();
});

it('no recuerda un pago en proceso, uno al que ya le llegó una parte, uno sin chat ni uno que ya no está pendiente', function () {
    ($this->remind)(($this->link)())->assertStatus(422)->assertJsonPath('reason', 'no_chat');
    ($this->chat)();
    ($this->remind)(($this->link)(['processing_at' => now()]))->assertStatus(422)->assertJsonPath('reason', 'in_process');
    ($this->remind)(($this->link)(['review_reason' => 'short', 'received_amount' => '10.00']))->assertStatus(422)->assertJsonPath('reason', 'paid_part');
    // Ya lo revisaron: sigue debiendo solo lo que falta, y el recordatorio pide el valor completo.
    ($this->remind)(($this->link)(['received_amount' => '10.00']))->assertStatus(422)->assertJsonPath('reason', 'paid_part');
    ($this->remind)(($this->link)(['status' => 'expired']))->assertStatus(422)->assertJsonPath('reason', 'not_pending');
    ($this->remind)(($this->link)(['expires_at' => now()->subMinute()]))->assertStatus(422)->assertJsonPath('reason', 'not_pending');
});

it('«Ya lo revisé» lo saca de «Por revisar» y deja anotado lo que llegó', function () {
    $link = ($this->link)(['review_reason' => 'short', 'received_amount' => '30000.00']);
    $this->actingAs($this->owner)->postJson("{$this->api}/{$link->publicId()}/reviewed")->assertOk()->assertJsonPath('data.review', null)->assertJsonPath('data.received_amount', '30000.00');
    $this->getJson("{$this->api}?state=review")->assertOk()->assertJsonCount(0, 'data');
    expect(($this->in)(fn () => AuditLog::query()->where('action', 'payments.link_reviewed')->sole()->changes))->toMatchArray(['reason' => 'short']);
});
