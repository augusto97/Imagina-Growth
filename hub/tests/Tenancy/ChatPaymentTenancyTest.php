<?php

use App\Domain\Commerce\Models\Order;
use App\Domain\Contacts\Models\Contact;
use App\Domain\Inbox\Models\ConversationEvent;
use App\Domain\Messaging\Models\ChannelAccount;
use App\Domain\Messaging\Models\Conversation;
use App\Domain\Workspaces\Models\AuditLog;
use App\Support\Tenancy\CurrentWorkspace;
use Illuminate\Support\Facades\Http;

/*
 * «Confirmar pago» en el chat (0.32.0, C4, hub/CLAUDE.md §4): nunca confirma el pedido ni toca el chat o el sitio de otro
 * espacio de trabajo, ni con el ID de su conversación ni con el de su pedido.
 */

beforeEach(function () {
    Http::fake(['*' => Http::response(['ok' => true, 'data' => ['status' => 'processing', 'already' => false]])]);
    foreach (['a', 'b'] as $k) {
        $owner = $this->userWith2fa();
        $ws = $this->workspaceFor($owner, "Tienda {$k}");
        [$site] = $this->connectedSite($ws, "tienda-{$k}.co");
        [$chat, $order] = app(CurrentWorkspace::class)->run($ws, function () use ($ws, $site, $k) {
            $site->forceFill(['plugin_version' => '0.1.11'])->save();
            $account = ChannelAccount::query()->create(['workspace_id' => $ws->id, 'channel' => 'whatsapp', 'provider' => 'meta_cloud',
                'display_name' => 'WA', 'status' => 'active', 'is_default' => true, 'external_id' => "300{$k}"]);
            $contact = Contact::query()->create(['workspace_id' => $ws->id, 'first_name' => 'Ana']);
            $chat = Conversation::query()->create(['workspace_id' => $ws->id, 'contact_id' => $contact->id, 'channel_account_id' => $account->id, 'status' => 'open']);
            $order = Order::query()->create(['workspace_id' => $ws->id, 'site_id' => $site->id, 'external_id' => '1055', 'number' => '1055',
                'contact_id' => $contact->id, 'status' => 'on-hold', 'is_paid' => false, 'currency' => 'COP', 'subtotal' => '1.00', 'total' => '1.00',
                'total_ws' => '1.00', 'refunded' => '0.00']);

            return [$chat, $order];
        });
        $this->{$k} = (object) compact('owner', 'ws', 'chat', 'order');
    }
});

it('no confirma pagos de otro espacio de trabajo', function () {
    $b = "/api/w/{$this->b->ws->publicId()}/inbox/conversations";

    // El chat de A por la ruta de B.
    $this->actingAs($this->b->owner)->postJson("{$b}/{$this->a->chat->publicId()}/confirm-payment", ['order_id' => $this->b->order->publicId()])->assertNotFound();
    // El pedido de A desde el chat de B.
    $this->actingAs($this->b->owner)->postJson("{$b}/{$this->b->chat->publicId()}/confirm-payment", ['order_id' => $this->a->order->publicId()])
        ->assertNotFound()->assertJsonPath('reason', 'not_found');
    // Quien no es miembro de B no llega.
    $this->actingAs($this->a->owner)->postJson("{$b}/{$this->b->chat->publicId()}/confirm-payment", ['order_id' => $this->b->order->publicId()])->assertNotFound();

    Http::assertNothingSent();
    expect(Order::withoutGlobalScopes()->whereKey($this->a->order->id)->value('is_paid'))->toBeFalsy()
        ->and(ConversationEvent::withoutGlobalScopes()->where('kind', 'payment_confirmed')->count())->toBe(0);

    // El de B solo cambia lo de B y solo llama a su sitio.
    $this->actingAs($this->b->owner)->postJson("{$b}/{$this->b->chat->publicId()}/confirm-payment", ['order_id' => $this->b->order->publicId()])->assertOk();
    Http::assertSent(fn ($r) => str_contains($r->url(), 'tienda-b.co'));
    Http::assertNotSent(fn ($r) => str_contains($r->url(), 'tienda-a.co'));
    expect(Order::withoutGlobalScopes()->whereKey($this->a->order->id)->value('is_paid'))->toBeFalsy()
        ->and(ConversationEvent::withoutGlobalScopes()->where('kind', 'payment_confirmed')->sole()->workspace_id)->toBe($this->b->ws->id)
        ->and(AuditLog::withoutGlobalScopes()->where('action', 'inbox.payment_confirmed')->sole()->workspace_id)->toBe($this->b->ws->id);
});
