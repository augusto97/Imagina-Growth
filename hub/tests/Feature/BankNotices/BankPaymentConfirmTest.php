<?php

use App\Domain\BankNotices\Actions\ConfirmBankPayment;
use App\Domain\BankNotices\Models\BankPayment;
use App\Domain\Commerce\Models\Order;
use App\Domain\Inbox\Models\ConversationEvent;
use App\Domain\Messaging\Models\Message;
use App\Domain\Payments\Models\PaymentLink;
use App\Domain\Services\Leads\Models\Lead;
use App\Domain\Services\Leads\Support\Pipelines;
use App\Domain\Workspaces\Enums\WorkspaceRole;
use App\Domain\Workspaces\Models\AuditLog;
use Carbon\CarbonImmutable;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Sleep;
use Illuminate\Support\Str;
use Tests\Feature\BankNotices\Support\BankNoticeFixtures;

uses(BankNoticeFixtures::class);

/*
 * Confirmar de quién es un pago que avisó el banco (0.96.0): pasa por la misma puerta que si se anotara a mano, una sola vez, y se puede soltar.
 */
beforeEach(function () {
    $this->travelTo(CarbonImmutable::parse('2026-12-10 15:42', 'America/Bogota'));
    Sleep::fake(syncWithCarbon: true); // quien espera un candado avanza el reloj
    $this->setUpBank();
    $this->knownBank();
    $this->commands = [];
    $this->shopSays = ['status' => 'processing', 'already' => false];
    Http::fake([
        'graph.test/*' => Http::response(['messages' => [['id' => 'wamid.OUT'.Str::random(6)]]]),
        'tienda.co/wp-json/*' => function (HttpRequest $r) {
            $this->commands[] = json_decode($r->body(), true);

            return Http::response(isset($this->shopSays['error']) ? ['ok' => false, 'error' => ['code' => 'x', 'message' => $this->shopSays['error']]] : ['ok' => true, 'data' => $this->shopSays], isset($this->shopSays['error']) ? 409 : 200);
        },
    ]);
    $this->shop = $this->connectedSite($this->ws)[0];
    ($this->in)(fn () => $this->shop->forceFill(['plugin_version' => '0.1.11'])->save());
    $this->ana = $this->person('Ana', 'Gómez');
    $this->luis = $this->person('Luis', 'Pérez');
    $this->paid = fn (string $name, string $amount = '$120.000', ?string $ref = null): BankPayment => $this->bank($this->notice($this->noticeText($name, $amount, $ref)));
    $this->base = "{$this->api}/bank-payments";
    $this->confirm = fn (BankPayment $p, string $kind, $target, array $more = [], $user = null) => $this->actingAs($user ?? $this->owner)
        ->postJson("{$this->base}/{$p->publicId()}/confirm", $more + ['kind' => $kind, 'id' => $target->publicId()]);
    $this->undo = fn (BankPayment $p, $user = null) => $this->actingAs($user ?? $this->owner)->postJson("{$this->base}/{$p->publicId()}/undo");
    $this->events = fn (string $kind) => ($this->in)(fn () => ConversationEvent::query()->where('kind', $kind)->orderBy('id')->get()->map(fn ($e) => [$e->actor, $e->data])->all());
    $this->lead = fn ($contact, array $more = []) => ($this->in)(fn () => Lead::query()->create($more + ['workspace_id' => $this->ws->id, 'contact_id' => $contact->id, 'pipeline_id' => Pipelines::default($this->ws->id)->id, 'stage' => 'new', 'service' => 'Pintar la sala', 'origin' => 'manual']));
    $this->links = fn () => ($this->in)(fn () => PaymentLink::query()->orderBy('id')->get());
});

it('propone el pedido, y confirmarlo lo deja pagado en la tienda, con su nota, su línea en el chat y el aviso al cliente', function () {
    $order = $this->order($this->ana, '120000', '1042');
    $chat = $this->chatOf($this->ana);
    $payment = ($this->paid)('GOMEZ RUIZ ANA M');

    $row = $this->actingAs($this->owner)->getJson($this->base)->assertOk()->assertJsonCount(1, 'data')->json('data.0');
    expect($row)->toMatchArray(['id' => $payment->publicId(), 'match' => 'one', 'amount' => '120000.00', 'payer' => 'GOMEZ RUIZ ANA M', 'bank' => 'Banco de Ejemplo', 'state' => 'open'])
        ->and($row['candidates'][0])->toMatchArray(['kind' => 'order', 'id' => $order->publicId(), 'label' => 'Pedido #1042', 'name' => 'same', 'difference' => null, 'paid' => false, 'blocked' => null,
            'message' => '¡Recibimos tu pago del pedido #1042! Ya lo estamos preparando. Gracias por tu compra.'])
        ->and($row['candidates'][0]['contact'])->toMatchArray(['name' => 'Ana Gómez', 'conversation_id' => $chat->publicId()]);

    $done = ($this->confirm)($payment, 'order', $order, ['notify' => true])->assertOk()->json();
    expect($done['data'])->toMatchArray(['state' => 'confirmed', 'outcome' => 'paid', 'by' => $this->owner->name, 'auto' => false, 'can_undo' => true, 'stays' => 'order'])
        ->and($done['data']['target'])->toMatchArray(['kind' => 'order', 'label' => 'Pedido #1042'])->and($done['notice'])->toBe(['status' => 'queued', 'message' => null])
        ->and($this->commands)->toHaveCount(1)->and($this->commands[0]['command'])->toBe('order.mark_paid')
        ->and($this->commands[0]['args']['note'])->toContain('con el aviso del banco')->toContain('120.000')->not->toContain('GOMEZ')
        ->and(($this->in)(fn () => Order::query()->find($order->id)->is_paid))->toBeTrue()
        ->and(($this->events)('payment_confirmed'))->toBe([[$this->owner->id, ['order' => $order->publicId(), 'number' => '1042', 'bank' => true]]])
        ->and(($this->events)('bank_payment'))->toBe([])
        ->and(($this->in)(fn () => Message::query()->where('conversation_id', $chat->id)->where('direction', 'out')->count()))->toBe(1);
    $audit = ($this->in)(fn () => AuditLog::query()->where('action', 'bank_payment.confirmed')->sole());
    expect(json_encode($audit->changes))->not->toContain('GOMEZ')->toContain('120000');

    // Repetirlo no hace nada otra vez, y en la lista ya no está por confirmar.
    ($this->confirm)($payment, 'order', $order, ['notify' => true])->assertOk()->assertJsonPath('notice', null);
    expect($this->commands)->toHaveCount(1);
    $this->getJson($this->base)->assertJsonCount(0, 'data');
    $this->getJson("{$this->base}?state=confirmed")->assertJsonPath('data.0.id', $payment->publicId());
});

it('dos personas a la vez lo confirman una vez, y el mismo pago no paga dos cosas', function () {
    $order = $this->order($this->ana, '120000', '1042');
    $other = $this->order($this->luis, '120000', '1043');
    $payment = ($this->paid)('ANA GOMEZ');
    $lock = Cache::lock(ConfirmBankPayment::lock($payment), 60);
    $lock->get();
    $confirm = fn () => ($this->in)(fn () => app(ConfirmBankPayment::class)->handle($this->ws, $payment->fresh(), 'order', $order->id, $this->owner->id));
    expect($confirm)->toThrow('Alguien del equipo está confirmando este pago');
    $lock->release();
    ($this->confirm)($payment, 'order', $order)->assertOk();
    ($this->confirm)($payment, 'order', $other)->assertStatus(409)->assertJsonPath('reason', 'taken');
    // Otro pago por el mismo pedido: ya está pagado, y no se cuenta otra vez.
    $second = ($this->paid)('ANA GOMEZ');
    ($this->confirm)($second, 'order', $order)->assertStatus(409)->assertJsonPath('reason', 'paid');
    ($this->confirm)($second, 'order', $order, ['as' => 'already'])->assertOk()->assertJsonPath('data.outcome', 'already');
    expect($this->commands)->toHaveCount(1);
});

it('si la tienda dice que no, el pago sigue por confirmar', function () {
    $order = $this->order($this->ana, '120000', '1042');
    $payment = ($this->paid)('ANA GOMEZ');
    $this->shopSays = ['error' => 'El pedido está Cancelado'];
    ($this->confirm)($payment, 'order', $order)->assertStatus(502)->assertJsonPath('reason', 'site_error');
    expect($payment->fresh()->only(['state', 'target_id', 'outcome']))->toBe(['state' => 'open', 'target_id' => null, 'outcome' => null]);
    // Ya se había pagado allá y aquí no se sabía: es de ahí, y no se cuenta otra vez.
    $this->shopSays = ['status' => 'processing', 'already' => true];
    ($this->confirm)($payment, 'order', $order)->assertOk()->assertJsonPath('data.outcome', 'already');
});

it('se cortó después de contar la venta: repetirlo la reconoce', function () {
    $lead = ($this->lead)($this->ana);
    $payment = ($this->paid)('ANA GOMEZ');
    ($this->confirm)($payment, 'lead', $lead)->assertOk();
    // Como si no hubiera alcanzado a guardar cómo quedó.
    ($this->in)(fn () => BankPayment::query()->whereKey($payment->id)->update(['state' => 'open', 'record_id' => null, 'resolved_at' => null]));
    ($this->confirm)($payment, 'lead', $lead)->assertOk()->assertJsonPath('data.outcome', 'paid');
    expect(($this->links)())->toHaveCount(1)->and($payment->fresh()->record_id)->toBe(($this->links)()[0]->id);
});

it('un pago partido en dos: el pedido espera el resto y se da por pagado cuando está completo', function () {
    $order = $this->order($this->ana, '120000', '1042');
    $first = ($this->paid)('ANA GOMEZ', '$70.000');
    $row = $this->actingAs($this->owner)->getJson($this->base)->json('data.0');
    expect($row['match'])->toBe('none')->and($row['candidates'][0]['difference'])->toBe('-50000.00');
    ($this->confirm)($first, 'order', $order)->assertStatus(422)->assertJsonPath('reason', 'short')->assertJsonPath('message', 'Faltan $50.000 para completarlo. Di si es una parte o si lo das por pagado así.');
    ($this->confirm)($first, 'order', $order, ['as' => 'part'])->assertOk()->assertJsonPath('data.outcome', 'part');
    expect($this->commands)->toBe([]);
    $second = ($this->paid)('ANA GOMEZ', '$50.000');
    expect($this->owners($second))->toBe(['one', 'Pedido #1042 · same']);
    ($this->confirm)($second, 'order', $order)->assertOk()->assertJsonPath('data.outcome', 'paid');
    expect($this->commands)->toHaveCount(1);
});

it('un enlace de cobro queda pagado por transferencia: cuenta una vez, sin otro aviso ni otro mensaje', function () {
    $chat = $this->chatOf($this->ana);
    $lead = ($this->lead)($this->ana);
    $link = $this->payLink($this->ana, '120000', 'Asesoría', ['conversation_id' => $chat->id]);
    $payment = ($this->paid)('ANA GOMEZ');
    ($this->confirm)($payment, 'link', $link)->assertOk()->assertJsonPath('data.stays', null);
    $link = ($this->links)()->sole();
    expect($link->only(['status', 'provider', 'paid_amount', 'counts_in', 'lead_id', 'payment_method']))->toBe(['status' => 'paid', 'provider' => 'bank', 'paid_amount' => '120000.00', 'counts_in' => 'lead', 'lead_id' => $lead->id, 'payment_method' => null])
        ->and($link->gatewayPayment())->toBeNull()
        ->and($link->paid_at->toIso8601String())->toBe($payment->paid_at->toIso8601String())
        ->and(array_column(array_column(($this->events)('payment_link'), 1), 'provider'))->toBe(['una transferencia'])
        ->and(($this->in)(fn () => Message::query()->where('direction', 'out')->count()))->toBe(0)
        ->and(($this->in)(fn () => $lead->fresh()->won_at))->not->toBeNull();

    // Soltarlo: el enlace deja de contar y la venta vuelve a estar abierta.
    ($this->undo)($payment)->assertOk()->assertJsonPath('stays', null)->assertJsonPath('data.state', 'open');
    expect(($this->links)()->sole()->status)->toBe('cancelled')->and(($this->in)(fn () => $lead->fresh()->won_at))->toBeNull();
    ($this->undo)($payment)->assertStatus(409);
});

it('la venta de una persona: el pago se anota con la fecha del banco, y se puede soltar y confirmar en otra', function () {
    $lead = ($this->lead)($this->ana);
    $other = ($this->lead)($this->luis);
    $payment = $this->bank($this->notice($this->noticeText('ANA GOMEZ', '$120.000', at: '08/12/2026 09:10')));
    ($this->confirm)($payment, 'lead', $other)->assertOk();
    $record = ($this->links)()->sole();
    expect($record->only(['provider', 'created_via', 'payment_method', 'lead_id', 'counts_in', 'note']))->toBe(['provider' => 'manual', 'created_via' => 'lead', 'payment_method' => 'transfer', 'lead_id' => $other->id, 'counts_in' => 'lead', 'note' => 'Aviso del banco'])
        ->and($record->paid_at->setTimezone('America/Bogota')->format('d/m/Y H:i'))->toBe('08/12/2026 09:10');
    ($this->undo)($payment)->assertOk();
    ($this->confirm)($payment, 'lead', $lead)->assertOk();
    expect(($this->links)()->map(fn ($l) => [$l->lead_id, $l->status])->all())->toBe([[$other->id, 'cancelled'], [$lead->id, 'paid']])
        ->and(($this->in)(fn () => $other->fresh()->won_at))->toBeNull()->and(($this->in)(fn () => $lead->fresh()->won_at))->not->toBeNull();
});

it('de alguien sin nada pendiente queda a su nombre, sin contarse como venta', function () {
    $this->chatOf($this->ana);
    $payment = ($this->paid)('ANA GOMEZ');
    ($this->confirm)($payment, 'contact', $this->ana)->assertOk()->assertJsonPath('data.outcome', 'noted')->assertJsonPath('data.target.label', 'Sin nada pendiente');
    expect(($this->links)())->toHaveCount(0)->and(array_column(array_column(($this->events)('bank_payment'), 1), 'status'))->toBe(['noted']);
});

it('buscar de quién es: por la persona o por el número del pedido, con lo que debe y lo que falta', function () {
    $order = $this->order($this->luis, '300000', '2055');
    $this->payLink($this->luis, '90000', 'Asesoría');
    ($this->lead)($this->luis);
    $payment = ($this->paid)('ANA GOMEZ');
    $search = fn (string $q, $user = null) => $this->actingAs($user ?? $this->owner)->getJson("{$this->base}/{$payment->publicId()}/search?q=".urlencode($q));
    expect(array_column($search('luis')->assertOk()->json('data'), 'label'))->toBe(['Pedido #2055', 'Asesoría', 'Su venta abierta: Pintar la sala', 'Sin nada pendiente'])
        ->and($search('2055')->json('data.0'))->toMatchArray(['id' => $order->publicId(), 'difference' => '-180000.00', 'expects' => '300000.00'])
        ->and($search('nadie')->json('data'))->toBe([]);
});

it('quien solo ve sus chats: solo lo que parece ser de los suyos, sin el nombre de quien pagó', function () {
    $agent = $this->addMember($this->ws, WorkspaceRole::Agent);
    $mine = $this->order($this->ana, '120000', '1042');
    $theirs = $this->order($this->luis, '80000', '1043');
    $chat = $this->chatOf($this->ana, ['assignee_id' => $agent->id]);
    $this->chatOf($this->luis);
    $payment = ($this->paid)('ANA GOMEZ');
    $other = ($this->paid)('LUIS PEREZ', '$80.000');
    $rows = $this->actingAs($agent)->getJson($this->base)->assertOk()->json('data');
    expect(array_column($rows, 'id'))->toBe([$payment->publicId()])->and($rows[0])->toMatchArray(['payer' => null, 'reference' => null, 'match' => 'one']);
    $this->getJson("{$this->base}/{$other->publicId()}")->assertNotFound();
    ($this->confirm)($other, 'order', $theirs, user: $agent)->assertNotFound();
    ($this->confirm)($payment, 'order', $theirs, user: $agent)->assertNotFound();
    expect(array_column($this->getJson("{$this->base}/{$payment->publicId()}/search?q=1043")->json('data'), 'label'))->toBe([]);
    $this->getJson("{$this->api}/inbox/conversations/{$chat->publicId()}/bank-payments")->assertOk()->assertJsonPath('data.0.candidates.0.label', 'Pedido #1042');
    $this->postJson("{$this->base}/{$payment->publicId()}/dismiss", ['reason' => 'not_sale'])->assertForbidden();
    ($this->confirm)($payment, 'order', $mine, user: $agent)->assertOk()->assertJsonPath('data.payer', null);
    // Al día siguiente ya no lo suelta quien no administra los cobros.
    $this->travel(25)->hours();
    ($this->undo)($payment, $agent)->assertForbidden();
});

it('la tarjeta de un chat trae lo que parece ser de esa persona, y nada de lo que es de otra', function () {
    $this->order($this->ana, '120000', '1042');
    $this->order($this->luis, '80000', '1043');
    [$a, $b] = [$this->chatOf($this->ana), $this->chatOf($this->person('Rosa', 'Díaz'))];
    ($this->paid)('ANA GOMEZ');
    ($this->paid)('LUIS PEREZ', '$80.000');
    $of = fn ($chat) => $this->actingAs($this->owner)->getJson("{$this->api}/inbox/conversations/{$chat->publicId()}/bank-payments")->assertOk()->json('data');
    expect(array_column($of($a), 'amount'))->toBe(['120000.00'])->and($of($b))->toBe([]);
});

it('«No es de una venta» lo quita de los que faltan, y se puede devolver', function () {
    $payment = ($this->paid)('ANA GOMEZ');
    $this->actingAs($this->owner)->postJson("{$this->base}/{$payment->publicId()}/dismiss", ['reason' => 'not_sale'])->assertOk()->assertJsonPath('data.state', 'dismissed');
    $this->postJson("{$this->base}/{$payment->publicId()}/dismiss", ['reason' => 'not_sale'])->assertStatus(409);
    $this->getJson("{$this->base}?state=dismissed")->assertJsonCount(1, 'data');
    $this->postJson("{$this->base}/{$payment->publicId()}/reopen")->assertOk()->assertJsonPath('data.state', 'open');
});

it('una web sin su plugin al día lo dice en vez de fallar', function () {
    $order = $this->order($this->ana, '120000', '1042');
    ($this->in)(fn () => $this->shop->forceFill(['plugin_version' => '0.1.5'])->save());
    $payment = ($this->paid)('ANA GOMEZ');
    expect($this->actingAs($this->owner)->getJson($this->base)->json('data.0.candidates.0.blocked'))->toContain('Actualiza el plugin');
    ($this->confirm)($payment, 'order', $order)->assertStatus(409)->assertJsonPath('reason', 'plugin_old');
});
