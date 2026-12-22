<?php

use App\Domain\Contacts\Queries\ProfileQuery;
use App\Domain\Flows\Actions\ChangeFlowStatus;
use App\Domain\Flows\Actions\PublishFlow;
use App\Domain\Flows\Actions\SaveFlow;
use App\Domain\Flows\Models\Flow;
use App\Domain\Messaging\Testing\FakeMessageDispatcher;
use App\Domain\Payments\Actions\SettlePaymentLink;
use App\Domain\Payments\Data\GatewayPayment;
use App\Domain\Payments\Models\PaymentAccount;
use App\Domain\Payments\Models\PaymentLink;
use App\Domain\Webhooks\Models\WebhookSubscription;
use App\Domain\Webhooks\Support\SubscriptionIndex;
use App\Ingest\Events\EventIngested;
use App\Ingest\Schema\SchemaRegistry;
use App\Support\Tenancy\CurrentWorkspace;
use Carbon\CarbonImmutable;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use Tests\Feature\Flows\Support\FlowFixtures;

uses(FlowFixtures::class);

/* «Cobro pagado» y «Cobro vencido» (0.80.0, eventos.md §4.6): mueven automatizaciones y webhooks, y cuentan en la persona. */

beforeEach(function () {
    $this->flowWorld();
    $this->ws->forceFill(['currency' => 'COP'])->save();
    $this->in = fn (callable $fn) => app(CurrentWorkspace::class)->run($this->ws, $fn);
    $this->hooks = [];
    Http::fake(['https://hooks.prueba.test/*' => function (HttpRequest $r) {
        $this->hooks[] = json_decode($r->body(), true);

        return Http::response('ok');
    }, 'https://api.mercadopago.com/*' => Http::response(['results' => [], 'paging' => ['total' => 0]])]);
    $this->events = [];
    Event::listen(function (EventIngested $e) {
        if (str_starts_with($e->event, 'payment_link.')) {
            $this->events[] = [$e->event, $e->contactId, $e->envelope['properties']];
        }
    });
    $this->account = ($this->in)(fn () => PaymentAccount::query()->create(['workspace_id' => $this->ws->id, 'provider' => 'mercadopago', 'name' => 'MP', 'mode' => 'production', 'currency' => 'COP',
        'country' => 'CO', 'is_default' => true, 'status' => 'active', 'config' => ['access_token' => 'x'], 'external_id' => '1']));
    $this->link = fn (array $more = []) => ($this->in)(fn () => PaymentLink::query()->forceCreate($more + ['workspace_id' => $this->ws->id, 'payment_account_id' => $this->account->id, 'provider' => 'mercadopago',
        'contact_id' => $this->contact->id, 'kind' => 'payment', 'concept' => 'Consulta de Ana', 'amount' => '80000.00', 'currency' => 'COP', 'status' => 'pending', 'created_via' => 'inbox',
        'expires_at' => now()->subHours(2), 'created_at' => now()->subDays(3)]));
    $this->pay = fn (PaymentLink $link, string $amount) => ($this->in)(fn () => app(SettlePaymentLink::class)->handle($link,
        new GatewayPayment(id: 'p'.$link->id, status: 'approved', amount: $amount, currency: 'COP', reference: $link->id, method: 'pse', paidAt: CarbonImmutable::now())));
});

it('un cobro pagado sale una vez, sin el concepto, y suma en la persona aparte de sus pedidos', function () {
    $orders = (int) $this->contact->refresh()->getAttribute('orders_count');
    $link = ($this->link)(['created_via' => 'ai']);
    ($this->pay)($link, '80000.00');
    ($this->pay)($link->refresh(), '80000.00');
    ($this->pay)(($this->link)(['concept' => 'Control', 'amount' => '20000.00']), '20000.00');
    expect($this->events)->toHaveCount(2)->and($this->events[0])->toBe(['payment_link.paid', $this->contact->id, ['payment_link_id' => $link->publicId(), 'kind' => 'payment', 'amount' => '80000.00',
        'currency' => 'COP', 'provider' => 'mercadopago', 'source' => 'ai', 'payment_method' => 'pse']]);
    $stats = ($this->in)(fn () => app(ProfileQuery::class)->header($this->ws, $this->contact->refresh()))['stats'];
    expect($stats['charges_count'])->toBe(2)->and((float) $stats['charges_total'])->toBe(100000.0)->and($stats['orders_count'])->toBe($orders);
});

it('un cobro vencido avisa una vez; no si ya hay otro igual, si es de una cita o si no tiene persona', function () {
    ($this->in)(fn () => WebhookSubscription::query()->create(['workspace_id' => $this->ws->id, 'name' => 'X', 'url' => 'https://hooks.prueba.test/a', 'events' => ['*'],
        'include_pii' => false, 'secret' => 'whsec_prueba', 'status' => 'active', 'consecutive_failures' => 0]));
    SubscriptionIndex::forget($this->ws->id);
    $link = ($this->link)();
    ($this->link)(['concept' => 'Plan']);
    ($this->link)(['concept' => 'Plan', 'expires_at' => now()->addDay(), 'created_at' => now()]);
    ($this->link)(['concept' => 'Cita', 'booking_id' => '01JEAAAAAAAAAAAAAAAAAAAAAA']);
    ($this->link)(['concept' => 'Sin persona', 'contact_id' => null]);
    $fresh = ($this->link)(['concept' => 'Recién vencido', 'expires_at' => now()->subMinutes(10)]);
    $this->artisan('igr:payments:check')->assertSuccessful();
    $this->artisan('igr:payments:check')->assertSuccessful();
    expect($this->events)->toHaveCount(1)->and($this->events[0][0])->toBe('payment_link.expired')->and($this->events[0][2]['payment_link_id'])->toBe($link->publicId())
        ->and(($this->in)(fn () => PaymentLink::query()->where('status', 'expired')->count()))->toBe(4)->and(($this->in)(fn () => $fresh->refresh()->status))->toBe('pending');
    // El webhook sí dice cada enlace que venció, una sola vez y sin el concepto.
    $sent = array_values(array_filter($this->hooks, fn (array $h) => $h['event'] === 'payment_link.expired'));
    expect($sent)->toHaveCount(4)->and(array_unique(array_column($sent, 'id')))->toHaveCount(4)->and($sent[0]['data'])->not->toHaveKey('concept');
});

it('«Se venció un cobro» dispara una automatización y su mensaje dice qué se cobraba y cuánto', function () {
    $fake = FakeMessageDispatcher::install();
    ($this->in)(function () {
        $tpl = DB::table('templates')->where('workspace_id', $this->ws->id)->where('channel', 'email')->first();
        DB::table('templates')->where('id', $tpl->id)->update(['subject' => 'Tu cobro', 'body_html' => '<p>{{ cobro.concepto }}</p>']);
        $flow = app(SaveFlow::class)->handle(null, ['name' => 'Cobro vencido', 'trigger' => ['type' => 'event', 'event' => 'payment_link.expired'], 'reentry_policy' => ['mode' => 'always'],
            'graph' => ['nodes' => [['id' => 'trigger', 'type' => 'trigger', 'config' => []], ['id' => 'm1', 'type' => 'send_email', 'config' => ['template_id' => 'tpl_'.$tpl->id, 'kind' => 'marketing']]],
                'edges' => [['from' => 'trigger', 'to' => 'm1']]]])['flow'];
        app(PublishFlow::class)->handle($flow);
        app(ChangeFlowStatus::class)->handle($flow->refresh(), Flow::ACTIVE);
    });
    ($this->link)();
    $this->artisan('igr:payments:check')->assertSuccessful();
    expect($fake->dispatched)->toHaveCount(1)->and($fake->dispatched[0]->context['cobro'])->toBe(['concepto' => 'Consulta de Ana', 'valor' => '80000.00', 'moneda' => 'COP']);
});

it('los eventos son del contrato v22 y solo los genera el hub', function () {
    foreach (['payment_link.paid', 'payment_link.expired'] as $event) {
        expect(SchemaRegistry::isHubOnly($event))->toBeTrue()->and(app(SchemaRegistry::class)->isKnownEvent($event))->toBeTrue();
    }
});
