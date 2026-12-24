<?php

use App\Domain\Cases\CaseDesk;
use App\Domain\Cases\Models\SupportCase;
use App\Domain\Cases\Support\CaseLink;
use App\Domain\Commerce\Models\Order;
use App\Domain\Contacts\Models\Contact;
use App\Domain\Sites\Models\Site;
use Illuminate\Support\Facades\Cache;
use Tests\Feature\Messaging\Support\MessagingFixtures;

require_once __DIR__.'/ApiHelpers.php';
require_once __DIR__.'/../Cases/CaseFixtures.php';

uses(MessagingFixtures::class);

/*
 * Los casos desde otro sistema (0.94.0, docs/api-publica.md §7): se leen con lo que el cliente también ve, nunca con una nota del equipo, y se
 * crean por la única puerta (`CaseDesk`). Repetir la llamada es un solo caso.
 */

beforeEach(function () {
    apiEntitlements();
    casSetup($this);
    [$this->token] = apiToken($this->ws, ['cases:read', 'cases:write', 'contacts:pii']);
    $this->create = fn (array $data = [], array $headers = [], ?string $token = null) => $this->postJson('/api/v1/cases',
        $data + ['contact_id' => $this->contact->publicId(), 'kind' => 'claim', 'what' => 'El pedido llegó con la tapa rota.'], apiHeaders($token ?? $this->token, $headers));
    $this->read = fn (string $path = '', ?string $token = null) => $this->getJson('/api/v1/cases'.$path, apiHeaders($token ?? $this->token));
    $this->cases = fn (): int => SupportCase::withoutWorkspaceScope()->count();
    $this->order = fn (?Contact $of = null, string $number = '5012'): Order => casIn($this, fn () => Order::query()->create(['workspace_id' => $this->ws->id, 'site_id' => Site::query()->value('id'), 'external_id' => '9'.$number, 'number' => $number,
        'contact_id' => ($of ?? $this->contact)->id, 'status' => 'completed', 'is_paid' => true, 'currency' => 'COP', 'total' => '95000.00', 'created_at' => now()->subDays(3), 'updated_at' => now(), 'projected_at' => now()]));
});

it('crea un caso con su número y su fecha límite, sin escribirle a la persona', function () {
    $order = ($this->order)();
    $data = ($this->create)(['subject' => 'Llegó roto', 'order_id' => $order->publicId(), 'received_at' => '2026-12-30T15:00:00-05:00'])->assertCreated()->assertJsonPath('created', true)->json('data');
    $case = SupportCase::withoutWorkspaceScope()->sole();

    expect($data)->toMatchArray(['id' => $case->publicId(), 'number' => 1001, 'kind' => 'claim', 'status' => 'received', 'waiting_on' => null, 'subject' => 'Llegó roto', 'what' => 'El pedido llegó con la tapa rota.',
        'contact_id' => $this->contact->publicId(), 'order_id' => $order->publicId(), 'conversation_id' => null, 'via' => 'api', 'assigned_to' => null, 'answer' => null, 'on_time' => null, 'reopened' => 0,
        'url' => casIn($this, fn () => CaseLink::url($this->ws, $case))])
        ->and($data['received_at'])->toBe('2026-12-30T20:00:00+00:00') // el plazo se cuenta desde que lo dijo
        ->and($case->due_at->setTimezone('America/Bogota')->toDateString())->toBe('2027-01-22') // 15 días hábiles, sin los festivos
        ->and($case->known)->toBeTrue()->and($case->news_at)->not->toBeNull() // entra como nuevo para el equipo
        ->and($this->mailer->dispatched)->toBe([]);
});

it('con «notify» le llega a la persona como cuando lo abre el equipo, y dice por dónde', function () {
    ($this->create)(['notify' => true])->assertCreated()->assertJsonPath('notified_by', 'email');

    expect($this->mailer->dispatched)->toHaveCount(1)->and($this->mailer->dispatched[0]->contactId)->toBe($this->contact->id)->and(casTexts($this)[0])->toContain('1001');
});

it('con un correo o un teléfono crea a la persona o encuentra a la que ya está', function () {
    $data = ['contact_id' => null, 'email' => 'nueva@ejemplo.com', 'first_name' => 'Lucía'];
    $id = ($this->create)($data)->assertCreated()->json('data.contact_id');
    expect(casIn($this, fn () => Contact::findByPublicId($id))->first_name)->toBe('Lucía');
    ($this->create)(['contact_id' => null, 'email' => 'NUEVA@ejemplo.com', 'what' => 'No me llegó la factura.'])->assertCreated()->assertJsonPath('data.contact_id', $id);
    ($this->create)(['contact_id' => null, 'phone' => '12'])->assertUnprocessable()->assertJsonPath('error.fields.email.0', 'Escribe un correo o un WhatsApp válido.');
    ($this->create)(['contact_id' => null, 'email' => 'nueva@ejemplo.com', 'site_id' => 'st_01JD0000000000000000000000'])->assertUnprocessable()->assertJsonPath('error.code', 'no_site');
});

it('desde un chat, es de quien escribe y queda unido a ese chat', function () {
    $chat = casChat($this);
    ($this->create)(['contact_id' => null, 'conversation_id' => $chat->publicId()])->assertCreated()
        ->assertJsonPath('data.contact_id', $this->contact->publicId())->assertJsonPath('data.conversation_id', $chat->publicId());
});

it('el número del pedido que dio la persona lo une a su pedido; el de otra persona queda solo escrito', function () {
    $order = ($this->order)();
    ($this->order)(casPerson($this, 'Bruno', '+573009998877'), '7777');
    ($this->create)(['reference' => '5012'])->assertCreated()->assertJsonPath('data.order_id', $order->publicId())->assertJsonPath('data.reference', null);
    ($this->create)(['reference' => '7777', 'what' => 'Otra cosa'])->assertCreated()->assertJsonPath('data.order_id', null)->assertJsonPath('data.reference', '7777');
});

it('la misma clave es un solo caso, también después de las 24 horas', function () {
    $key = ['Idempotency-Key' => 'ticket-88'];
    $id = ($this->create)([], $key)->assertCreated()->json('data.id');
    ($this->create)([], $key)->assertCreated()->assertHeader('Idempotent-Replayed', 'true')->assertJsonPath('data.id', $id);
    Cache::flush();
    $this->travel(3)->days();
    ($this->create)([], $key)->assertOk()->assertJsonPath('created', false)->assertJsonPath('data.id', $id);

    expect(($this->cases)())->toBe(1);
});

it('sin clave, lo mismo de la misma persona en el día es el mismo caso', function () {
    $id = ($this->create)()->assertCreated()->json('data.id');
    ($this->create)(['what' => "  El pedido llegó\ncon la TAPA rota. "])->assertOk()->assertJsonPath('created', false)->assertJsonPath('data.id', $id);
    ($this->create)(['kind' => 'return'])->assertCreated(); // pide otra cosa
    ($this->create)(['contact_id' => casPerson($this, 'Bruno', '+573009998877')->publicId()])->assertCreated(); // es de otra persona
    expect(($this->cases)())->toBe(3);

    casDo($this, fn (CaseDesk $d) => $d->resolve(SupportCase::findByPublicId($id), 'Te mandamos otro.', tell: false));
    ($this->create)()->assertCreated(); // el de antes ya se respondió: le volvió a pasar
    $this->travel(25)->hours();
    ($this->create)()->assertCreated();
    expect(($this->cases)())->toBe(5);
});

it('dos pedidos distintos con las mismas palabras son dos casos', function () {
    ($this->create)(['order_id' => ($this->order)()->publicId()])->assertCreated();
    ($this->create)(['order_id' => ($this->order)(number: '5013')->publicId()])->assertCreated();
    expect(($this->cases)())->toBe(2);
});

it('al tope de una persona en el día no crea más y dice por qué', function () {
    config(['igr-public.cases.api_per_person_per_day' => 2, 'igr-public.cases.api_per_workspace_per_day' => 3]);
    foreach (['Uno', 'Dos'] as $what) {
        ($this->create)(['what' => $what])->assertCreated();
    }
    $full = ($this->create)(['what' => 'Tres'])->assertStatus(429)->assertJsonPath('error.code', 'too_many_cases');
    expect($full->json('error.message'))->toContain('via')->and((int) $full->headers->get('Retry-After'))->toBeGreaterThan(80000);
    ($this->create)(['what' => 'Dos'])->assertOk(); // repetir uno que ya está no cuenta

    $bruno = casPerson($this, 'Bruno', '+573009998877')->publicId();
    ($this->create)(['contact_id' => $bruno])->assertCreated();
    ($this->create)(['contact_id' => $bruno, 'what' => 'Otro'])->assertStatus(429); // el del negocio
    $this->travel(25)->hours();
    ($this->create)(['what' => 'Tres'])->assertCreated();
});

it('dice qué está mal sin crear nada', function (array $data, string $field) {
    $data = array_map(fn ($v) => match ($v) {
        'pedido ajeno' => ($this->order)(casPerson($this, 'Bruno', '+573009998877'))->publicId(),
        'chat ajeno' => casChat($this, casPerson($this, 'Bruno', '+573009998877'))->publicId(),
        default => $v,
    }, $data);
    $errors = ($this->create)($data)->assertUnprocessable()->assertJsonPath('error.code', 'validation_failed')->json('error.fields');

    expect(array_keys($errors))->toContain($field)->and(($this->cases)())->toBe(0);
})->with([
    'un tipo que no existe' => [['kind' => 'otro'], 'kind'],
    'sin decir qué pasó' => [['what' => '   '], 'what'],
    'sin decir de quién' => [['contact_id' => null], 'contact_id'],
    'alguien que no existe' => [['contact_id' => 'ct_01JD0000000000000000000000'], 'contact_id'],
    'el pedido de otra persona' => [['order_id' => 'pedido ajeno'], 'order_id'],
    'una cita que no existe' => [['appointment_id' => 'ap_01JD0000000000000000000000'], 'appointment_id'],
    'el chat de otra persona' => [['conversation_id' => 'chat ajeno'], 'conversation_id'],
    'una fecha que no ha llegado' => [['received_at' => '2027-02-01'], 'received_at'],
]);

it('un tipo que el negocio no usa lo dice', function () {
    casSettings($this, ['kinds' => ['suggestion' => ['on' => false]]]);
    ($this->create)(['kind' => 'suggestion'])->assertUnprocessable()->assertJsonPath('error.fields.kind.0', fn (string $why) => str_contains($why, 'no usa ese tipo'));
});

it('lee un caso con su historia y su respuesta, nunca con una nota del equipo ni quién la escribió', function () {
    $case = casOpen($this);
    casDo($this, fn (CaseDesk $d) => $d->note($case, 'Ojo: ya reclamó tres veces este mes.', userId: $this->owner->id));
    casDo($this, fn (CaseDesk $d) => $d->assign($case, $this->owner->id, userId: $this->owner->id));
    casDo($this, fn (CaseDesk $d) => $d->tell($case, 'Mañana lo recogemos.', userId: $this->owner->id));
    casDo($this, fn (CaseDesk $d) => $d->add($case, 'customer', 'Les dejo la factura.'));
    casDo($this, fn (CaseDesk $d) => $d->resolve($case, 'Te mandamos otro sin costo.', userId: $this->owner->id));
    $res = ($this->read)('/'.$case->publicId())->assertOk();

    expect($res->json('data'))->toMatchArray(['number' => 1001, 'status' => 'resolved', 'answer' => 'Te mandamos otro sin costo.', 'on_time' => true, 'business_days' => 0, 'assigned_to' => $this->owner->publicId()])
        ->and(array_map(fn (array $s) => [$s['kind'], $s['by'], $s['text']], $res->json('data.history')))->toBe([
            ['opened', 'team', null], ['reviewing', 'team', null], ['told', 'team', 'Mañana lo recogemos.'], ['added', 'customer', 'Les dejo la factura.'], ['resolved', 'team', 'Te mandamos otro sin costo.'],
        ])
        ->and($res->getContent())->not->toContain('reclam\u00f3')->not->toContain('tres veces')->not->toContain('assigned"');
    ($this->read)('/case_01JD0000000000000000000000')->assertNotFound()->assertJsonPath('error.code', 'not_found');
});

it('sin permiso para datos personales, tapa correos y teléfonos y no da el enlace de su página', function () {
    [$plain] = apiToken($this->ws, ['cases:read']);
    $case = casOpen($this, ['what' => 'Escríbanme a luz@ejemplo.com o al 300 555 1234', 'subject' => 'De luz@ejemplo.com']);
    casDo($this, fn (CaseDesk $d) => $d->resolve($case, 'Ya te escribimos a luz@ejemplo.com'));
    foreach (['', '/'.$case->publicId()] as $path) {
        $body = ($this->read)($path, $plain)->assertOk()->getContent();
        expect($body)->not->toContain('luz@ejemplo.com')->not->toContain('555 1234')->and(json_decode($body, true)['data'][0]['url'] ?? json_decode($body, true)['data']['url'] ?? null)->toBeNull();
    }
    expect(($this->read)()->json('data.0'))->toMatchArray(['what' => 'Escríbanme a luz@ejemplo.com o al 300 555 1234', 'url' => casIn($this, fn () => CaseLink::url($this->ws, $case))]);
});

it('la lista trae lo más nuevo primero y se filtra por estado, tipo, persona, número y lo que cambió', function () {
    $bruno = casPerson($this, 'Bruno', '+573009998877');
    $first = casOpen($this);
    $this->travel(2)->hours();
    $second = casOpen($this, ['kind' => 'request', 'contact' => $bruno]);
    $third = casOpen($this, ['kind' => 'return']);
    casDo($this, fn (CaseDesk $d) => $d->wait($second, 'customer'));
    casDo($this, fn (CaseDesk $d) => $d->resolve($third, 'Ya quedó.'));
    $ids = fn (string $query): array => ($this->read)($query)->assertOk()->json('data.*.id');

    expect($ids(''))->toBe([$third->publicId(), $second->publicId(), $first->publicId()])
        ->and($ids('?status=open'))->toBe([$second->publicId(), $first->publicId()])
        ->and($ids('?status=waiting'))->toBe([$second->publicId()])
        ->and($ids('?kind=claim'))->toBe([$first->publicId()])
        ->and($ids('?contact_id='.$bruno->publicId()))->toBe([$second->publicId()])
        ->and($ids('?number=1003'))->toBe([$third->publicId()])
        ->and($ids('?updated_since='.urlencode(now()->subHour()->toIso8601String())))->toBe([$third->publicId(), $second->publicId()])
        ->and(($this->read)('?limit=2')->json('next_cursor'))->not->toBeNull()
        ->and(($this->read)()->json('data.0'))->not->toHaveKey('history');
    ($this->read)('?status=cerrado')->assertUnprocessable();

    // La persona agrega dos cosas antes de que el equipo las mire: las dos veces cuenta como cambiado.
    foreach (['Les dejo la factura.', 'Y otra foto.'] as $more) {
        $this->travel(1)->hours();
        casDo($this, fn (CaseDesk $d) => $d->add($first, 'customer', $more));
        expect($ids('?updated_since='.urlencode(now()->subMinute()->toIso8601String())))->toBe([$first->publicId()]);
    }
});

it('cada cosa pide su permiso', function () {
    $case = casOpen($this);
    [$reads] = apiToken($this->ws, ['cases:read']);
    [$writes] = apiToken($this->ws, ['cases:write']);
    [$other] = apiToken($this->ws, ['contacts:read', 'conversations:read']);
    ($this->create)([], [], $reads)->assertForbidden()->assertJsonPath('error.code', 'missing_scope');
    ($this->read)('', $writes)->assertForbidden();
    ($this->read)('/'.$case->publicId(), $other)->assertForbidden();
    ($this->create)([], [], $writes)->assertCreated()->assertJsonPath('data.url', null);
});
