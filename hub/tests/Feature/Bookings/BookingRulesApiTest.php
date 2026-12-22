<?php

use App\Domain\Bookings\Models\BookingAccessLink;
use App\Domain\Bookings\Models\BookingService;
use App\Domain\Messaging\Data\DispatchResult;
use App\Domain\Messaging\Models\ChannelAccount;
use App\Domain\Messaging\Models\Conversation;
use App\Domain\Messaging\Testing\FakeMessageDispatcher;
use App\Domain\Workspaces\Enums\WorkspaceRole;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

require_once __DIR__.'/BookingRulesFixtures.php';

/*
 * Las reglas de un servicio en el panel (0.79.0, docs/diseno/acciones-chat-citas-pago.md §3.1 y §11): guardarlas con sus
 * avisos, «Probar con una persona» y los enlaces personales.
 */

beforeEach(function () {
    $this->useIngestInfrastructure();
    $this->travelTo(CarbonImmutable::parse('2026-12-15 09:00', 'America/Bogota'));
    $this->owner = $this->userWith2fa();
    $this->ws = $this->workspaceFor($this->owner);
    $this->ws->forceFill(['timezone' => 'America/Bogota', 'country' => 'CO', 'currency' => 'COP'])->save();
    $this->fake = FakeMessageDispatcher::install();
    $this->base = "/api/w/{$this->ws->publicId()}/bookings";
    $this->carlos = bookingContact($this->ws, ['first_name' => 'Carlos', 'last_name' => 'Pérez', 'email' => 'carlos@example.com', 'tags' => ['Plan de soporte']]);
});

it('un servicio nuevo nace abierto, en la página y el chat, y sin pago', function () {
    $this->actingAs($this->owner)->postJson("{$this->base}/services", ['name' => 'Asesoría', 'price' => 80000])->assertCreated()->assertJson([
        'access' => 'public', 'access_rule' => null, 'on_page' => true, 'on_chat' => true, 'offer_when' => null, 'max_per_contact' => null, 'max_per_contact_days' => null,
        'payment_mode' => 'none', 'hold_minutes' => 30, 'free_rule' => null, 'payment_account_id' => null, 'refund_hours' => 24, 'issue' => null,
    ]);
    // Las direcciones de la página que no son de un servicio no se le dan a ninguno.
    $this->postJson("{$this->base}/services", ['name' => 'Mi enlace'])->assertCreated()->assertJsonPath('slug', 'mi-enlace-servicio');
});

it('guarda para quién es, dónde, cuántas veces y cómo se paga', function () {
    $group = rulesSegment($this->ws);
    $account = rulesAccount($this->ws);
    $service = bookingService($this->ws);
    $rule = ['tags' => ['Plan de soporte', ' plan de SOPORTE ', ''], 'segments' => [$group->publicId(), 'sg_01ARZ3NDEKTSV4RRFFQ69G5FAV']];

    $this->actingAs($this->owner)->patchJson("{$this->base}/services/{$service->publicId()}", [
        'access' => 'restricted', 'access_rule' => $rule, 'on_page' => false, 'on_chat' => true, 'offer_when' => '  Tiene un plan y necesita ayuda.  ',
        'max_per_contact' => 2, 'max_per_contact_days' => 30, 'payment_mode' => 'before', 'hold_minutes' => 60, 'payment_account_id' => $account->publicId(),
        'free_rule' => ['tags' => ['VIP'], 'segments' => []], 'refund_hours' => null,
    ])->assertOk()->assertJson([
        'access' => 'restricted', 'access_rule' => ['tags' => ['Plan de soporte'], 'segments' => [$group->publicId()]], 'on_page' => false, 'offer_when' => 'Tiene un plan y necesita ayuda.',
        'max_per_contact' => 2, 'max_per_contact_days' => 30, 'payment_mode' => 'before', 'hold_minutes' => 60, 'payment_account_id' => $account->publicId(),
        'free_rule' => ['tags' => ['VIP'], 'segments' => []], 'refund_hours' => null, 'issue' => null,
    ]);
    $this->getJson($this->base)->assertOk()->assertJsonPath('services.0.access_rule.tags', ['Plan de soporte']);

    // Un grupo en uso no se borra sin avisar dónde.
    $this->getJson("/api/w/{$this->ws->publicId()}/segments/{$group->publicId()}/usage")->assertOk()->assertJsonPath('data.0.kind', 'booking_service');
});

it('no deja cobrar si falta algo, ni restringirlo sin decir a quién', function () {
    $service = bookingService($this->ws, ['price' => null]);
    $url = "{$this->base}/services/{$service->publicId()}";
    $this->actingAs($this->owner);

    $this->patchJson($url, ['payment_mode' => 'before'])->assertUnprocessable()->assertJsonPath('errors.price.0', 'Pon un precio mayor que cero para cobrar esta cita.');
    $this->patchJson($url, ['payment_mode' => 'before', 'price' => 80000])->assertUnprocessable()
        ->assertJsonPath('errors.payment_mode.0', 'Conecta Mercado Pago o Wompi en Conexiones → Cobros para cobrar tus citas.');
    $wompi = rulesAccount($this->ws, ['provider' => 'wompi', 'is_default' => false]);
    $this->ws->forceFill(['currency' => 'USD'])->save();
    $this->patchJson($url, ['payment_mode' => 'before', 'price' => 80, 'payment_account_id' => $wompi->publicId()])->assertUnprocessable()
        ->assertJsonPath('errors.payment_account_id.0', 'Tu cuenta de Wompi cobra en COP y tus precios están en USD. Usa una cuenta en la misma moneda.');
    $this->patchJson($url, ['access' => 'restricted', 'access_rule' => ['tags' => [' '], 'segments' => []]])->assertUnprocessable()
        ->assertJsonPath('errors.access_rule.0', 'Elige al menos una etiqueta o un grupo.');
    $this->patchJson($url, ['hold_minutes' => 45])->assertUnprocessable();
    expect($service->refresh())->payment_mode->toBe('none')->access->toBe('public')->price->toBeNull();
});

it('con la cuenta desconectada el servicio sigue de pago, avisa y se puede seguir editando', function () {
    $account = rulesAccount($this->ws);
    $service = bookingService($this->ws, ['payment_mode' => 'before']);
    bookingIn($this->ws, fn () => $account->forceFill(['status' => 'disconnected'])->save());
    $this->actingAs($this->owner);

    $this->getJson($this->base)->assertOk()->assertJsonPath('services.0.issue', 'payment_off');
    $this->patchJson("{$this->base}/services/{$service->publicId()}", ['name' => 'Otro nombre', 'payment_mode' => 'before', 'price' => 90000])->assertOk()
        ->assertJsonPath('payment_mode', 'before')->assertJsonPath('issue', 'payment_off');
    $this->patchJson("{$this->base}/services/{$service->publicId()}", ['price' => 0])->assertUnprocessable();
});

it('dice qué puede agendar una persona y por qué', function () {
    rulesAccount($this->ws);
    bookingService($this->ws, ['name' => '1 Soporte de tu plan', 'slug' => 'plan', 'access' => 'restricted', 'access_rule' => ['tags' => ['plan de soporte']]]);
    $advice = bookingService($this->ws, ['name' => '2 Asesoría', 'slug' => 'asesoria', 'max_per_contact' => 1]);
    bookingService($this->ws, ['name' => '3 Horas', 'slug' => 'horas', 'payment_mode' => 'before']);
    bookingService($this->ws, ['name' => '4 Otro', 'slug' => 'otro', 'active' => false]);
    rulesAppointment($this->ws, $advice, $this->carlos, '2026-12-12 10:00', 'completed');

    $rows = $this->actingAs($this->owner)->getJson("{$this->base}/services/for/{$this->carlos->publicId()}")->assertOk()->json('data');
    expect(array_map(fn ($r) => [$r['decision']['allowed'], $r['decision']['reason'], $r['decision']['payment'], $r['decision']['because'], $r['last_at']], $rows))->toBe([
        [true, null, 'none', 'plan de soporte', null],
        [false, 'max_reached', 'none', null, '2026-12-12T15:00:00Z'],
        [true, null, 'before', null, null],
    ])->and($rows[2]['decision']['amount'])->toBe('80000.00');

    // Solo quien puede ver a esa persona.
    $this->actingAs($this->addMember($this->ws, WorkspaceRole::Viewer))->getJson("{$this->base}/services/for/{$this->carlos->publicId()}")->assertForbidden();
    $agent = $this->addMember($this->ws, WorkspaceRole::Agent);
    $this->actingAs($agent)->getJson("{$this->base}/services/for/{$this->carlos->publicId()}")->assertNotFound();
});

it('crea un enlace personal, lo manda al correo guardado y lo anula, sin dejar el enlace en ninguna parte', function () {
    $this->actingAs($this->owner);
    $link = $this->postJson("{$this->base}/access-links", ['contact' => $this->carlos->publicId(), 'via' => 'email'])->assertCreated()->assertJsonPath('sent_via', 'email')->json();
    preg_match('#/reservar/mi/([A-Za-z0-9]{40})$#', $link['url'], $m);
    expect($m)->toHaveCount(2)->and($this->fake->dispatched)->toHaveCount(1)
        ->and($this->fake->dispatched[0]->contactId)->toBe($this->carlos->id)->and($this->fake->dispatched[0]->to)->toBeNull()
        ->and($this->fake->dispatched[0]->context['text'])->toContain($link['url'], 'Hola, Carlos.', 'jueves 14 de enero')
        ->and($this->fake->dispatched[0]->context['html'])->toContain($link['url']);

    $row = (array) DB::table('booking_access_links')->sole();
    expect($row['token_hash'])->toBe(hash('sha256', $m[1]))->and(json_encode($row))->not->toContain($m[1])
        ->and(json_encode(DB::table('audit_logs')->get()))->not->toContain($m[1])->toContain('booking_access_link.created');

    $this->getJson("{$this->base}/services/for/{$this->carlos->publicId()}")->assertOk()->assertJsonPath('links.0.id', $link['id'])->assertDontSee($m[1]);
    $this->deleteJson("{$this->base}/access-links/{$link['id']}")->assertNoContent();
    expect(bookingIn($this->ws, fn () => BookingAccessLink::query()->sole()->isUsable()))->toBeFalse()
        ->and(DB::table('audit_logs')->where('action', 'booking_access_link.revoked')->count())->toBe(1);
    $this->getJson("{$this->base}/services/for/{$this->carlos->publicId()}")->assertJsonCount(0, 'links');
});

it('lo manda por el chat de esa persona; si no sale, queda para copiar', function () {
    [$chat, $other] = bookingIn($this->ws, function () {
        $account = ChannelAccount::query()->create(['workspace_id' => $this->ws->id, 'channel' => 'whatsapp', 'provider' => 'imagina_whats', 'display_name' => 'Ventas', 'status' => 'active', 'is_default' => true]);
        $make = fn ($contact) => Conversation::query()->create(['workspace_id' => $this->ws->id, 'contact_id' => $contact->id, 'channel_account_id' => $account->id, 'status' => 'open',
            'window_expires_at' => now()->addHours(5), 'last_inbound_at' => now()]);

        return [$make($this->carlos), $make(bookingContact($this->ws, ['email' => 'otra@example.com', 'phone' => '+573009990000']))];
    });
    $this->actingAs($this->owner);
    $body = ['contact' => $this->carlos->publicId(), 'via' => 'chat', 'conversation' => $chat->publicId()];

    $url = $this->postJson("{$this->base}/access-links", $body)->assertCreated()->assertJsonPath('sent_via', 'chat')->json('url');
    expect($this->fake->dispatched[0]->context['text'])->toContain($url);

    // El enlace de una persona nunca sale por el chat de otra.
    $this->postJson("{$this->base}/access-links", ['conversation' => $other->publicId()] + $body)->assertNotFound();
    $this->postJson("{$this->base}/access-links", ['contact' => $this->carlos->publicId(), 'via' => 'chat'])->assertUnprocessable();

    $this->fake->respondWith(fn () => DispatchResult::denied('window_closed'));
    $this->postJson("{$this->base}/access-links", $body)->assertCreated()->assertJsonPath('sent_via', null);
    expect(count($this->fake->dispatched))->toBe(1);
});

it('un negocio no toca las reglas ni los enlaces de otro', function () {
    $stranger = $this->userWith2fa();
    $theirs = $this->workspaceFor($stranger);
    [$link] = bookingAccessLink($this->ws, $this->carlos);
    $service = bookingService($this->ws);
    $account = rulesAccount($this->ws);
    $mine = bookingService($theirs, ['slug' => 'mio']);
    $base = "/api/w/{$theirs->publicId()}/bookings";
    $this->actingAs($stranger);

    $this->deleteJson("{$base}/access-links/{$link->publicId()}")->assertNotFound();
    $this->postJson("{$base}/access-links", ['contact' => $this->carlos->publicId()])->assertNotFound();
    $this->getJson("{$base}/services/for/{$this->carlos->publicId()}")->assertNotFound();
    $this->patchJson("{$base}/services/{$service->publicId()}", ['access' => 'public'])->assertNotFound();
    $this->patchJson("{$base}/services/{$mine->publicId()}", ['payment_mode' => 'before', 'payment_account_id' => $account->publicId()])->assertUnprocessable();
    expect(bookingIn($theirs, fn () => BookingService::query()->sole()->payment_mode))->toBe('none');
});
