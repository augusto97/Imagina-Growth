<?php

use App\Domain\Commerce\Models\Order;
use App\Domain\Contacts\Models\Contact;
use App\Domain\Messaging\Models\ChannelAccount;
use App\Domain\Messaging\Models\Conversation;
use App\Domain\Services\Leads\Models\Lead;
use App\Ingest\Events\EventIngested;
use App\Support\Tenancy\CurrentWorkspace;
use Illuminate\Support\Str;

/*
 * Embudo para todos (0.41.0, hub/CLAUDE.md §4): «Agregar al embudo» nunca crea un lead con el chat de otro espacio de
 * trabajo, y un pedido pagado solo cierra los leads de su propio espacio de trabajo.
 */

beforeEach(function () {
    foreach (['a', 'b'] as $k) {
        $owner = $this->userWith2fa();
        $ws = $this->workspaceFor($owner, "Tienda {$k}");
        [$site] = $this->connectedSite($ws, "tienda-{$k}.co");
        [$chat, $contact] = app(CurrentWorkspace::class)->run($ws, function () use ($ws, $k) {
            $account = ChannelAccount::query()->create(['workspace_id' => $ws->id, 'channel' => 'whatsapp', 'provider' => 'meta_cloud',
                'display_name' => 'WA', 'status' => 'active', 'is_default' => true, 'external_id' => "300{$k}"]);
            $contact = Contact::query()->create(['workspace_id' => $ws->id, 'first_name' => 'Ana']);
            $chat = Conversation::query()->create(['workspace_id' => $ws->id, 'contact_id' => $contact->id, 'channel_account_id' => $account->id, 'status' => 'open']);

            return [$chat, $contact];
        });
        $this->{$k} = (object) compact('owner', 'ws', 'site', 'chat', 'contact');
    }
});

it('no agrega al embudo el chat de otro espacio de trabajo', function () {
    $b = "/api/w/{$this->b->ws->publicId()}/inbox/conversations";

    $this->actingAs($this->b->owner)->postJson("{$b}/{$this->a->chat->publicId()}/lead")->assertNotFound();
    $this->actingAs($this->a->owner)->postJson("{$b}/{$this->b->chat->publicId()}/lead")->assertNotFound();
    expect(Lead::withoutGlobalScopes()->count())->toBe(0);

    $this->actingAs($this->b->owner)->postJson("{$b}/{$this->b->chat->publicId()}/lead")->assertCreated();
    expect(Lead::withoutGlobalScopes()->sole()->workspace_id)->toBe($this->b->ws->id);
});

it('un pedido pagado solo cierra los leads de su espacio de trabajo', function () {
    foreach (['a', 'b'] as $k) {
        $this->actingAs($this->{$k}->owner)->postJson("/api/w/{$this->{$k}->ws->publicId()}/inbox/conversations/{$this->{$k}->chat->publicId()}/lead")->assertCreated();
    }
    $this->travel(1)->hours();
    // El pedido es de B, pero el evento llega con el sitio y el espacio de trabajo de A: no encuentra el pedido.
    app(CurrentWorkspace::class)->run($this->b->ws, fn () => Order::query()->create(['workspace_id' => $this->b->ws->id, 'site_id' => $this->b->site->id,
        'external_id' => '9001', 'number' => '9001', 'contact_id' => $this->b->contact->id, 'status' => 'processing', 'is_paid' => true, 'paid_at' => now(),
        'currency' => 'COP', 'subtotal' => '1.00', 'total' => '1.00', 'total_ws' => '1.00', 'refunded' => '0.00']));
    $event = fn (object $ws) => event(new EventIngested($ws->ws->id, $ws->site->id, 'order.paid', (string) Str::uuid7(), $ws->contact->id, [
        'event' => 'order.paid', 'source' => ['type' => 'server'], 'properties' => ['order' => ['order_id' => '9001']],
    ]));
    $event($this->a);
    expect(Lead::withoutGlobalScopes()->whereNotNull('won_at')->count())->toBe(0);

    $event($this->b);
    expect(Lead::withoutGlobalScopes()->whereNotNull('won_at')->sole()->workspace_id)->toBe($this->b->ws->id)
        ->and(Lead::withoutGlobalScopes()->where('workspace_id', $this->a->ws->id)->sole()->won_at)->toBeNull();
});
