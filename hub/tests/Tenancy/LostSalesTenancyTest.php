<?php

use App\Domain\Contacts\Models\Contact;
use App\Domain\Inbox\LostSales\LostSales;
use App\Domain\Messaging\Models\ChannelAccount;
use App\Domain\Messaging\Models\Conversation;
use App\Domain\Messaging\Testing\FakeMessageDispatcher;
use App\Support\Pii\BlindIndex;
use App\Support\Tenancy\CurrentWorkspace;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/*
 * «Ventas que se quedaron en los chats» (0.50.0, hub/CLAUDE.md §4): los chats, los pedidos, el informe y las
 * recuperaciones de un espacio de trabajo no se ven ni se cuentan desde otro.
 */
beforeEach(function () {
    $this->travelTo(CarbonImmutable::parse('2026-12-10 10:00:00', 'America/Bogota'));
    foreach (['a', 'b'] as $k) {
        $owner = $this->userWith2fa();
        $ws = $this->workspaceFor($owner, "Tienda {$k}");
        $ws->forceFill(['country' => 'CO', 'timezone' => 'America/Bogota', 'currency' => 'COP'])->save();
        [$site] = $this->connectedSite($ws);
        [$account, $contact] = app(CurrentWorkspace::class)->run($ws, function () use ($ws, $k) {
            $account = ChannelAccount::query()->create(['workspace_id' => $ws->id, 'channel' => 'whatsapp', 'provider' => 'meta_cloud',
                'display_name' => 'WA', 'status' => 'active', 'is_default' => true, 'external_id' => "300{$k}"]);
            $contact = Contact::query()->create(['workspace_id' => $ws->id, 'first_name' => 'Ana '.$k, 'country' => 'CO', 'phone' => '+573001234567',
                'phone_bidx' => BlindIndex::phone($ws->id, '+573001234567')]);
            Conversation::query()->create(['workspace_id' => $ws->id, 'contact_id' => $contact->id, 'channel_account_id' => $account->id, 'status' => 'open',
                'intent' => 'purchase', 'purchase_intent_at' => now()->subDays(2), 'window_expires_at' => now()->addHours(20),
                'last_inbound_at' => now()->subDays(2), 'last_message_at' => now()->subDays(2)]);

            return [$account, $contact];
        });
        $this->{$k} = (object) ['owner' => $owner, 'ws' => $ws, 'site' => $site, 'account' => $account, 'contact' => $contact,
            'api' => "/api/w/{$ws->publicId()}"];
    }
});

function lstOrder(object $side, int $total, bool $paid): void
{
    DB::table('orders')->insert(['id' => strtoupper((string) Str::ulid()), 'workspace_id' => $side->ws->id, 'site_id' => $side->site->id,
        'contact_id' => $side->contact->id, 'external_id' => '1042', 'number' => '1042', 'status' => $paid ? 'processing' : 'on-hold',
        'is_paid' => $paid, 'paid_at' => $paid ? now() : null, 'currency' => 'COP', 'total' => $total, 'total_ws' => $total,
        'created_at' => now()->subDays(2), 'updated_at' => now()]);
}

it('el informe y la lista solo muestran los chats del espacio de trabajo', function () {
    lstOrder($this->a, 300000, false);

    $this->actingAs($this->b->owner)->getJson("{$this->a->api}/inbox/lost-sales?days=30")->assertNotFound();
    $this->actingAs($this->b->owner)->getJson("{$this->a->api}/one-by-one?source=lost_sales:30")->assertNotFound();

    // El pedido sin pagar de A (con el mismo número que podría tener B) no le da valor a B.
    $this->actingAs($this->a->owner)->getJson("{$this->a->api}/inbox/lost-sales?days=30")->assertOk()
        ->assertJsonPath('data.chats', 1)->assertJsonPath('data.value', '300000.00');
    $this->actingAs($this->b->owner)->getJson("{$this->b->api}/inbox/lost-sales?days=30")->assertOk()
        ->assertJsonPath('data.chats', 1)->assertJsonPath('data.value', '0.00');

    $items = $this->actingAs($this->b->owner)->getJson("{$this->b->api}/one-by-one?source=lost_sales:30")->assertOk()->json('items');
    expect($items)->toHaveCount(1)->and($items[0]['contact']['id'])->toBe($this->b->contact->publicId());
});

it('el pago en un espacio de trabajo no saca a la persona del otro', function () {
    lstOrder($this->a, 300000, true);

    $rows = fn (object $side) => app(CurrentWorkspace::class)->run($side->ws, fn () => app(LostSales::class)->rows($side->ws, 30, CarbonImmutable::now()));
    expect($rows($this->a))->toBe([])
        ->and(array_column($rows($this->b), 'contact_id'))->toBe([$this->b->contact->id]);
});

it('la recuperación se guarda y se cuenta solo en su espacio de trabajo', function () {
    $fake = FakeMessageDispatcher::install();
    // Desde B no se le escribe a la persona de A.
    $this->actingAs($this->b->owner)->postJson("{$this->b->api}/one-by-one/send", ['source' => 'lost_sales:30', 'contact' => $this->a->contact->publicId(),
        'text' => 'Hola Ana', 'client_id' => (string) Str::uuid()])->assertNotFound();
    expect($fake->dispatched)->toBeEmpty();

    $this->actingAs($this->b->owner)->postJson("{$this->b->api}/one-by-one/send", ['source' => 'lost_sales:30', 'contact' => $this->b->contact->publicId(),
        'text' => 'Hola Ana', 'client_id' => (string) Str::uuid()])->assertCreated();
    expect(DB::table('chat_recoveries')->pluck('workspace_id')->all())->toBe([$this->b->ws->id]);

    // A paga un pedido: no es una venta recuperada de B.
    lstOrder($this->a, 135000, true);
    $this->actingAs($this->b->owner)->getJson("{$this->b->api}/inbox/lost-sales?days=30")->assertOk()
        ->assertJsonPath('data.recovered.sent', 1)->assertJsonPath('data.recovered.chats', 0);
    $this->actingAs($this->a->owner)->getJson("{$this->a->api}/inbox/lost-sales?days=30")->assertOk()
        ->assertJsonPath('data.recovered.sent', 0);
});
