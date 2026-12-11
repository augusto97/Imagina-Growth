<?php

use App\Domain\Contacts\Models\Contact;
use App\Domain\Messaging\Models\ChannelAccount;
use App\Domain\Messaging\Models\Conversation;
use App\Domain\Messaging\Testing\FakeMessageDispatcher;
use App\Domain\Segments\Models\Segment;
use App\Support\Pii\BlindIndex;
use App\Support\Tenancy\CurrentWorkspace;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/*
 * «Escribirles uno por uno» (0.27.0, K4, hub/CLAUDE.md §4): la lista, el mensaje sugerido y el envío nunca tocan el
 * grupo, la persona ni la cuenta de otro espacio de trabajo.
 */

beforeEach(function () {
    foreach (['a', 'b'] as $k) {
        $owner = $this->userWith2fa();
        $ws = $this->workspaceFor($owner, "Tienda {$k}");
        $ws->forceFill(['country' => 'CO', 'timezone' => 'America/Bogota'])->save();
        [$account, $contact, $segment] = app(CurrentWorkspace::class)->run($ws, function () use ($ws, $k) {
            $account = ChannelAccount::query()->create(['workspace_id' => $ws->id, 'channel' => 'whatsapp', 'provider' => 'meta_cloud',
                'display_name' => 'WA', 'status' => 'active', 'is_default' => true, 'external_id' => "300{$k}"]);
            $contact = Contact::query()->create(['workspace_id' => $ws->id, 'first_name' => 'Ana '.$k, 'phone' => '+573001234567',
                'phone_bidx' => BlindIndex::phone($ws->id, '+573001234567')]);
            Conversation::query()->create(['workspace_id' => $ws->id, 'contact_id' => $contact->id, 'channel_account_id' => $account->id, 'status' => 'open',
                'window_expires_at' => now()->addHours(20), 'last_inbound_at' => now()->subHours(4), 'last_message_at' => now()->subHours(4)]);
            $segment = Segment::query()->create(['workspace_id' => $ws->id, 'name' => 'Grupo '.$k, 'kind' => 'static']);
            DB::table('segment_memberships')->insert(['segment_id' => $segment->id, 'contact_id' => $contact->id, 'workspace_id' => $ws->id, 'entered_at' => now()]);

            return [$account, $contact, $segment];
        });
        $this->{$k} = (object) compact('owner', 'ws', 'account', 'contact', 'segment');
    }
});

it('no lista, no sugiere ni envía con el grupo o la persona de otro espacio de trabajo', function () {
    $fake = FakeMessageDispatcher::install();
    $api = "/api/w/{$this->b->ws->publicId()}/one-by-one";

    // El grupo de A no existe en B.
    $this->actingAs($this->b->owner)->getJson($api.'?source='.$this->a->segment->publicId())->assertNotFound();
    $this->actingAs($this->b->owner)->postJson($api.'/suggest', ['source' => $this->a->segment->publicId(), 'contact' => $this->a->contact->publicId()])->assertNotFound();
    // La persona de A no está en el grupo de B (ni existe en B).
    $this->actingAs($this->b->owner)->postJson($api.'/send', ['source' => $this->b->segment->publicId(), 'contact' => $this->a->contact->publicId(),
        'text' => 'Hola', 'client_id' => (string) Str::uuid()])->assertNotFound();
    // Quien no es miembro de B no llega a sus listas.
    $this->actingAs($this->a->owner)->getJson($api.'?source='.$this->b->segment->publicId())->assertNotFound();
    expect($fake->dispatched)->toBeEmpty();

    // En B solo sale lo de B, por la cuenta de B.
    $items = $this->actingAs($this->b->owner)->getJson($api.'?source='.$this->b->segment->publicId())->assertOk()->json('items');
    expect($items)->toHaveCount(1)->and($items[0]['contact']['id'])->toBe($this->b->contact->publicId());
    $this->actingAs($this->b->owner)->postJson($api.'/send', ['source' => $this->b->segment->publicId(), 'contact' => $this->b->contact->publicId(),
        'text' => 'Hola Ana', 'client_id' => (string) Str::uuid()])->assertCreated();
    expect($fake->dispatched)->toHaveCount(1)->and($fake->dispatched[0]->workspaceId)->toBe($this->b->ws->id)
        ->and($fake->dispatched[0]->channelAccountId)->toBe($this->b->account->id)
        ->and(DB::table('audit_logs')->where('action', 'segment.one_by_one_sent')->pluck('workspace_id')->all())->toBe([$this->b->ws->id]);
});

it('las listas de la tienda de «Hoy» solo traen personas del espacio de trabajo', function () {
    // Las dos personas son VIP en riesgo, cada una en su espacio de trabajo.
    DB::table('contacts')->whereIn('id', [$this->a->contact->id, $this->b->contact->id])
        ->update(['orders_count' => 5, 'revenue_total_ws' => 500000, 'rfm_segment' => 'cant_lose', 'rfm_m' => 5]);
    $api = "/api/w/{$this->b->ws->publicId()}/one-by-one";

    $items = $this->actingAs($this->b->owner)->getJson($api.'?source=vip_risk')->assertOk()->json('items');
    expect(array_column(array_column($items, 'contact'), 'id'))->toBe([$this->b->contact->publicId()]);
    $this->actingAs($this->b->owner)->postJson($api.'/suggest', ['source' => 'vip_risk', 'contact' => $this->a->contact->publicId()])->assertNotFound();
    $this->actingAs($this->a->owner)->getJson($api.'?source=vip_risk')->assertNotFound();
});
