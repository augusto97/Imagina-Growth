<?php

use App\Domain\SalesQuotes\Models\SalesQuote;
use App\Domain\Workspaces\Enums\WorkspaceRole;
use Illuminate\Support\Str;

require_once __DIR__.'/QuotePanelFixtures.php';

/*
 * La cotización en el panel (0.92.0, docs/diseno/venta-en-el-chat.md §2.1): hacerla desde el chat, el lead o el perfil, guardarla mientras se
 * escribe, que dos personas no se pisen, y ver lo que le va a cambiar al cliente antes de guardar.
 */

beforeEach(fn () => sqtSetup($this));

it('al abrir «Cotizar» dice para quién es, con qué empieza y si quedó una a medias', function () {
    sqtSettings($this, ['taxes' => 'added', 'tax_rate' => '19']);
    $chat = paidChat($this, $this->ana);
    $start = sqpCall($this, 'GET', 'start?chat='.$chat->publicId())->assertOk()
        ->assertJsonPath('person.id', $this->ana->publicId())->assertJsonPath('chat.id', $chat->publicId())->assertJsonPath('currency', 'COP')
        ->assertJsonPath('defaults.taxes', 'added')->assertJsonPath('defaults.tax_rate', '19.00')->assertJsonPath('defaults.valid_days', 15)
        ->assertJsonPath('draft', null)->assertJsonPath('templates', []);
    expect($start->json('person.name'))->toContain('Ana');

    // La que mandó deja recordados el anticipo, las condiciones y los días; la que dejó a medias vuelve a salir.
    sqtSent($this, ['valid_days' => 8]);
    $draft = sqpMade($this, ['title' => 'Pintar el patio']);
    sqpCall($this, 'POST', '', ['template' => true, 'from' => $draft['id'], 'title' => 'Pintura de patio', 'client_id' => (string) Str::uuid()])->assertCreated();
    sqpCall($this, 'GET', 'start?contact='.$this->ana->publicId())->assertOk()
        ->assertJsonPath('defaults.deposit_type', 'percent')->assertJsonPath('defaults.deposit', '50.00')->assertJsonPath('defaults.terms', 'El anticipo aparta la fecha.')
        ->assertJsonPath('defaults.valid_days', 8)->assertJsonPath('draft.id', $draft['id'])->assertJsonPath('draft.name', 'Pintar el patio')
        ->assertJsonPath('templates.0.title', 'Pintura de patio')->assertJsonPath('templates.0.count', 2)->assertJsonPath('templates.0.total', '1200000.00');
});

it('se hace desde el chat, el lead o el perfil, y repetir el mismo toque no hace dos', function () {
    $chat = paidChat($this, $this->ana);
    $body = ['chat' => $chat->publicId(), 'client_id' => (string) Str::uuid()] + sqpForm();
    $made = sqpCall($this, 'POST', '', $body)->assertCreated()->json('quote');
    sqpCall($this, 'POST', '', $body)->assertCreated()->assertJsonPath('quote.id', $made['id']);

    $quote = sqpQuote($this, $made['id']);
    expect([$quote->created_via, $quote->conversation_id, $quote->created_by, $quote->status, $quote->number])->toBe(['inbox', $chat->id, $this->owner->id, 'draft', null])
        ->and($made['totals'])->toMatchArray(['total' => '1200000.00', 'deposit' => '600000.00', 'balance' => '600000.00', 'missing' => 0])
        ->and($made['input']['lines'][0])->toMatchArray(['name' => 'Pintar fachada e interiores', 'quantity' => '1.000', 'price' => '1200000.00'])
        ->and($made['input']['lines'][0]['id'])->toStartWith('sqi_')
        ->and(sqpLead($this))->toBeNull(); // un borrador no crea el lead

    $lead = sqpCall($this, 'POST', '/leads', ['contact_id' => $this->ana->publicId()])->assertCreated()->json('id');
    $fromLead = sqpCall($this, 'POST', '', ['lead' => $lead, 'client_id' => (string) Str::uuid()] + sqpForm())->assertCreated()->json('quote');
    expect($fromLead['lead_id'])->toBe($lead)->and(sqpQuote($this, $fromLead['id'])->created_via)->toBe('lead')
        // Se queda con el chat de la persona: por ahí se le manda y ahí se avisa.
        ->and($fromLead['conversation_id'])->toBe($chat->publicId());
    expect(sqpIn($this, fn () => SalesQuote::query()->count()))->toBe(2);
});

it('se guarda mientras se escribe, también con un renglón sin precio, y dice cuántos faltan', function () {
    $made = sqpMade($this);
    $form = ['revision' => $made['revision']] + $made['input'];
    $form['lines'][] = ['name' => 'Impermeabilizar la terraza', 'quantity' => '2.5', 'unit' => 'm²', 'price' => null, 'source' => 'ai'];
    $saved = sqpCall($this, 'PUT', $made['id'], $form)->assertOk()->json('quote');

    expect($saved['revision'])->toBe($made['revision'] + 1)->and($saved['totals'])->toMatchArray(['total' => '1200000.00', 'missing' => 1])
        ->and(array_column($saved['input']['lines'], 'id'))->toHaveCount(3)->and($saved['input']['lines'][0]['id'])->toBe($made['input']['lines'][0]['id'])
        ->and($saved['input']['lines'][2])->toMatchArray(['quantity' => '2.500', 'unit' => 'm²', 'price' => null, 'source' => 'ai']);
    sqpCall($this, 'PUT', $made['id'], ['revision' => $saved['revision'], 'lines' => [['name' => '', 'quantity' => '0']]] + $saved['input'])
        ->assertStatus(422)->assertJsonValidationErrors(['lines.0.name', 'lines.0.quantity']);
});

it('si otra persona la cambió, no la pisa: devuelve cómo quedó y qué cambia si dejas lo tuyo', function () {
    $made = sqpMade($this);
    $form = ['revision' => $made['revision']] + $made['input'];
    $theirs = $form;
    $theirs['lines'][0]['price'] = '1500000';
    sqpCall($this, 'PUT', $made['id'], $theirs)->assertOk();

    $mine = $form;
    $mine['title'] = 'Pintar la casa de Ana';
    $answer = sqpCall($this, 'PUT', $made['id'], $mine)->assertStatus(409)->assertJsonPath('reason', 'conflict')->assertJsonPath('quote.input.lines.0.price', '1500000.00');
    expect($answer->json('changes'))->toBe(['El total pasó de $1.500.000 a $1.200.000.', '«Pintar fachada e interiores»: el precio pasó de $1.500.000 a $1.200.000.',
        'El anticipo pasó de $750.000 a $600.000.', 'Ahora se llama «Pintar la casa de Ana».']);
    expect(sqpQuote($this, $made['id'])->total)->toBe('1500000.00');

    // Dejar lo mío: con la revisión que ya vi.
    sqpCall($this, 'PUT', $made['id'], ['revision' => $answer->json('quote.revision')] + $mine)->assertOk()->assertJsonPath('quote.totals.total', '1200000.00');
});

it('en una que ya se mandó dice qué va a ver distinto el cliente, sin guardar nada', function () {
    $quote = sqtSent($this);
    $form = sqpCall($this, 'GET', $quote->publicId())->assertOk()->json('quote');
    $new = $form['input'];
    $new['lines'][0]['price'] = '1100000';
    sqpCall($this, 'POST', $quote->publicId().'/compare', $new)->assertOk()
        ->assertJsonPath('changes', ['El total pasó de $1.200.000 a $1.100.000.', '«Pintar fachada e interiores»: el precio pasó de $1.200.000 a $1.100.000.', 'El anticipo pasó de $600.000 a $550.000.']);
    expect(sqtNow($this, $quote))->version->toBe(1)->total->toBe('1200000.00')->and(sqtHistory($quote))->toBe(['created', 'sent']);
    // Lo mismo no cambia nada.
    sqpCall($this, 'POST', $quote->publicId().'/compare', $form['input'])->assertOk()->assertJsonPath('changes', []);
    // Quitarle el precio a una que el cliente ya tiene no se puede.
    $new['lines'][0]['price'] = null;
    sqpCall($this, 'POST', $quote->publicId().'/compare', $new)->assertStatus(422)->assertJsonPath('reason', 'missing_price');

    $new['lines'][0]['price'] = '1100000';
    sqpCall($this, 'PUT', $quote->publicId(), ['revision' => $form['revision']] + $new)->assertOk()->assertJsonPath('quote.version', 2)->assertJsonPath('quote.state', 'sent');
});

it('señala el producto que cambió de precio desde entonces y el que ya no está en el catálogo', function () {
    $paint = sqpProduct($this, 'Pintura blanca 1 galón', '85000');
    $brush = sqpProduct($this, 'Rodillo profesional', '30000');
    $made = sqpMade($this, ['lines' => [
        ['name' => 'Pintura blanca 1 galón', 'quantity' => '3', 'price' => '85000', 'product_id' => $paint->publicId()],
        ['name' => 'Rodillo profesional', 'quantity' => '1', 'price' => '30000', 'product_id' => $brush->publicId()],
        ['name' => 'Mano de obra', 'quantity' => '1', 'price' => '200000'],
    ]]);
    expect($made['lines'])->toBe([['now' => '85000.00', 'moved' => false, 'gone' => false], ['now' => '30000.00', 'moved' => false, 'gone' => false], ['now' => null, 'moved' => false, 'gone' => false]]);

    sqpIn($this, function () use ($paint, $brush) {
        $paint->forceFill(['price' => '92000'])->save();
        $brush->forceFill(['status' => 'deleted', 'deleted_at' => now()])->save();
    });
    // Es para otra persona: los precios son los de antes, señalados.
    $copy = sqpCall($this, 'POST', '', ['from' => $made['id'], 'contact' => bookingContact($this->ws, ['first_name' => 'Luis'])->publicId(), 'client_id' => (string) Str::uuid()])->assertCreated()->json('quote');
    expect($copy['input']['lines'][0]['price'])->toBe('85000.00')
        ->and($copy['lines'])->toBe([['now' => '92000.00', 'moved' => true, 'gone' => false], ['now' => null, 'moved' => false, 'gone' => true], ['now' => null, 'moved' => false, 'gone' => false]]);
});

it('la plantilla sirve para otra persona, se corrige y se borra; una enviada no se borra', function () {
    $made = sqpMade($this);
    $template = sqpCall($this, 'POST', '', ['template' => true, 'from' => $made['id'], 'title' => 'Casa completa', 'client_id' => (string) Str::uuid()])->assertCreated()
        ->assertJsonPath('quote.is_template', true)->assertJsonPath('quote.title', 'Casa completa')->assertJsonPath('quote.contact', null)->json('quote');
    $luis = bookingContact($this->ws, ['first_name' => 'Luis']);
    sqpCall($this, 'POST', '', ['from' => $template['id'], 'contact' => $luis->publicId(), 'client_id' => (string) Str::uuid()])->assertCreated()
        ->assertJsonPath('quote.is_template', false)->assertJsonPath('quote.contact.id', $luis->publicId())->assertJsonPath('quote.input.terms', 'El anticipo aparta la fecha.')
        ->assertJsonPath('quote.totals.total', '1200000.00');
    sqpCall($this, 'PUT', $template['id'], ['title' => 'Casa por fuera', 'revision' => $template['revision']] + $template['input'])->assertOk()->assertJsonPath('quote.title', 'Casa por fuera');

    // Quien solo atiende sus chats la usa, pero no le cambia ni le borra al equipo la que hizo otra persona.
    $agent = sqpAgent($this);
    expect(sqpCall($this, 'GET', 'templates', as: $agent)->assertOk()->json('data'))->toHaveCount(1);
    sqpCall($this, 'GET', 'templates')->assertJsonPath('data.0.title', 'Casa por fuera')->assertJsonPath('data.0.can.edit', true);
    sqpCall($this, 'GET', $template['id'], as: $agent)->assertOk()->assertJsonPath('quote.can.edit', false);
    sqpCall($this, 'DELETE', $template['id'], as: $agent)->assertForbidden();
    sqpCall($this, 'DELETE', $template['id'])->assertOk();
    sqpCall($this, 'GET', $template['id'])->assertNotFound();
    expect(sqtAudit($this, 'sales_quote.template_deleted')->user_id)->toBe($this->owner->id);

    sqpCall($this, 'DELETE', sqtSent($this)->publicId())->assertStatus(422)->assertJsonPath('reason', 'locked');
    sqpCall($this, 'DELETE', $made['id'])->assertOk();
});

it('el equipo la renueva, la retira, y anota el sí o el no que le dijeron por fuera', function () {
    $quote = sqtSent($this, ['valid_days' => 2]);
    $this->travel(4)->days();
    sqpCall($this, 'GET', $quote->publicId())->assertOk()->assertJsonPath('quote.state', 'expired')->assertJsonPath('quote.can.remind', false)->assertJsonPath('quote.can.renew', true);
    sqpCall($this, 'POST', $quote->publicId().'/renew', ['until' => '2027-01-20'])->assertOk()->assertJsonPath('quote.state', 'sent')->assertJsonPath('quote.valid_until', '2027-01-20');
    sqpCall($this, 'POST', $quote->publicId().'/renew', ['until' => '2026-12-01'])->assertStatus(422)->assertJsonPath('reason', 'date');
    // El motivo es de la lista del embudo, y se dice como la tiene el negocio.
    sqpCall($this, 'POST', $quote->publicId().'/decline', ['reason' => 'inventado'])->assertStatus(422)->assertJsonPath('errors.reason.0', 'Ese motivo ya no está en tu lista: elige otro.');
    sqpCall($this, 'POST', $quote->publicId().'/decline', ['reason' => 'price', 'note' => 'Le salió más barato'])->assertOk()
        ->assertJsonPath('quote.state', 'declined')->assertJsonPath('quote.decline.reason', 'price')->assertJsonPath('quote.decline.label', 'Es caro')->assertJsonPath('quote.decline.note', 'Le salió más barato');
    sqpCall($this, 'POST', $quote->publicId().'/accept', ['chosen' => [sqtNow($this, $quote)->items[1]->publicId()]])->assertOk()
        ->assertJsonPath('quote.state', 'accepted')->assertJsonPath('quote.accepted.by', 'staff')->assertJsonPath('quote.totals.total', '1500000.00')->assertJsonPath('quote.can.edit', false);
    sqpCall($this, 'POST', $quote->publicId().'/cancel')->assertOk()->assertJsonPath('quote.state', 'cancelled');
    expect(sqtAudit($this, 'sales_quote.accepted_by_team')->user_id)->toBe($this->owner->id)->and(sqtAudit($this, 'sales_quote.cancelled')->user_id)->toBe($this->owner->id);
    sqpCall($this, 'POST', sqpMade($this)['id'].'/cancel')->assertStatus(422)->assertJsonPath('reason', 'draft');
});

it('cada quien ve las de las personas que puede ver y las que hizo', function () {
    [$luis, $agent] = [bookingContact($this->ws, ['first_name' => 'Luis']), sqpAgent($this)];
    $chat = paidChat($this, $this->ana);
    $hers = sqpMade($this);
    sqpCall($this, 'GET', $hers['id'], as: $agent)->assertNotFound();
    sqpCall($this, 'GET', 'start?chat='.$chat->publicId(), as: $agent)->assertNotFound();
    sqpCall($this, 'POST', '', ['contact' => $luis->publicId(), 'client_id' => (string) Str::uuid()] + sqpForm(), $agent)->assertNotFound();

    // Le asignan el chat: ve a la persona y sus cotizaciones. La que hace es suya aunque el chat pase a otra persona.
    sqpAssign($this, $chat, $agent);
    sqpCall($this, 'GET', $hers['id'], as: $agent)->assertOk()->assertJsonPath('quote.can.edit', true);
    $own = sqpMade($this, contact: $this->ana, as: $agent);
    sqpAssign($this, $chat, $this->owner);
    sqpCall($this, 'GET', $own['id'], as: $agent)->assertOk()->assertJsonPath('quote.contact.can_open', false)->assertJsonPath('quote.conversation_id', null);
    sqpCall($this, 'GET', $hers['id'], as: $agent)->assertNotFound();

    $viewer = $this->addMember($this->ws, WorkspaceRole::Viewer, true);
    sqpCall($this, 'GET', $hers['id'], as: $viewer)->assertForbidden();
    sqpCall($this, 'GET', 'start?contact='.$this->ana->publicId(), as: $viewer)->assertForbidden();
});
