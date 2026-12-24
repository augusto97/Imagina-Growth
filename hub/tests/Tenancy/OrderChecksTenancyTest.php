<?php

use App\Domain\Commerce\Models\Order;
use App\Domain\Contacts\Models\Contact;
use App\Domain\Intelligence\Ai\Agent\Jobs\LookAtOrder;
use App\Domain\Intelligence\Ai\Agent\Jobs\TellOrderNews;
use App\Domain\Intelligence\Ai\Agent\Models\OrderCheck;
use App\Domain\Intelligence\Ai\Agent\Support\OpenPromises;
use App\Domain\Messaging\Models\ChannelAccount;
use App\Domain\Messaging\Models\Conversation;
use App\Support\Tenancy\CurrentWorkspace;
use Illuminate\Support\Facades\Queue;

/*
 * «Te confirmo y vuelvo» (0.87.0, docs/diseno/agente-pregunta-equipo.md §3, hub/CLAUDE.md §4): dos negocios con el mismo número de
 * pedido. Que salga el de uno no le dice nada al cliente del otro, ni deja esperando sus chats.
 */
beforeEach(function () {
    $this->travelTo(now()->setTimezone('America/Bogota')->setTime(10, 0));
    foreach (['a', 'b'] as $k) {
        $ws = $this->workspaceFor($this->userWith2fa(), "Negocio {$k}");
        [$site] = $this->connectedSite($ws);
        $data = app(CurrentWorkspace::class)->run($ws, function () use ($ws, $k, $site) {
            $account = ChannelAccount::query()->create(['workspace_id' => $ws->id, 'channel' => 'whatsapp', 'provider' => 'meta_cloud', 'display_name' => 'WA', 'status' => 'active', 'external_id' => "300{$k}"]);
            $contact = Contact::query()->create(['workspace_id' => $ws->id, 'first_name' => 'Ana', 'phone' => '+57300123456'.($k === 'a' ? '7' : '8')]);
            $conversation = Conversation::query()->create(['workspace_id' => $ws->id, 'contact_id' => $contact->id, 'channel_account_id' => $account->id, 'status' => 'open', 'ai_mode' => 'auto',
                'window_expires_at' => now()->addHours(20), 'last_inbound_at' => now(), 'last_message_at' => now()]);
            $check = OrderCheck::query()->create(['workspace_id' => $ws->id, 'conversation_id' => $conversation->id, 'contact_id' => $contact->id, 'site_id' => $site->id, 'order_number' => '10683',
                'waiting_for' => 'status', 'seen' => ['status' => 'processing', 'paid' => true, 'shipment' => null, 'guides' => []], 'next_at' => now()->addHours(2), 'status' => 'pending']);

            return compact('conversation', 'contact', 'check');
        });
        $this->{$k} = compact('ws', 'site') + $data;
    }
});

it('el pedido de un negocio no es novedad para el cliente de otro', function () {
    [$a, $b] = [$this->a, $this->b];
    app(CurrentWorkspace::class)->run($a['ws'], fn () => (new Order)->forceFill(['workspace_id' => $a['ws']->id, 'site_id' => $a['site']->id, 'external_id' => '10683', 'number' => '10683', 'contact_id' => $a['contact']->id,
        'status' => 'completed', 'currency' => 'COP', 'total' => '1000', 'total_ws' => '1000', 'is_paid' => true, 'created_at' => now(), 'updated_at' => now(), 'projected_at' => now()])->save());
    Queue::fake([TellOrderNews::class, LookAtOrder::class]);
    $this->travel(10)->minutes();
    $this->artisan('igr:agent:order-checks')->assertSuccessful();
    Queue::assertPushed(TellOrderNews::class, 1);
    Queue::assertPushed(TellOrderNews::class, fn (TellOrderNews $j) => $j->workspaceIdValue === $a['ws']->id && $j->checkId === $a['check']->id);
    Queue::assertNotPushed(LookAtOrder::class);

    // Con el id de otro negocio, el trabajo no encuentra nada que hacer.
    app(CurrentWorkspace::class)->run($b['ws'], fn () => app()->call([new TellOrderNews($b['ws']->id, $a['check']->id), 'handle']));
    expect(app(CurrentWorkspace::class)->run($a['ws'], fn () => $a['check']->fresh()->status))->toBe('pending');
});

it('una promesa solo deja esperando el chat de su negocio', function () {
    [$a, $b] = [$this->a, $this->b];
    app(CurrentWorkspace::class)->run($b['ws'], fn () => $b['check']->forceFill(['status' => 'told'])->save());
    $free = fn (array $w) => app(CurrentWorkspace::class)->run($w['ws'], fn () => OpenPromises::without(Conversation::query(), $w['ws']->id)->count());
    expect($free($a))->toBe(0)->and($free($b))->toBe(1);
});
