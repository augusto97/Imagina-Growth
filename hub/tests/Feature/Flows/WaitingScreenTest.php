<?php

use App\Domain\Flows\Actions\SaveFlow;
use App\Domain\Flows\Models\Flow;
use App\Domain\Flows\Watches\WatchedMoments;
use App\Domain\Flows\Watches\WatchWords;
use App\Domain\Inbox\Actions\AssignConversation;
use App\Domain\Payments\Models\PaymentAccount;
use App\Domain\Workspaces\Enums\WorkspaceRole;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Feature\Flows\Support\WaitingFlows;
use Tests\Feature\Flows\Support\WaitingThings;

uses(WaitingFlows::class);

/*
 * Lo que lee la persona en «Cuando algo no pasa» (0.93.0, docs/diseno/reglas-y-ritmo.md §2): por qué entró cada quien y por qué salió, cuántas
 * veces ya no hizo falta, quiénes ya están así, lo que la app ya hace sola por lo mismo y lo que eligió y ya no existe. Prefijo: «wsc».
 */

beforeEach(fn () => $this->waitingWorld());

/** Los recorridos de una automatización, como los ve la pantalla. */
function wscRuns($test, Flow $flow): array
{
    return $test->actingAs($test->owner)->getJson($test->api('/'.$flow->publicId().'/runs'))->assertOk()->json('data');
}

function wscSet($test, array $settings): void
{
    $test->ws->forceFill(['settings' => array_replace((array) $test->ws->fresh()->settings, $settings)])->save();
}

/** Cómo va, como lo dice la lista. */
function wscRow($test, Flow $flow): array
{
    return collect($test->actingAs($test->owner)->getJson($test->api())->assertOk()->json('data'))->firstWhere('id', $flow->publicId());
}

it('dice por qué entró y, si ya no hacía falta, qué pasó y a qué hora', function () {
    $flow = $this->waitingFlow($this->watchOf('chat_unanswered', 30, 'minutes'), [self::waitStep(2, 'hours'), self::messageStep()]);
    $chat = $this->waitingChat();
    $this->later(32);

    $run = wscRuns($this, $flow)[0];
    expect($run['watch'])->toBe(['why' => 'Llevaba 32 minutos sin respuesta', 'ended' => null])->and($run['status'])->toBe('waiting');

    $this->travel(10)->minutes();
    $this->chat($chat, ['awaiting_since' => null, 'answered_at' => now(), 'last_outbound_at' => now()]);
    $at = now()->startOfSecond()->toIso8601ZuluString();
    $this->later(120); // lo vuelve a mirar cuando termina la espera, antes de escribirle

    $run = wscRuns($this, $flow)[0];
    expect($run['exit_reason'])->toBe('not_needed')->and($run['watch']['ended'])->toBe(['text' => 'le respondieron', 'at' => $at]);
    expect(wscRow($this, $flow)['stats'])->toMatchArray(['entered' => 1, 'live' => 0, 'not_needed' => 1]);
    $results = $this->getJson($this->api('/'.$flow->publicId().'/analytics'))->assertOk()->json();
    expect($results['summary']['not_needed'])->toBe(1)->and($results['treatment']['finished'])->toBe(0);
});

it('cuenta lo que llevaba como lo cuenta la regla: la noche no suma', function () {
    wscSet($this, ['business_hours' => array_fill_keys(['mon', 'tue', 'wed', 'thu', 'fri'], '08:00-18:00')]);
    $flow = $this->waitingFlow($this->watchOf('chat_unanswered', 30, 'minutes', hours: true));
    $this->travelTo(CarbonImmutable::parse('2026-11-18 17:50:00', 'America/Bogota'));
    $this->waitingChat();
    $this->travelTo(CarbonImmutable::parse('2026-11-19 08:19:00', 'America/Bogota'));
    $this->later(1); // 10 minutos del miércoles y 20 del jueves

    expect(wscRuns($this, $flow)[0]['watch']['why'])->toBe('Llevaba 30 minutos sin respuesta');
});

it('un recorrido que empezó por otra cosa no dice nada de esto', function () {
    $flow = $this->waitingFlow(['type' => 'event', 'event' => 'cart.abandoned', 'filters' => []]);
    $this->flowEvent('cart.abandoned', $this->cartProps(), $this->contact);

    expect(wscRuns($this, $flow)[0]['watch'])->toBeNull();
});

it('dice qué no hizo y por qué: quién lo tomó mientras tanto', function () {
    $ana = $this->seller('Ana');
    $flow = $this->waitingFlow($this->watchOf('chat_unanswered', 30, 'minutes'), [
        self::waitStep(10, 'minutes'), ['id' => 'cierra', 'type' => 'chat_close', 'config' => []], ['id' => 'dato', 'type' => 'update_attribute', 'config' => ['key' => 'revisar', 'value' => 'si']],
    ]);
    $chat = $this->waitingChat();
    $this->later(31);
    expect(wscRuns($this, $flow)[0]['undone'])->toBe([]);

    $this->inside(fn () => app(AssignConversation::class)->claim($chat->refresh(), $ana->id));
    $this->later(11);
    // De lo que sí hizo no hay nada que explicar.
    expect(wscRuns($this, $flow)[0]['undone'])->toBe([['node_id' => 'cierra', 'reason' => 'taken', 'by' => 'usr_'.$ana->id]]);
});

it('de cada cosa sabe decir qué pasó', function (string $moment, string $table, array $change, string $says) {
    $things = $this->inside(fn () => WaitingThings::in($this->ws, $this->site));
    $id = $things['things'][$moment];
    $m = app(WatchedMoments::class)->get($moment);
    $errors = [];
    $since = CarbonImmutable::parse((string) $this->inside(fn () => $m->waiting($this->ws, $m->settings($this->ws, [], $errors), [$id])->first())->since, 'UTC');
    $values = array_map(fn ($v) => $v instanceof Closure ? $v() : $v, $change);
    if ($table === 'order_shipments') {
        DB::table($table)->insert($values + ['id' => strtoupper((string) Str::ulid()), 'workspace_id' => $this->ws->id, 'site_id' => $this->site->id, 'order_id' => $id, 'order_external_id' => '1001',
            'carrier' => 'servientrega', 'tracking_number' => 'G1', 'tracking_key' => 'G1', 'source' => 'manual', 'created_at' => now(), 'updated_at' => now()]);
    } else {
        DB::table($table)->where('id', $id)->update($values);
    }

    $ended = $this->inside(fn () => $m->ended($this->ws, $id, $since));

    expect($ended)->not->toBeNull()->and(WatchWords::ended($ended[0]))->toBe($says);
})->with([
    'le contestaron' => ['chat_unanswered', 'conversations', ['awaiting_since' => null, 'answered_at' => fn () => now()], 'le respondieron'],
    'cerraron el chat' => ['chat_unanswered', 'conversations', ['status' => 'closed', 'awaiting_since' => null], 'cerraron el chat'],
    'lo dejaron en espera' => ['chat_unanswered', 'conversations', ['status' => 'pending', 'pending_since' => fn () => now()], 'dejaron el chat en espera'],
    'bloquearon' => ['customer_silent', 'conversations', ['blocked_at' => fn () => now()], 'bloquearon el chat'],
    'volvió a escribir' => ['customer_silent', 'conversations', ['last_inbound_at' => fn () => now(), 'awaiting_since' => fn () => now()], 'volvió a escribir'],
    'le escribieron otra vez' => ['customer_silent', 'conversations', ['answered_at' => fn () => now()], 'le volvieron a escribir'],
    'salió de espera' => ['chat_pending', 'conversations', ['status' => 'open', 'pending_since' => null], 'sacaron el chat de espera'],
    'confirmó' => ['appointment_unconfirmed', 'appointments', ['status' => 'confirmed'], 'confirmó la cita'],
    'canceló la cita' => ['appointment_unconfirmed', 'appointments', ['status' => 'cancelled'], 'se canceló la cita'],
    'cambió la hora' => ['appointment_unconfirmed', 'appointments', ['starts_at' => fn () => now()->addDays(3)], 'la cita cambió de hora'],
    'se ganó' => ['lead_in_stage', 'leads', ['won_at' => fn () => now()], 'el lead se ganó'],
    'se perdió' => ['lead_in_stage', 'leads', ['lost_at' => fn () => now()], 'el lead se perdió'],
    'cambió de etapa' => ['lead_in_stage', 'leads', ['stage' => 'contacted', 'stage_changed_at' => fn () => now()], 'pasó a otra etapa'],
    'pagó' => ['payment_link_unpaid', 'payment_links', ['status' => 'paid', 'paid_at' => fn () => now()], 'pagó'],
    'pagando' => ['payment_link_unpaid', 'payment_links', ['processing_at' => fn () => now()], 'su pago está en proceso'],
    'pagó una parte' => ['payment_link_unpaid', 'payment_links', ['review_reason' => 'short'], 'pagó una parte'],
    'venció el enlace' => ['payment_link_unpaid', 'payment_links', ['expires_at' => fn () => now()->subMinute()], 'se venció el enlace'],
    'anuló el enlace' => ['payment_link_unpaid', 'payment_links', ['status' => 'cancelled'], 'anularon el enlace'],
    'aceptó' => ['quote_unanswered', 'sales_quotes', ['status' => 'accepted', 'accepted_at' => fn () => now()], 'aceptó la cotización'],
    'dijo que no' => ['quote_unanswered', 'sales_quotes', ['status' => 'declined', 'declined_at' => fn () => now()], 'dijo que no a la cotización'],
    'venció la cotización' => ['quote_unanswered', 'sales_quotes', ['expires_at' => fn () => now()->subDay()], 'se venció la cotización'],
    'preguntó' => ['quote_unanswered', 'sales_quotes', ['waiting_since' => null], 'preguntó algo sobre la cotización'],
    'otra versión' => ['quote_unanswered', 'sales_quotes', ['waiting_since' => fn () => now()], 'le mandaron otra versión de la cotización'],
    'respondieron el caso' => ['case_due_soon', 'support_cases', ['status' => 'resolved', 'resolved_at' => fn () => now()], 'le dieron respuesta al caso'],
    'más plazo' => ['case_due_soon', 'support_cases', ['due_at' => fn () => now()->addDays(9)], 'cambió la fecha del caso'],
    'salió el pedido' => ['order_not_shipped', 'order_shipments', ['status' => 'in_transit', 'shipped_at' => fn () => now()], 'el pedido salió'],
    'canceló el pedido' => ['order_not_shipped', 'orders', ['status' => 'cancelled'], 'se canceló el pedido'],
    'se renovó' => ['subscription_renews', 'store_subscriptions', ['next_payment_at' => fn () => now()->addDays(33)], 'la suscripción se renovó'],
    'quedó en pausa' => ['subscription_renews', 'store_subscriptions', ['status' => 'on-hold'], 'la suscripción quedó en pausa'],
    'canceló la suscripción' => ['subscription_renews', 'store_subscriptions', ['status' => 'cancelled'], 'se canceló la suscripción'],
]);

it('muestra uno por uno los que ya están así, del que más lleva al que menos', function () {
    $flow = $this->inside(fn () => app(SaveFlow::class)->handle(null, ['name' => 'Nadie contesta', 'trigger' => $this->watchOf('chat_unanswered', 30, 'minutes'), 'graph' => SaveFlow::emptyGraph()])['flow']);
    $luis = $this->flowContact('luis@correo.test', '+573005550002');
    $this->waitingChat(45);
    $long = $this->waitingChat(300, contactId: $luis->id);
    $this->waitingChat(5, contactId: $this->flowContact('eva@correo.test', '+573005550003')->id); // todavía no cumple

    $list = $this->actingAs($this->owner)->getJson($this->api('/'.$flow->publicId().'/already'))->assertOk()->json();

    expect($list['meta'])->toBe(['total' => 2, 'page' => 1, 'last_page' => 1, 'moment' => 'chat_unanswered', 'direction' => 'after'])
        ->and($list['data'][0])->toBe(['id' => $long->publicId(), 'contact' => ['id' => $luis->publicId(), 'name' => $luis->displayName()], 'since' => now()->subMinutes(300)->toIso8601ZuluString(),
            'what' => 'WhatsApp', 'amount' => null, 'currency' => null, 'path' => 'bandeja/'.$long->publicId()])
        ->and($this->getJson($this->api('/'.$flow->publicId().'/entry'))->json('watch.already'))->toBe(2);
});

it('quien no puede ver a los clientes no ve sus nombres', function () {
    $flow = $this->inside(fn () => app(SaveFlow::class)->handle(null, ['name' => 'Nadie contesta', 'trigger' => $this->watchOf('chat_unanswered', 30, 'minutes'), 'graph' => SaveFlow::emptyGraph()])['flow']);
    $this->waitingChat(45);

    $agent = $this->addMember($this->ws, WorkspaceRole::Agent);
    $answer = $this->actingAs($agent)->getJson($this->api('/'.$flow->publicId().'/already'));

    expect($answer->status() === 403 || $answer->json('data.0.contact') === null)->toBeTrue();
});

it('para armarla: qué se puede elegir, qué hace ya la app y quién más empieza así', function () {
    $team = $this->team('Ventas');
    $other = $this->waitingFlow($this->watchOf('chat_unanswered', 60, 'minutes'), attrs: ['name' => 'Avisar a la hora']);
    wscSet($this, ['inbox' => ['service' => ['response' => ['enabled' => true, 'minutes' => 15, 'reassign' => true], 'idle' => ['enabled' => true, 'remind' => true, 'remind_hours' => 4, 'close_hours' => 12]]]]);
    PaymentAccount::query()->create(['workspace_id' => $this->ws->id, 'provider' => PaymentAccount::MERCADO_PAGO, 'name' => 'Tienda', 'mode' => 'production', 'currency' => 'COP', 'status' => 'active', 'config' => ['access_token' => 'APP_USR-prueba']]);

    $options = $this->actingAs($this->owner)->getJson($this->api('/options'))->assertOk()->json();
    $of = fn (string $key): array => collect($options['watches'])->firstWhere('key', $key);

    expect($of('chat_unanswered')['choices']['teams'])->toBe([['value' => $team->publicId(), 'label' => 'Ventas']])
        ->and($of('chat_unanswered')['choices']['channels'][0]['label'])->toBe('WhatsApp')
        ->and($of('chat_unanswered')['flows'])->toBe([['id' => $other->publicId(), 'name' => 'Avisar a la hora']])
        ->and($of('chat_unanswered')['alongside'][0]['text'])->toContain('15 minutos')->toContain('pasa solo a otra persona')
        ->and($of('customer_silent')['alongside'][0]['text'])->toContain('a las 4 horas')->toContain('12 horas después')
        ->and($of('chat_pending')['alongside'])->toBe([])
        // Un enlace de pago dura tres días si nadie dice otra cosa: con «después de 5 días» no entraría casi nadie, y se dice antes de armarla.
        ->and($of('payment_link_unpaid')['alongside'][1]['text'])->toContain('Un enlace dura 3 días')
        ->and($of('appointment_unconfirmed'))->toMatchArray(['available' => false, 'choices' => [], 'alongside' => []]);
    expect($options['chat']['teams'])->toBe([['id' => $team->publicId(), 'name' => 'Ventas']])
        ->and($options['chat']['outcome_mode'])->toBe('ask')->and($options['chat']['outcomes'])->not->toBe([])
        ->and($options['chat']['ai'])->toBeFalse()->and($options['chat']['promo_waits'])->toBe(12);
});

it('con todo apagado no dice que la app ya hace algo', function () {
    $options = $this->actingAs($this->owner)->getJson($this->api('/options'))->assertOk()->json('watches');

    expect(collect($options)->firstWhere('key', 'chat_unanswered')['alongside'])->toBe([])->and(collect($options)->firstWhere('key', 'customer_silent')['alongside'])->toBe([]);
});

it('si borran lo único que miraba, ya no entra nadie y lo dice', function () {
    $team = $this->team('Ventas');
    $flow = $this->waitingFlow($this->watchOf('chat_unanswered', 30, 'minutes', ['teams' => [$team->publicId()]]));
    expect(wscRow($this, $flow)['health']['state'])->toBe('waiting');

    $this->inside(fn () => $team->delete());
    $health = wscRow($this, $flow)['health'];

    expect($health)->toMatchArray(['state' => 'stopped', 'cause' => 'gone', 'message' => 'Uno de los equipos que elegiste ya no existe. Hasta que elijas otro, no entra nadie.'])
        ->and($health['action'])->toBe(['label' => 'Elegir otro', 'path' => 'flujos/'.$flow->publicId().'?paso=trigger']);
    $this->waitingChat(40, ['team_id' => null]);
    $this->later(1);
    expect($this->runs())->toBe([]); // nunca pasa a mirar los chats de todos
});

it('si queda alguno de los que eligió, sigue y pide revisarla', function () {
    [$sales, $support] = [$this->team('Ventas'), $this->team('Soporte')];
    $flow = $this->waitingFlow($this->watchOf('chat_unanswered', 30, 'minutes', ['teams' => [$sales->publicId(), $support->publicId()]]));
    $this->inside(fn () => $sales->delete());

    expect(wscRow($this, $flow)['health'])->toMatchArray(['state' => 'review', 'cause' => 'gone', 'message' => 'Uno de los equipos que elegiste ya no existe.']);
    $chat = $this->waitingChat(29, ['team_id' => $support->id]);
    $this->later(2);
    expect($this->entered())->toBe([$chat->id]);
});

it('una en borrador con algo borrado no se puede encender hasta que se elija otro', function () {
    $team = $this->team('Ventas');
    $flow = $this->inside(fn () => app(SaveFlow::class)->handle(null, ['name' => 'De Ventas', 'trigger' => $this->watchOf('chat_unanswered', 30, 'minutes', ['teams' => [$team->publicId()]]), 'graph' => self::chain([self::waitStep()])])['flow']);
    $path = $this->api('/'.$flow->publicId());
    expect($this->actingAs($this->owner)->getJson($path)->assertOk()->json('issues'))->toBe([]);

    $this->inside(fn () => $team->delete());

    expect($this->getJson($path)->assertOk()->json('issues'))->toBe(['trigger' => ['Uno de los equipos que elegiste ya no existe.']]);
    $this->postJson($path.'/publish', ['activate' => true])->assertUnprocessable();
});

it('dice si el equipo, la persona o el resultado de un paso ya no existen', function (Closure $step, string $says, string $state) {
    [$node, $remove] = $step($this);
    $flow = $this->waitingFlow($this->watchOf('chat_unanswered', 30, 'minutes'), $state === 'stopped' ? [$node] : [$node, self::messageStep()]);
    expect(wscRow($this, $flow)['health']['state'])->toBe('waiting');

    $this->inside($remove);

    expect(wscRow($this, $flow)['health'])->toMatchArray(['state' => $state, 'cause' => 'gone', 'message' => $says, 'action' => ['label' => 'Elegir otro', 'path' => 'flujos/'.$flow->publicId().'?paso=x']]);
})->with([
    'equipo, y es lo único que hace' => [function ($test) {
        $team = $test->team('Ventas', $test->seller('Ana'));

        return [['id' => 'x', 'type' => 'assign_agent', 'config' => ['mode' => 'team', 'team_id' => $team->publicId()]], fn () => $team->delete()];
    }, 'El equipo al que le pasa el chat ya no existe: elige otro.', 'stopped'],
    'persona, y hace algo más' => [function ($test) {
        $user = $test->seller('Ana');

        return [['id' => 'x', 'type' => 'assign_agent', 'config' => ['mode' => 'user', 'user_id' => $user->publicId()]], fn () => $test->ws->users()->detach($user->id)];
    }, 'La persona a la que le pasa el chat ya no está en tu equipo: elige otra.', 'review'],
]);

it('una sin nada elegido nunca dice que falta algo', function () {
    $flow = $this->waitingFlow($this->watchOf('chat_unanswered', 30, 'minutes'));

    expect(wscRow($this, $flow)['health'])->toMatchArray(['state' => 'waiting', 'cause' => null]);
});
