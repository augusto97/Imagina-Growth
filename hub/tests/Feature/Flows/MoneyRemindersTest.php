<?php

use App\Domain\Commerce\Models\StoreSubscription;
use App\Domain\Contacts\Models\Contact;
use App\Domain\Flows\Models\FlowRunStep;
use App\Domain\Messaging\Jobs\SendMessageJob;
use App\Domain\Messaging\Models\Message;
use App\Domain\Payments\Models\PaymentLink;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Tests\Feature\Flows\Support\WaitingFlows;

uses(WaitingFlows::class);

/*
 * Una automatización que recuerda un pago (0.93.0, cumplimiento.md §4.1), con el despachador de verdad: aunque salga como un aviso, nunca a quien se
 * dio de baja, siempre en horario legal y una vez al día por lo que se cobra.
 */

beforeEach(function () {
    Queue::fake([SendMessageJob::class]);
    $this->waitingWorld(real: true); // miércoles 18 de noviembre, 10:00
});

/** @param array<string, mixed> $attrs */
function mrmLink($test, array $attrs = [], ?Contact $contact = null): PaymentLink
{
    $link = $test->inside(fn () => PaymentLink::query()->create(['workspace_id' => $test->ws->id, 'provider' => 'wompi', 'contact_id' => ($contact ?? $test->contact)->id, 'kind' => 'payment',
        'concept' => 'Diseño del logo', 'amount' => '150000.00', 'currency' => 'COP', 'status' => 'pending', 'external_id' => Str::random(8), 'url' => 'https://checkout.wompi.co/l/'.Str::random(6),
        'expires_at' => now()->addDays(10)]));
    $test->inside(fn () => PaymentLink::query()->whereKey($link->id)->update($attrs + ['reminded_at' => null]));

    return $link->refresh();
}

/** @return list<Message> los mensajes que salieron de una automatización, en orden */
function mrmSent($test): array
{
    return $test->inside(fn () => Message::query()->where('source_type', 'flow')->orderBy('id')->get()->all());
}

function mrmLast($test): FlowRunStep
{
    return $test->inside(fn () => FlowRunStep::query()->where('node_id', 'wa')->orderByDesc('id')->firstOrFail());
}

function mrmRun($test, Message $message): Message
{
    $test->inside(fn () => app()->call([new SendMessageJob($test->ws->id, $message->id), 'handle']));

    return $test->inside(fn () => $message->fresh());
}

it('sale como un aviso aunque la persona no haya pedido promociones, y queda anotado que hoy ya se le recordó', function () {
    $quiet = $this->flowContact('sin@permiso.com', '+573007654321', []);
    $this->waitingFlow($this->watchOf('payment_link_unpaid', 1, 'days'), [$this->messageStep()]);
    $link = mrmLink($this, contact: $quiet);

    $this->later(1460);

    expect(mrmSent($this))->toHaveCount(1)->and(mrmSent($this)[0]->payload['reminder'])->toBeTrue()
        ->and($this->inside(fn () => $link->fresh())->reminded_at->equalTo(now()->startOfSecond()))->toBeTrue();
});

it('a quien se dio de baja no le llega, y el recorrido lo dice', function () {
    $this->inside(fn () => DB::table('suppressions')->insert(['workspace_id' => $this->ws->id, 'channel' => 'whatsapp', 'value_bidx' => $this->contact->phone_bidx,
        'reason' => 'unsubscribe', 'created_at' => now()]));
    $this->waitingFlow($this->watchOf('payment_link_unpaid', 1, 'days'), [$this->messageStep()]);
    $link = mrmLink($this);

    $this->later(1460);

    expect(mrmSent($this))->toBe([])->and(mrmLast($this)->outcome)->toBe('denied')->and(mrmLast($this)->details['reason'])->toBe('unsubscribed')
        ->and($this->inside(fn () => $link->fresh())->reminded_at)->toBeNull();
});

it('fuera del horario legal espera a que abra', function () {
    $this->travelTo(CarbonImmutable::parse('2026-11-18 20:30:00', 'America/Bogota'));
    $this->waitingFlow($this->watchOf('payment_link_unpaid', 1, 'days'), [$this->messageStep()]);
    mrmLink($this);

    $this->later(1460); // jueves, 8:50 de la noche
    expect(mrmSent($this))->toBe([])->and(mrmLast($this)->outcome)->toBe('deferred')->and(mrmLast($this)->details['reason'])->toBe('outside_hours');

    $this->travelTo(CarbonImmutable::parse('2026-11-20 07:01:00', 'America/Bogota'));
    $this->flowTick();
    expect(mrmSent($this))->toHaveCount(1);
});

it('si el equipo se lo recordó hoy, espera a mañana; y si paga entretanto, no sale', function (bool $pays) {
    $this->waitingFlow($this->watchOf('payment_link_unpaid', 1, 'days'), [$this->messageStep()]);
    $link = mrmLink($this);
    $this->travelTo(CarbonImmutable::parse('2026-11-19 09:00:00', 'America/Bogota'));
    $this->inside(fn () => PaymentLink::query()->whereKey($link->id)->update(['reminded_at' => now()]));

    $this->later(80);
    expect(mrmSent($this))->toBe([])->and(mrmLast($this)->details['reason'])->toBe('already_today')
        ->and($this->inside(fn () => $this->runs()[0]->next_run_at)->setTimezone('America/Bogota')->format('Y-m-d H:i'))->toBe('2026-11-20 07:00');

    if ($pays) {
        $this->inside(fn () => PaymentLink::query()->whereKey($link->id)->update(['status' => 'paid', 'paid_at' => now()]));
    }
    $this->travelTo(CarbonImmutable::parse('2026-11-20 07:01:00', 'America/Bogota'));
    $this->flowTick();
    expect(mrmSent($this))->toHaveCount($pays ? 0 : 1)->and($this->runs()[0]->exit_reason)->toBe($pays ? 'not_needed' : 'completed');
})->with(['sigue sin pagar' => false, 'pagó' => true]);

it('dos automatizaciones por el mismo enlace no le escriben dos veces el mismo día', function () {
    foreach (['Una', 'Otra'] as $name) {
        $this->waitingFlow($this->watchOf('payment_link_unpaid', 1, 'days'), [$this->messageStep()], ['name' => $name]);
    }
    mrmLink($this);

    $this->later(1460);
    expect(mrmSent($this))->toHaveCount(1);
    $this->later(5 * 60);
    expect(mrmSent($this))->toHaveCount(1);
    $this->travelTo(CarbonImmutable::parse('2026-11-20 07:01:00', 'America/Bogota'));
    $this->flowTick();
    expect(mrmSent($this))->toHaveCount(2);
});

it('la suscripción que se renueva sigue las mismas reglas', function () {
    $this->waitingFlow($this->watchOf('subscription_renews', 5, 'days'), [$this->messageStep()]);
    $row = $this->inside(fn () => StoreSubscription::query()->create(['workspace_id' => $this->ws->id, 'site_id' => $this->site->id, 'external_id' => '901', 'contact_id' => $this->contact->id, 'status' => 'active',
        'next_payment_at' => now()->addDays(7)->addHours(5), 'dated_at' => now(), 'total' => '45000.00', 'currency' => 'COP', 'as_of' => now()]));
    $this->travelTo(CarbonImmutable::parse('2026-11-20 08:00:00', 'America/Bogota'));
    $this->inside(fn () => StoreSubscription::query()->whereKey($row->id)->update(['reminded_at' => now()]));

    $this->later(180);
    expect(mrmLast($this)->details['reason'])->toBe('already_today');
    $this->travelTo(CarbonImmutable::parse('2026-11-21 08:01:00', 'America/Bogota')); // sábado, abre a las 8
    $this->flowTick();
    expect(mrmSent($this))->toHaveCount(1)->and($this->inside(fn () => $row->fresh())->reminded_at->isToday())->toBeTrue();
});

it('lo que ya estaba en la fila se vuelve a mirar al salir', function (Closure $meanwhile, string $status, string $reason) {
    $this->waitingFlow($this->watchOf('payment_link_unpaid', 1, 'days'), [$this->messageStep()]);
    $link = mrmLink($this);
    $this->later(1460);
    [$message] = mrmSent($this);

    $meanwhile($this, $link);
    $now = mrmRun($this, $message);

    expect($now->status)->toBe($status)->and($now->policy_reason)->toBe($reason);
})->with([
    'pagó en ese segundo' => [fn ($t, $link) => $t->inside(fn () => PaymentLink::query()->whereKey($link->id)->update(['status' => 'paid', 'paid_at' => now()])), 'denied', 'not_needed'],
    'se dio de baja' => [fn ($t) => $t->inside(fn () => DB::table('suppressions')->insert(['workspace_id' => $t->ws->id, 'channel' => 'whatsapp',
        'value_bidx' => $t->contact->phone_bidx, 'reason' => 'unsubscribe', 'created_at' => now()])), 'denied', 'unsubscribed'],
    'se hizo de noche' => [fn ($t) => $t->travelTo(CarbonImmutable::parse('2026-11-19 19:30:00', 'America/Bogota')), 'deferred', 'outside_hours'],
]);
