<?php

use App\Domain\Agency\Queries\MoneyGenerated;
use App\Domain\Messaging\Models\Message;
use App\Domain\Payments\Models\PaymentLink;
use App\Domain\Services\Leads\Jobs\SendLeadConversion;
use App\Domain\Services\Leads\Models\Lead;
use App\Domain\Services\Leads\Models\LeadActivity;
use App\Domain\Services\Leads\Support\Pipelines;
use App\Domain\Workspaces\Enums\WorkspaceRole;
use App\Domain\Workspaces\Models\AuditLog;
use App\Support\Tenancy\CurrentWorkspace;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Tests\Feature\Messaging\Support\MessagingFixtures;

uses(MessagingFixtures::class);

/*
 * «Anotar un pago» en un lead (0.85.0, modulos.md M18): lo que pagó en efectivo, por transferencia o con datáfono. Gana el lead, cuenta
 * en las ventas el día en que se anota y se puede deshacer. Al cliente no se le escribe nada.
 */
beforeEach(function () {
    $this->setUpMessaging();
    $this->travelTo(CarbonImmutable::parse('2026-11-18 10:00:00', 'America/Bogota'));
    $this->ws->forceFill(['currency' => 'COP', 'vertical' => 'professional'])->save();
    $this->owner->forceFill(['name' => 'Laura Gómez'])->save();
    $this->in = fn (callable $fn) => app(CurrentWorkspace::class)->run($this->ws, $fn);
    $this->api = "/api/w/{$this->ws->publicId()}";
    Http::fake(['graph.test/*' => Http::response(['messages' => [['id' => 'wamid.X']]])]);
    Queue::fake([SendLeadConversion::class]);
    $this->lead = ($this->in)(fn () => Lead::query()->create([
        'workspace_id' => $this->ws->id, 'pipeline_id' => Pipelines::default($this->ws->id)->id, 'contact_id' => $this->contact->id, 'stage' => 'contacted', 'owner_id' => $this->owner->id,
        'origin' => 'whatsapp', 'service' => 'Diseño del logo', 'score' => 40, 'temperature' => 'warm', 'score_reasons' => [], 'source' => ['channel' => 'whatsapp'], 'last_activity_at' => now(),
        'value_ws' => '500000.00',
    ]));
    $this->note = function (array $data = [], $as = null, ?Lead $lead = null) {
        $response = $this->actingAs($as ?? $this->owner)->postJson("{$this->api}/leads/".($lead ?? $this->lead)->publicId().'/payments', $data + ['amount' => 150000, 'method' => 'cash', 'client_id' => (string) Str::uuid()]);
        $this->lead->refresh();

        return $response;
    };
    $this->undo = function (PaymentLink $link, $as = null) {
        $response = $this->actingAs($as ?? $this->owner)->postJson("{$this->api}/payments/links/{$link->publicId()}/undo");
        $this->lead->refresh();

        return $response;
    };
    $this->sold = function (string $from, string $to): array {
        $m = app(MoneyGenerated::class)->forWorkspace($this->ws, CarbonImmutable::parse($from, 'America/Bogota'), CarbonImmutable::parse($to, 'America/Bogota'));

        return [(float) $m['store_total'], $m['store_orders']];
    };
    $this->last = fn (): PaymentLink => ($this->in)(fn () => PaymentLink::query()->orderByDesc('id')->firstOrFail());
});

it('anota lo que pagó en efectivo: gana el lead, suma lo pagado y queda en Cobros y en su historia', function () {
    ($this->note)(['note' => 'Recibió Marta en caja'])->assertCreated()
        ->assertJsonPath('link.provider', 'manual')->assertJsonPath('link.status', 'paid')->assertJsonPath('link.amount', '150000.00')->assertJsonPath('link.payment_method', 'efectivo')
        ->assertJsonPath('link.concept', 'Diseño del logo')->assertJsonPath('link.note', 'Recibió Marta en caja')->assertJsonPath('link.can_undo', true)->assertJsonPath('link.url', null)
        ->assertJsonCount(1, 'links')->assertJsonPath('links.0.can_undo', true);
    expect($this->lead->stage)->toBe('won')->and($this->lead->won_by_payment)->toBeTrue()->and($this->lead->value_ws)->toBe('500000.00')
        ->and(($this->sold)('2026-11-01', '2026-12-01'))->toBe([150000.0, 1]);

    $link = ($this->last)();
    expect($link->created_by)->toBe($this->owner->id)->and($link->currency)->toBe('COP')->and($link->counts_in)->toBe('lead')
        ->and(DB::table('payment_links')->value('note'))->not->toContain('Marta')
        // Al cliente no se le escribe nada: quien lo anotó habló con él.
        ->and(Message::withoutGlobalScopes()->count())->toBe(0);
    Http::assertNotSent(fn ($r) => str_contains($r->url(), 'graph.test'));

    $detail = $this->getJson("{$this->api}/leads/{$this->lead->publicId()}")->assertOk()->assertJsonPath('paid', '150000.00')->assertJsonPath('won_by_payment', true);
    expect($detail->json('activities.0'))->toMatchArray(['kind' => 'stage', 'actor' => 'user', 'actor_name' => 'Laura Gómez'])
        ->and($detail->json('activities.0.data.why'))->toBe('Pagó $150.000 (efectivo)');
    $this->getJson("{$this->api}/payments/links?state=all")->assertOk()->assertJsonCount(1, 'data')
        ->assertJsonPath('data.0.manual', true)->assertJsonPath('data.0.origin', 'lead')->assertJsonPath('data.0.sent_by.name', 'Laura Gómez')->assertJsonPath('data.0.can_undo', true);
    // En la auditoría queda quién lo anotó, no que «el cliente pagó un enlace».
    $audit = AuditLog::withoutGlobalScopes()->where('action', 'like', 'payments.%')->get();
    expect($audit->pluck('action')->all())->toBe(['payments.recorded'])->and($audit[0]->user_id)->toBe($this->owner->id)
        ->and($audit[0]->changes)->toMatchArray(['amount' => '150000.00', 'method' => 'cash', 'lead' => $this->lead->publicId()]);
});

it('el resto suma el día en que se anota, y cada pago queda en la historia', function () {
    ($this->note)()->assertCreated();
    $this->travelTo(CarbonImmutable::parse('2026-12-03 15:00', 'America/Bogota'));
    ($this->note)(['amount' => 350000, 'method' => 'transfer'])->assertCreated()->assertJsonPath('link.payment_method', 'transferencia');
    expect(($this->sold)('2026-11-01', '2026-12-01'))->toBe([150000.0, 1])->and(($this->sold)('2026-12-01', '2027-01-01'))->toBe([350000.0, 1])
        ->and($this->lead->value_ws)->toBe('500000.00');
    $this->getJson("{$this->api}/leads/{$this->lead->publicId()}")->assertOk()->assertJsonPath('paid', '500000.00')
        ->assertJsonPath('activities.0.kind', 'payment')->assertJsonPath('activities.0.data', ['amount' => '350000.00', 'method' => 'transferencia'])->assertJsonPath('activities.0.actor_name', 'Laura Gómez');
});

it('con el valor completo del negocio se sabe cuánto falta', function () {
    $this->lead->forceFill(['value_ws' => null])->save();
    ($this->note)(['value' => 800000])->assertCreated();
    expect($this->lead->value_ws)->toBe('800000.00')->and(($this->sold)('2026-11-01', '2026-12-01'))->toBe([150000.0, 1]);
    // Un valor menor que lo que ya pagó no lo baja de ahí.
    ($this->note)(['value' => 100000, 'amount' => 50000])->assertCreated();
    expect($this->lead->value_ws)->toBe('200000.00')->and(($this->sold)('2026-11-01', '2026-12-01'))->toBe([200000.0, 1]);
    ($this->note)(['value' => -1])->assertUnprocessable()->assertJsonValidationErrors('value');
});

it('tocar dos veces no anota dos pagos', function () {
    $id = (string) Str::uuid();
    ($this->note)(['client_id' => $id])->assertCreated();
    ($this->note)(['client_id' => $id])->assertOk()->assertJsonCount(1, 'links');
    expect(PaymentLink::withoutGlobalScopes()->count())->toBe(1)->and(($this->sold)('2026-11-01', '2026-12-01'))->toBe([150000.0, 1])
        ->and(AuditLog::withoutGlobalScopes()->where('action', 'payments.recorded')->count())->toBe(1);
});

it('deshacerlo lo devuelve a la etapa de antes y lo saca de las ventas, una sola vez', function () {
    ($this->note)();
    $link = ($this->last)();
    ($this->undo)($link)->assertOk()->assertJsonPath('link.status', 'cancelled')->assertJsonPath('link.can_undo', false);
    expect($this->lead->stage)->toBe('contacted')->and($this->lead->won_at)->toBeNull()->and($this->lead->value_ws)->toBe('500000.00')
        ->and(($this->sold)('2026-11-01', '2026-12-01'))->toBe([0.0, 0]);
    $why = ($this->in)(fn () => LeadActivity::query()->where('kind', 'stage')->orderByDesc('id')->firstOrFail()->data['why']);
    expect($why)->toBe('Se deshizo el pago que se había anotado');
    ($this->undo)($link)->assertUnprocessable()->assertJsonValidationErrors(['status' => 'Ese pago ya se deshizo.']);
    expect(AuditLog::withoutGlobalScopes()->where('action', 'payments.record_undone')->count())->toBe(1);
});

it('con otro pago vivo, deshacer uno solo baja eso', function () {
    ($this->note)();
    ($this->note)(['amount' => 200000, 'method' => 'card_reader']);
    ($this->undo)(($this->last)())->assertOk();
    expect($this->lead->stage)->toBe('won')->and(($this->sold)('2026-11-01', '2026-12-01'))->toBe([150000.0, 1]);
    $this->getJson("{$this->api}/leads/{$this->lead->publicId()}")->assertOk()->assertJsonPath('activities.0.kind', 'payment')->assertJsonPath('activities.0.data', ['back' => '200000.00', 'undone' => true]);
});

it('al que ganó el equipo solo le cuenta cuánto va pagado: su venta ya sumó con su valor', function () {
    $this->actingAs($this->owner)->postJson("{$this->api}/leads/{$this->lead->publicId()}/stage", ['stage' => 'won', 'value' => 500000])->assertOk();
    ($this->note)()->assertCreated();
    expect($this->lead->won_by_payment)->toBeFalse()->and(($this->sold)('2026-11-01', '2026-12-01'))->toBe([500000.0, 1]);
    $this->getJson("{$this->api}/leads/{$this->lead->publicId()}")->assertOk()->assertJsonPath('paid', '150000.00')->assertJsonPath('won_by_payment', false);
    ($this->undo)(($this->last)())->assertOk();
    expect($this->lead->stage)->toBe('won')->and(($this->sold)('2026-11-01', '2026-12-01'))->toBe([500000.0, 1]);
});

it('uno perdido que paga vuelve como ganado; el que ganó un pedido no los lleva', function () {
    $this->actingAs($this->owner)->postJson("{$this->api}/leads/{$this->lead->publicId()}/stage", ['stage' => 'lost', 'lost_reason' => 'Precio'])->assertOk();
    ($this->note)()->assertCreated();
    expect($this->lead->stage)->toBe('won')->and($this->lead->lost_at)->toBeNull()->and($this->lead->lost_reason)->toBeNull();

    $this->lead->forceFill(['won_order_id' => strtoupper((string) Str::ulid())])->save();
    ($this->note)()->assertUnprocessable()->assertJsonValidationErrors('status');
    expect(PaymentLink::withoutGlobalScopes()->count())->toBe(1);
});

it('lo anota quien puede abrir el lead; pasado un día, lo deshace quien administra los servicios', function () {
    $seller = $this->addMember($this->ws, WorkspaceRole::Agent);
    $viewer = $this->addMember($this->ws, WorkspaceRole::Viewer);
    ($this->note)([], $seller)->assertNotFound();
    ($this->note)([], $viewer)->assertForbidden();
    $this->lead->forceFill(['owner_id' => $seller->id])->save();
    ($this->note)([], $seller)->assertCreated();
    $link = ($this->last)();
    ($this->undo)($link, $viewer)->assertForbidden();
    $this->travel(25)->hours();
    $this->actingAs($seller)->getJson("{$this->api}/leads/{$this->lead->publicId()}")->assertOk()->assertJsonPath('charges.links.0.can_undo', false);
    ($this->undo)($link, $seller)->assertForbidden();
    $this->actingAs($this->owner)->getJson("{$this->api}/leads/{$this->lead->publicId()}")->assertOk()->assertJsonPath('charges.links.0.can_undo', true);
    ($this->undo)($link)->assertOk();
});

it('valida lo que se anota y no deja deshacer por aquí lo que no se anotó aquí', function () {
    ($this->note)(['amount' => 0])->assertUnprocessable()->assertJsonValidationErrors('amount');
    ($this->note)(['amount' => 'mucho'])->assertUnprocessable()->assertJsonValidationErrors('amount');
    ($this->note)(['method' => 'cheque'])->assertUnprocessable()->assertJsonValidationErrors('method');
    ($this->note)(['client_id' => null])->assertUnprocessable()->assertJsonValidationErrors('client_id');
    ($this->note)(['note' => str_repeat('x', 256)])->assertUnprocessable()->assertJsonValidationErrors('note');
    expect(PaymentLink::withoutGlobalScopes()->count())->toBe(0);

    $made = fn (array $extra): PaymentLink => ($this->in)(fn () => PaymentLink::query()->create($extra + ['workspace_id' => $this->ws->id, 'contact_id' => $this->contact->id, 'lead_id' => $this->lead->id, 'kind' => 'payment',
        'concept' => 'Logo', 'amount' => '1000.00', 'currency' => 'COP', 'status' => 'paid', 'paid_at' => now(), 'paid_amount' => '1000.00', 'counts_in' => 'lead']));
    foreach ([['provider' => 'wompi', 'created_via' => 'lead'], ['provider' => 'manual', 'created_via' => 'booking']] as $other) {
        ($this->undo)($made($other))->assertNotFound();
    }
    expect(PaymentLink::withoutGlobalScopes()->where('status', 'paid')->count())->toBe(2);
});

it('otro negocio no anota ni deshace pagos de este', function () {
    ($this->note)();
    $link = ($this->last)();
    $other = $this->userWith2fa();
    $theirs = $this->workspaceFor($other, 'Otro negocio');
    $this->actingAs($other)->postJson("/api/w/{$theirs->publicId()}/leads/{$this->lead->publicId()}/payments", ['amount' => 1, 'method' => 'cash', 'client_id' => (string) Str::uuid()])->assertNotFound();
    $this->actingAs($other)->postJson("/api/w/{$theirs->publicId()}/payments/links/{$link->publicId()}/undo")->assertNotFound();
    expect(PaymentLink::withoutGlobalScopes()->sole()->status)->toBe('paid');
});
