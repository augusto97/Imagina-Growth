<?php

use App\Domain\Bookings\Models\Appointment;
use App\Domain\Contacts\Models\Contact;
use App\Domain\Contacts\Models\ContactIdentity;
use App\Domain\Inbox\Premium\ChatRecap;
use App\Domain\Inbox\Premium\ContactHighlights;
use App\Domain\Inbox\Premium\ContactRecap;
use App\Domain\Inbox\Push\FakePushNotifier;
use App\Domain\Inbox\Push\PushMessage;
use App\Domain\Inbox\Support\ChatInstructions;
use App\Domain\Inbox\Support\InboxAlerts;
use App\Domain\Intelligence\Ai\Features\Summaries\ProfileSummary;
use App\Domain\Intelligence\Ai\Testing\FakeAiGateway;
use App\Domain\Messaging\Models\ChannelAccount;
use App\Domain\Messaging\Models\Conversation;
use App\Domain\Messaging\Models\Message;
use App\Domain\Services\Leads\Models\Lead;
use App\Domain\Workspaces\Enums\WorkspaceRole;
use App\Support\Pii\BlindIndex;
use App\Support\Tenancy\CurrentWorkspace;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Broadcast;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

require_once __DIR__.'/../Bookings/BookingFixtures.php';

/*
 * Bandeja y perfil premium (0.19.0, competencia-experiencia.md §3; inteligencia.md §6.16): «Mejorar» sin cifras ni
 * enlaces nuevos, resumen de los chats largos o retomados, datos del contacto propuestos desde el chat y las notas de voz
 * (nada se guarda sin «Guardar», nunca documentos), destacados y resumen de 3 líneas iguales en el chat y en el perfil,
 * «Deshacer» que no pisa el cambio de otra persona, botones del aviso push y el canal de presencia.
 */

beforeEach(function () {
    $this->travelTo(CarbonImmutable::parse('2026-12-02 15:00:00', 'UTC'));
    Cache::flush();
    $this->owner = $this->userWith2fa();
    $this->ws = $this->workspaceFor($this->owner);
    $this->api = "/api/w/{$this->ws->publicId()}";
    $this->in = fn (callable $fn) => app(CurrentWorkspace::class)->run($this->ws, $fn);
    $this->account = ($this->in)(fn () => ChannelAccount::query()->create(['workspace_id' => $this->ws->id, 'channel' => 'whatsapp', 'provider' => 'meta_cloud',
        'display_name' => 'WA', 'status' => 'active', 'external_id' => '1001', 'config' => ['phone_number_id' => '1001', 'access_token' => 'EAAG-prueba']]));
    $this->contact = ($this->in)(fn () => Contact::query()->create(['workspace_id' => $this->ws->id, 'first_name' => 'Laura', 'phone' => '+573001112233']));
    $this->conversation = ($this->in)(fn () => Conversation::query()->create(['workspace_id' => $this->ws->id, 'contact_id' => $this->contact->id,
        'channel_account_id' => $this->account->id, 'status' => 'open', 'ai_mode' => 'off', 'window_expires_at' => now()->addHours(20), 'last_inbound_at' => now()]));
    $this->chat = "{$this->api}/inbox/conversations/{$this->conversation->publicId()}";
    $this->ai = FakeAiGateway::install();
});

/** @param array<string, mixed> $payload */
function premiumMessage($test, string $direction, string $text, ?CarbonImmutable $at = null, array $payload = []): Message
{
    return ($test->in)(function () use ($test, $direction, $text, $at, $payload) {
        $m = Message::query()->create([
            'workspace_id' => $test->ws->id, 'contact_id' => $test->contact->id, 'channel_account_id' => $test->account->id, 'channel' => 'whatsapp', 'provider' => 'meta_cloud',
            'provider_message_id' => 'wamid.'.Str::random(12), 'direction' => $direction, 'kind' => 'service', 'source_type' => 'inbox',
            'status' => $direction === 'in' ? 'received' : 'sent', 'payload' => $payload + ['type' => 'text', 'text' => $text], 'conversation_id' => $test->conversation->id,
        ]);
        if ($at !== null) {
            $m->forceFill(['created_at' => $at])->save();
        }

        return $m;
    });
}

function premiumOtherWorkspace($test): array
{
    $other = $test->userWith2fa();
    $ws = $test->workspaceFor($other);

    return [$other, $ws];
}

// --- «Mejorar» en el editor (#21) ---

it('«Mejorar» reescribe sin cambiar cifras ni enlaces, con el último mensaje del cliente sin teléfono', function () {
    premiumMessage($this, 'in', 'Hola, ¿cuánto vale el galón? mi número es 3001112233');
    $this->ai->replyJson(['texto' => '¡Hola! El galón está en $141.000 y lo ves aquí: https://tienda.co/p/azul 😊']);

    $res = $this->actingAs($this->owner)->postJson("{$this->chat}/improve", ['text' => 'el galon vale $141.000 https://tienda.co/p/azul', 'mode' => 'closer'])->assertOk();
    $request = $this->ai->requests[0]['request'];
    expect($res->json('text'))->toContain('$141.000')->toContain('https://tienda.co/p/azul')
        ->and($request->feature)->toBe('inbox_rewrite')
        ->and($request->system)->toContain('más cercano')
        ->and(json_encode($request->messages, JSON_UNESCAPED_UNICODE))->toContain('cuánto vale el galón')->not->toContain('3001112233');
});

it('«Mejorar» pide una vez que arregle una cifra inventada o un enlace perdido y, si sigue mal, no propone nada', function () {
    $this->ai->replyJson(['texto' => 'Vale $150.000, te llega mañana.'])
        ->replyJson(['texto' => 'Vale $141.000, te llega mañana: https://tienda.co/p/azul']);
    $ok = $this->actingAs($this->owner)->postJson("{$this->chat}/improve", ['text' => 'vale $141.000 llega mañana https://tienda.co/p/azul', 'mode' => 'shorter'])->assertOk();
    expect($ok->json('text'))->toContain('$141.000')->and($this->ai->requests)->toHaveCount(2)
        ->and(json_encode($this->ai->requests[1]['request']->messages, JSON_UNESCAPED_UNICODE))->toContain('150.000');

    $this->ai->replyJson(['texto' => 'Vale $99.000.'])->replyJson(['texto' => 'Vale $99.000, de verdad.']);
    $this->actingAs($this->owner)->postJson("{$this->chat}/improve", ['text' => 'vale $141.000', 'mode' => 'fix'])
        ->assertStatus(422)->assertJsonPath('message', fn ($m) => str_contains($m, 'sin cambiar los datos'));
    $this->ai->enabled = false;
    $this->actingAs($this->owner)->postJson("{$this->chat}/improve", ['text' => 'hola', 'mode' => 'fix'])->assertStatus(503);
    $this->actingAs($this->owner)->postJson("{$this->chat}/improve", ['text' => 'hola', 'mode' => 'poeta'])->assertStatus(422);
});

it('«Mejorar», el resumen y los datos propuestos son solo de quien ve el chat', function () {
    $agent = $this->addMember($this->ws, WorkspaceRole::Agent);
    [$stranger] = premiumOtherWorkspace($this);
    foreach ([['postJson', 'improve'], ['getJson', 'recap'], ['getJson', 'contact-suggestions'], ['getJson', 'highlights'], ['getJson', 'contact-recap'], ['postJson', 'undo']] as [$method, $path]) {
        $body = $path === 'improve' ? ['text' => 'hola', 'mode' => 'fix'] : [];
        // Un agente solo ve sus chats; otro espacio de trabajo no lo ve.
        $this->actingAs($agent)->{$method}("{$this->chat}/{$path}", $body)->assertNotFound();
        expect($this->actingAs($stranger)->{$method}("{$this->chat}/{$path}", $body)->status())->toBeIn([403, 404]);
    }
    ($this->in)(fn () => $this->conversation->forceFill(['assignee_id' => $agent->id])->save());
    $this->actingAs($agent)->getJson("{$this->chat}/recap")->assertOk();
});

// --- Resumen al abrir un chat largo o retomado ---

it('resume un chat de 30 mensajes una vez por último mensaje, y uno corto no', function () {
    for ($i = 1; $i <= 29; $i++) {
        premiumMessage($this, $i % 2 ? 'in' : 'out', $i % 2 ? "Pregunta {$i} sobre la pintura" : 'Respuesta del negocio', CarbonImmutable::now()->subMinutes(60 - $i));
    }
    $short = $this->actingAs($this->owner)->getJson("{$this->chat}/recap")->assertOk();
    expect($short->json('eligible'))->toBeFalse()->and($short->json('recap'))->toBeNull()->and($this->ai->requests)->toBe([]);

    premiumMessage($this, 'in', 'Entonces quiero 2 galones de azul para el sábado');
    $this->ai->replyJson(['quiere' => 'Quiere 2 galones de pintura azul.', 'estado' => 'Falta confirmar la entrega del sábado.']);
    $long = $this->actingAs($this->owner)->getJson("{$this->chat}/recap")->assertOk();
    expect($long->json('eligible'))->toBeTrue()->and($long->json('reason'))->toBe('long')->and($long->json('messages'))->toBe(30)
        ->and($long->json('recap.wants'))->toBe('Quiere 2 galones de pintura azul.')
        ->and($this->ai->requests[0]['request']->feature)->toBe('inbox_recap');

    // En caché hasta que llegue otro mensaje.
    $this->actingAs($this->owner)->getJson("{$this->chat}/recap")->assertOk();
    expect($this->ai->requests)->toHaveCount(1);
    premiumMessage($this, 'in', '¿Me confirmas?');
    $this->ai->replyJson(['quiere' => 'Quiere 2 galones.', 'estado' => 'Espera confirmación.']);
    expect($this->actingAs($this->owner)->getJson("{$this->chat}/recap")->json('recap.status'))->toBe('Espera confirmación.')
        ->and($this->ai->requests)->toHaveCount(2);
});

it('resume un chat retomado después de horas y no muestra un resumen con cifras que no se dijeron', function () {
    for ($i = 1; $i <= 9; $i++) {
        premiumMessage($this, $i % 2 ? 'in' : 'out', $i % 2 ? 'Hola, busco brochas' : 'Claro, tenemos', CarbonImmutable::now()->subHours(9)->addMinutes($i));
    }
    premiumMessage($this, 'in', 'Hola de nuevo, ¿siguen las brochas?');
    expect(($this->in)(fn () => ChatRecap::eligibility($this->conversation)))->toMatchArray(['eligible' => true, 'reason' => 'resumed', 'messages' => 10]);

    $this->ai->replyJson(['quiere' => 'Quiere 7 brochas.', 'estado' => 'Pagó $50.000.'])->replyJson(['quiere' => 'Quiere 7 brochas.', 'estado' => 'Pagó $50.000.']);
    $res = $this->actingAs($this->owner)->getJson("{$this->chat}/recap")->assertOk();
    expect($res->json('eligible'))->toBeTrue()->and($res->json('recap'))->toBeNull()->and($this->ai->requests)->toHaveCount(2);
});

// --- Datos propuestos desde el chat y las notas de voz (#26) ---

it('propone el correo que escribió el cliente sin IA y lo guarda cifrado con su índice ciego solo con «Guardar»', function () {
    premiumMessage($this, 'in', 'Listo, mi correo es Laura.Gomez@Correo.com para la factura');

    $list = $this->actingAs($this->owner)->getJson("{$this->chat}/contact-suggestions")->assertOk()->json('data');
    expect($list)->toHaveCount(1)->and($list[0])->toMatchArray(['field' => 'email', 'value' => 'laura.gomez@correo.com', 'source' => 'chat'])
        ->and($list[0]['quote'])->toContain('mi correo es')
        ->and($this->ai->requests)->toBe([])
        ->and($this->contact->fresh()->email)->toBeNull();

    $this->actingAs($this->owner)->postJson("{$this->chat}/contact-suggestions", ['field' => 'email', 'value' => 'otro@correo.com'])->assertStatus(422);
    $after = $this->actingAs($this->owner)->postJson("{$this->chat}/contact-suggestions", ['field' => 'email', 'value' => 'laura.gomez@correo.com'])->assertOk();
    $contact = $this->contact->fresh();
    $bidx = BlindIndex::email($this->ws->id, 'laura.gomez@correo.com');
    expect($after->json('data'))->toBe([])
        ->and($contact->email)->toBe('laura.gomez@correo.com')
        ->and($contact->email_bidx)->toBe($bidx)
        ->and(DB::table('contacts')->where('id', $contact->id)->value('email'))->not->toContain('laura')
        ->and(($this->in)(fn () => ContactIdentity::query()->where('type', 'email_hash')->where('value', $bidx)->value('contact_id')))->toBe($contact->id)
        ->and(DB::table('audit_logs')->where('action', 'contact.updated')->where('subject_id', $contact->id)->value('changes'))->toContain('inbox_suggestion');
});

it('no propone un correo que ya es de otro contacto', function () {
    ($this->in)(fn () => Contact::query()->create(['workspace_id' => $this->ws->id, 'first_name' => 'Otra', 'email' => 'compartido@correo.com',
        'email_bidx' => BlindIndex::email($this->ws->id, 'compartido@correo.com')]));
    premiumMessage($this, 'in', 'escríbeme a compartido@correo.com');

    expect($this->actingAs($this->owner)->getJson("{$this->chat}/contact-suggestions")->json('data'))->toBe([]);
});

it('con la IA propone nombre, ciudad, empresa y cumpleaños amarrados a la frase del cliente, también de una nota de voz, y nunca documentos', function () {
    premiumMessage($this, 'in', 'Hola, me llamo Laura Gómez y vivo en Manizales. Mi cédula es 1053789456');
    premiumMessage($this, 'in', '', null, ['type' => 'audio', 'transcript' => ['status' => 'done', 'text' => 'Trabajo en Pinturas del Café y mi cumpleaños es el 4 de julio de 1988']]);
    $this->ai->replyJson(['datos' => [
        ['campo' => 'nombre', 'valor' => 'Laura Gómez', 'frase' => 'me llamo Laura Gómez'],
        ['campo' => 'ciudad', 'valor' => 'Manizales', 'frase' => 'vivo en Manizales'],
        ['campo' => 'empresa', 'valor' => '1053789456', 'frase' => 'Mi cédula es 1053789456'],
        ['campo' => 'empresa', 'valor' => 'Pinturas del Café', 'frase' => 'Trabajo en Pinturas del Café'],
        ['campo' => 'cumpleaños', 'valor' => '1988-07-04', 'frase' => 'mi cumpleaños es el 4 de julio de 1988'],
    ]]);

    $list = collect($this->actingAs($this->owner)->getJson("{$this->chat}/contact-suggestions")->assertOk()->json('data'))->keyBy('field');
    $prompt = json_encode($this->ai->requests[0]['request']->messages, JSON_UNESCAPED_UNICODE);
    expect($list->keys()->sort()->values()->all())->toBe(['birthday', 'city', 'company', 'name'])
        ->and($list['name']['value'])->toBe('Laura Gómez')
        ->and($list['city'])->toMatchArray(['value' => 'Manizales', 'source' => 'chat'])
        ->and($list['company'])->toMatchArray(['value' => 'Pinturas del Café', 'source' => 'voice'])
        ->and($list['birthday'])->toMatchArray(['value' => '1988-07-04', 'source' => 'voice'])
        ->and($this->ai->requests[0]['request']->feature)->toBe('contact_fields')
        ->and($prompt)->toContain('(nota de voz)')
        // Nada se guardó todavía.
        ->and($this->contact->fresh()->city)->toBeNull()
        ->and($this->contact->fresh()->birthday)->toBeNull();

    // Una segunda apertura no vuelve a llamar a la IA (mismo último mensaje).
    $this->actingAs($this->owner)->getJson("{$this->chat}/contact-suggestions")->assertOk();
    expect($this->ai->requests)->toHaveCount(1);

    $this->actingAs($this->owner)->postJson("{$this->chat}/contact-suggestions", ['field' => 'name', 'value' => 'Laura Gómez'])->assertOk();
    $this->actingAs($this->owner)->postJson("{$this->chat}/contact-suggestions", ['field' => 'birthday', 'value' => '1988-07-04'])->assertOk();
    $this->actingAs($this->owner)->postJson("{$this->chat}/contact-suggestions", ['field' => 'company', 'value' => 'Pinturas del Café'])->assertOk();
    $left = $this->actingAs($this->owner)->postJson("{$this->chat}/contact-suggestions/dismiss", ['field' => 'city', 'value' => 'Manizales'])->assertOk()->json('data');
    $contact = $this->contact->fresh();
    expect($left)->toBe([])
        ->and([$contact->first_name, $contact->last_name])->toBe(['Laura', 'Gómez'])
        ->and($contact->birthday->toDateString())->toBe('1988-07-04')
        ->and($contact->custom_attributes['empresa'])->toBe('Pinturas del Café')
        ->and($contact->city)->toBeNull();
    // Descartado: no vuelve aunque llegue otro mensaje.
    premiumMessage($this, 'in', 'Gracias');
    expect($this->actingAs($this->owner)->getJson("{$this->chat}/contact-suggestions")->json('data'))->toBe([]);
});

it('sin pistas en lo que escribió el cliente no gasta una llamada a la IA', function () {
    premiumMessage($this, 'in', '¿Tienen pintura azul en galón?');
    expect($this->actingAs($this->owner)->getJson("{$this->chat}/contact-suggestions")->json('data'))->toBe([])
        ->and($this->ai->requests)->toBe([]);
});

// --- Destacados y resumen de 3 líneas (#27) ---

it('los destacados de una tienda y su resumen de 3 líneas son los mismos en el chat y en el perfil, con «Regenerar» limitado', function () {
    ($this->in)(fn () => $this->contact->forceFill(['orders_count' => 3, 'revenue_total_ws' => '450000', 'last_order_at' => now()->subDays(20),
        'churn_band' => 'medium', 'expected_next_order_at' => now()->addDays(10), 'points_balance' => 120, 'first_source' => ['channel' => 'paid_meta', 'utm_campaign' => 'navidad']])->save());

    $chat = $this->actingAs($this->owner)->getJson("{$this->chat}/highlights")->assertOk()->json();
    $profile = $this->actingAs($this->owner)->getJson("{$this->api}/contacts/{$this->contact->publicId()}/highlights")->assertOk()->json();
    $items = collect($chat['items'])->keyBy('key');
    expect($chat)->toBe($profile)->and($chat['kind'])->toBe('store')
        ->and($items->keys()->all())->toBe(['value', 'last_order', 'next_order', 'churn', 'loyalty', 'origin'])
        ->and($items['value']['value'])->toBe(['amount' => '450000', 'orders' => 3])
        ->and($items['last_order']['value']['days'])->toBe(20)
        ->and($items['origin']['value'])->toBe(['channel' => 'paid_meta', 'campaign' => 'navidad'])
        ->and(json_encode($chat))->not->toContain('3001112233');

    $this->ai->replyJson(['quien' => 'Laura compró 3 veces por $450.000.', 'ahora' => 'Su último pedido fue hace 20 días.', 'siguiente' => 'Recomiéndale algo nuevo.']);
    $recap = $this->actingAs($this->owner)->getJson("{$this->chat}/contact-recap")->assertOk()->json();
    expect($recap['lines'])->toHaveCount(3)->and($recap['source'])->toBe('ai')->and($recap['kind'])->toBe('store')->and($recap['ai'])->toBeTrue()
        ->and($this->actingAs($this->owner)->getJson("{$this->api}/contacts/{$this->contact->publicId()}/recap")->json('lines'))->toBe($recap['lines'])
        ->and($this->ai->requests)->toHaveCount(1);

    // «Regenerar» pide otra versión; una cifra que no está en los hechos deja las líneas sin IA.
    $this->ai->replyJson(['quien' => 'Gastó $900.000.', 'ahora' => 'x', 'siguiente' => 'y'])->replyJson(['quien' => 'Gastó $900.000.', 'ahora' => 'x', 'siguiente' => 'y']);
    $again = $this->actingAs($this->owner)->postJson("{$this->api}/contacts/{$this->contact->publicId()}/recap")->assertOk()->json();
    expect($again['source'])->toBe('fallback')->and($again['lines'])->toHaveCount(3)->and(implode(' ', $again['lines']))->not->toContain('900.000');
    for ($i = 0; $i < 5; $i++) {
        $this->ai->replyJson(['quien' => 'Laura compró 3 veces.', 'ahora' => 'Hace 20 días.', 'siguiente' => 'Escríbele.']);
        $this->actingAs($this->owner)->postJson("{$this->chat}/contact-recap")->assertOk();
    }
    $this->actingAs($this->owner)->postJson("{$this->chat}/contact-recap")->assertStatus(429);
});

it('los destacados de servicios muestran el lead, la próxima cita y el último contacto', function () {
    ($this->in)(fn () => Lead::query()->create(['workspace_id' => $this->ws->id, 'contact_id' => $this->contact->id, 'stage' => 'contacted', 'origin' => 'whatsapp',
        'score' => 80, 'temperature' => 'hot', 'value_ws' => '900000', 'service' => 'Diseño de sonrisa', 'score_reasons' => [], 'last_activity_at' => now()->subDays(2)]));
    $service = bookingService($this->ws);
    ($this->in)(fn () => Appointment::query()->create(['workspace_id' => $this->ws->id, 'contact_id' => $this->contact->id, 'service_id' => $service->id,
        'starts_at' => now()->addDays(2), 'ends_at' => now()->addDays(2)->addHour(), 'status' => 'confirmed', 'channel' => 'manual', 'manage_token' => Str::random(40)]));

    $res = $this->actingAs($this->owner)->getJson("{$this->api}/contacts/{$this->contact->publicId()}/highlights")->assertOk()->json();
    $items = collect($res['items'])->keyBy('key');
    expect($res['kind'])->toBe('services')
        ->and($items->keys()->all())->toBe(['lead_stage', 'lead_value', 'next_appointment', 'temperature', 'origin', 'last_contact'])
        ->and($items['lead_stage']['value'])->toMatchArray(['stage' => 'contacted', 'service' => 'Diseño de sonrisa', 'open' => true])
        ->and($items['lead_value']['value'])->toBe(['amount' => '900000'])
        ->and($items['next_appointment']['value']['status'])->toBe('confirmed')
        ->and($items['temperature']['value'])->toBe(['temperature' => 'hot', 'score' => 80]);

    // Sin IA, tres líneas con los mismos hechos.
    $this->ai->enabled = false;
    $recap = $this->actingAs($this->owner)->getJson("{$this->api}/contacts/{$this->contact->publicId()}/recap")->assertOk()->json();
    expect($recap['source'])->toBe('fallback')->and($recap['lines'])->toHaveCount(3)->and($recap['lines'][0])->toContain('Diseño de sonrisa')->and($recap['ai'])->toBeFalse();
});

it('los destacados de un contacto de otro espacio de trabajo no se ven', function () {
    [$stranger] = premiumOtherWorkspace($this);
    expect($this->actingAs($stranger)->getJson("{$this->api}/contacts/{$this->contact->publicId()}/highlights")->status())->toBeIn([403, 404])
        ->and($this->actingAs($stranger)->getJson("{$this->api}/contacts/{$this->contact->publicId()}/recap")->status())->toBeIn([403, 404]);
});

// --- «Deshacer» (#29) ---

it('deshacer vuelve atrás cerrar, asignar y devolver a la IA, y no pisa el cambio de otra persona', function () {
    $agent = $this->addMember($this->ws, WorkspaceRole::Agent);
    $this->actingAs($this->owner)->patchJson($this->chat, ['status' => 'closed'])->assertOk();
    $this->actingAs($this->owner)->postJson("{$this->chat}/undo", ['kind' => 'status', 'expect' => 'closed', 'restore' => 'open'])->assertOk()->assertJsonPath('status', 'open');

    // Alguien lo puso en espera mientras tanto: el «Deshacer» de cerrar no lo toca.
    $this->actingAs($this->owner)->patchJson($this->chat, ['status' => 'closed'])->assertOk();
    $this->actingAs($this->owner)->patchJson($this->chat, ['status' => 'pending'])->assertOk();
    $this->actingAs($this->owner)->postJson("{$this->chat}/undo", ['kind' => 'status', 'expect' => 'closed', 'restore' => 'open'])->assertStatus(409);
    expect($this->conversation->fresh()->status)->toBe('pending');

    $this->actingAs($this->owner)->postJson("{$this->chat}/assign", ['user_id' => $agent->publicId()])->assertOk();
    $this->actingAs($this->owner)->postJson("{$this->chat}/undo", ['kind' => 'assignee', 'expect' => $agent->publicId(), 'restore' => null])->assertOk();
    expect($this->conversation->fresh()->assignee_id)->toBeNull();

    $this->actingAs($this->owner)->patchJson($this->chat, ['ai_mode' => 'auto'])->assertOk();
    $this->actingAs($this->owner)->postJson("{$this->chat}/undo", ['kind' => 'ai_mode', 'expect' => 'auto', 'restore' => 'off'])->assertOk();
    expect($this->conversation->fresh()->ai_mode)->toBe('off');

    // Un agente no le devuelve el chat a otra persona.
    ($this->in)(fn () => $this->conversation->forceFill(['assignee_id' => $agent->id])->save());
    $this->actingAs($agent)->postJson("{$this->chat}/undo", ['kind' => 'assignee', 'expect' => $agent->publicId(), 'restore' => $this->owner->publicId()])->assertForbidden();
    $this->actingAs($this->owner)->postJson("{$this->chat}/undo", ['kind' => 'labels', 'expect' => null, 'restore' => null])->assertStatus(422);
});

it('deshacer un cierre devuelve las instrucciones para la IA que quitó el cierre, y solo esas', function () {
    $kept = $this->actingAs($this->owner)->postJson("{$this->chat}/notes", ['body' => 'No ofrezcas descuentos.', 'for_ai' => true])->assertCreated()->json('id');
    $removed = $this->actingAs($this->owner)->postJson("{$this->chat}/notes", ['body' => 'Ofrécele el envío express.', 'for_ai' => true])->assertCreated()->json('id');
    $this->actingAs($this->owner)->deleteJson("{$this->chat}/ai-instructions/{$removed}")->assertOk();
    $active = fn () => ($this->in)(fn () => ChatInstructions::texts($this->conversation->fresh()));
    expect($active())->toBe(['No ofrezcas descuentos.']);

    $this->actingAs($this->owner)->patchJson($this->chat, ['status' => 'closed'])->assertOk();
    expect($active())->toBe([]);
    $this->actingAs($this->owner)->postJson("{$this->chat}/undo", ['kind' => 'status', 'expect' => 'closed', 'restore' => 'open'])->assertOk();
    // Vuelve la que valía al cerrar; la que alguien quitó antes sigue quitada.
    expect($active())->toBe(['No ofrezcas descuentos.'])
        ->and($this->actingAs($this->owner)->getJson($this->chat)->json('ai_instructions'))->toHaveCount(1);

    // Cerrar y volver a abrir a mano (sin «Deshacer») no las devuelve: valen hasta que se cierra el chat.
    $this->actingAs($this->owner)->patchJson($this->chat, ['status' => 'closed'])->assertOk();
    $this->actingAs($this->owner)->patchJson($this->chat, ['status' => 'open'])->assertOk();
    expect($active())->toBe([]);

    // Si otra persona cambió el chat después del cierre, el «Deshacer» no hace nada (ni devuelve instrucciones).
    $this->actingAs($this->owner)->postJson("{$this->chat}/notes", ['body' => 'Llámala por su nombre.', 'for_ai' => true])->assertCreated();
    $this->actingAs($this->owner)->patchJson($this->chat, ['status' => 'closed'])->assertOk();
    $this->actingAs($this->owner)->patchJson($this->chat, ['status' => 'pending'])->assertOk();
    $this->actingAs($this->owner)->postJson("{$this->chat}/undo", ['kind' => 'status', 'expect' => 'closed', 'restore' => 'open'])->assertStatus(409);
    expect($active())->toBe([])->and($kept)->toBeString();
});

// --- Aviso push con botones (#24) y presencia (#23) ---

it('el aviso push de un mensaje nuevo trae «Tomar» y «Responder»', function () {
    $push = FakePushNotifier::install();
    ($this->in)(fn () => app(InboxAlerts::class)->inbound($this->ws, $this->conversation, $this->owner->id));

    expect($push->sent)->toHaveCount(1)
        ->and(array_column($push->sent[0]['actions'], 'action'))->toBe(['take', 'reply'])
        ->and(json_decode((new PushMessage('Ana', '/w/x/bandeja/cnv_1', 'Hola', 'chat-cnv_1', false, $push->sent[0]['actions']))->payload(), true))
        ->toEqual(['title' => 'Ana', 'body' => 'Hola', 'url' => '/w/x/bandeja/cnv_1', 'tag' => 'chat-cnv_1', 'ring' => false,
            'actions' => [['action' => 'take', 'title' => 'Tomar'], ['action' => 'reply', 'title' => 'Responder']]])
        ->and(json_decode((new PushMessage('Aviso', '/w/x'))->payload(), true))->toEqual(['title' => 'Aviso', 'url' => '/w/x', 'ring' => true]);
});

it('el canal de presencia de la bandeja es solo para quien la usa en ese espacio de trabajo y solo da id y nombre', function () {
    config([
        'broadcasting.default' => 'reverb',
        'broadcasting.connections.reverb.key' => 'igr-test-key',
        'broadcasting.connections.reverb.secret' => 'igr-test-secret',
        'broadcasting.connections.reverb.app_id' => 'igr-test',
    ]);
    Broadcast::forgetDrivers();
    require base_path('routes/channels.php');
    $channel = 'presence-workspace.'.$this->ws->publicId().'.inbox.presence';
    $auth = fn ($user) => $this->actingAs($user)->postJson('/api/broadcasting/auth', ['socket_id' => '1234.5678', 'channel_name' => $channel]);
    $agent = $this->addMember($this->ws, WorkspaceRole::Agent);
    $viewer = $this->addMember($this->ws, WorkspaceRole::Viewer);
    [$stranger] = premiumOtherWorkspace($this);

    $data = json_decode((string) $auth($agent)->assertOk()->json('channel_data'), true);
    expect($data['user_info'])->toBe(['id' => $agent->publicId(), 'name' => $agent->name]);
    $auth($this->owner)->assertOk();
    $auth($viewer)->assertForbidden();
    $auth($stranger)->assertForbidden();
});

it('el resumen sin IA dice hoy, ayer o hace N días, nunca «hace 0 días»', function () {
    $line = fn (int $days) => ContactRecap::template(['tipo' => 'servicios', 'dias_desde_el_ultimo_contacto' => $days], 'COP')[1];

    expect($line(0))->toBe('El último contacto fue hoy.')
        ->and($line(1))->toBe('El último contacto fue ayer.')
        ->and($line(9))->toBe('El último contacto fue hace 9 días.');
});

it('la próxima cita sale con el día del negocio y en palabras', function () {
    $this->travelTo('2026-12-22 15:00:00');
    // 7:00 p. m. del 30 en Bogotá: en UTC ya es 31.
    $facts = fn (string $at, string $tz = 'America/Bogota') => ContactHighlights::facts(['kind' => 'services', 'items' => [['key' => 'next_appointment', 'value' => ['starts_at' => $at, 'service' => 'Limpieza']]]], $tz);
    $line = fn (array $facts) => ContactRecap::template($facts, 'COP')[1];

    expect($facts('2026-12-31T00:00:00+00:00')['proxima_cita'])->toBe('2026-12-30')
        ->and($facts('2026-12-31T00:00:00+00:00', 'Europe/Madrid')['proxima_cita'])->toBe('2026-12-31')
        ->and($line($facts('2026-12-31T00:00:00+00:00')))->toBe('Tiene una cita el 30 de diciembre.')
        ->and($line($facts('2027-01-08T15:00:00+00:00')))->toBe('Tiene una cita el 8 de enero de 2027.')
        ->and($line(['tipo' => 'tienda', 'pedidos' => 3, 'proxima_compra_esperada' => '2027-02-01']))->toBe('Se espera su próxima compra cerca del 1 de febrero de 2027.');
});

/*
 * 0.26.1 (E15): «Última compra» cuenta días de calendario en la zona del negocio. Un pedido de ayer a las 8 de la noche,
 * visto hoy a las 10 de la mañana (Bogotá), es de ayer, no de hoy; y el resumen sin IA nunca dice «hace 0 días» ni
 * «hace 1 días».
 */
it('«Última compra» de ayer en la noche dice ayer, no hoy, y el resumen sin IA dice hoy, ayer o hace N días', function () {
    $this->ws->forceFill(['timezone' => 'America/Bogota'])->save();
    // Ahora: 2 de diciembre, 10:00 en Bogotá (15:00 UTC). La compra fue el 1 de diciembre a las 20:00 en Bogotá: hace 14 horas.
    $yesterday = CarbonImmutable::parse('2026-12-01 20:00:00', 'America/Bogota');
    ($this->in)(fn () => $this->contact->forceFill(['orders_count' => 2, 'revenue_total_ws' => '180000', 'last_order_at' => $yesterday])->save());

    $days = fn () => collect($this->actingAs($this->owner)->getJson("{$this->chat}/highlights")->assertOk()->json('items'))->keyBy('key')['last_order']['value']['days'];
    expect($days())->toBe(1)
        ->and(($this->in)(fn () => ProfileSummary::facts($this->ws->fresh(), $this->contact->fresh()))['dias_desde_ultimo_pedido'])->toBe(1);

    // Esta mañana a las 8:00 es hoy, y el 30 de noviembre a las 23:30 fue hace 2 días.
    ($this->in)(fn () => $this->contact->forceFill(['last_order_at' => CarbonImmutable::parse('2026-12-02 08:00:00', 'America/Bogota')])->save());
    expect($days())->toBe(0);
    ($this->in)(fn () => $this->contact->forceFill(['last_order_at' => CarbonImmutable::parse('2026-11-30 23:30:00', 'America/Bogota')])->save());
    expect($days())->toBe(2);

    $text = fn (int $d) => ProfileSummary::template(['nombre' => 'Laura', 'pedidos' => 2, 'gasto_total' => 180000, 'dias_desde_ultimo_pedido' => $d], 'COP');
    expect($text(0))->toEndWith('Su último pedido fue hoy.')
        ->and($text(1))->toEndWith('Su último pedido fue ayer.')
        ->and($text(2))->toEndWith('Su último pedido fue hace 2 días.')
        ->and($text(0).$text(1))->not->toContain('hace 0')->not->toContain('hace 1 día');
});
