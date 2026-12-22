<?php

use App\Domain\Contacts\Models\Contact;
use App\Domain\Measurement\AdChats\ChatConversions;
use App\Domain\Measurement\Conversions\ConversionLog;
use App\Domain\Measurement\Conversions\DeliveryResult;
use App\Domain\Measurement\Models\AdChatArrival;
use App\Domain\Messaging\Models\ChannelAccount;
use App\Domain\Messaging\Models\Message;
use App\Support\Tenancy\CurrentWorkspace;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;

/*
 * Los avisos a Meta de los chats de anuncios de WhatsApp (0.75.0, hub/CLAUDE.md §4): ni la llegada del anuncio, ni el
 * interruptor, ni el estado de un espacio de trabajo se ven o se usan desde otro.
 */

beforeEach(function () {
    $this->useIngestInfrastructure();
    Http::fake(['graph.facebook.com/*' => Http::response(['events_received' => 1])]);
    foreach (['a', 'b'] as $k) {
        $owner = $this->userWith2fa();
        $ws = $this->workspaceFor($owner, "Tienda {$k}");
        $contact = app(CurrentWorkspace::class)->run($ws, function () use ($ws) {
            $contact = Contact::query()->create(['workspace_id' => $ws->id, 'first_name' => 'Ana', 'phone' => '+573001234567', 'country' => 'CO']);
            $account = ChannelAccount::query()->create(['workspace_id' => $ws->id, 'channel' => 'whatsapp', 'provider' => 'meta_cloud', 'display_name' => 'WA', 'status' => 'active',
                'external_id' => 'n-'.$ws->id, 'config' => ['waba_id' => '987654321', 'access_token' => 'EAAB-x', 'capi_dataset_id' => '555000111222']]);
            $message = Message::query()->create(['workspace_id' => $ws->id, 'contact_id' => $contact->id, 'channel_account_id' => $account->id, 'channel' => 'whatsapp', 'provider' => 'meta_cloud',
                'direction' => 'in', 'kind' => 'service', 'source_type' => 'inbox', 'status' => 'received', 'payload' => ['type' => 'text', 'text' => 'Hola', 'ctwa_clid' => 'clid']]);
            AdChatArrival::query()->create(['workspace_id' => $ws->id, 'contact_id' => $contact->id, 'message_id' => $message->id, 'channel' => 'whatsapp', 'platform' => 'meta',
                'source_type' => 'ad', 'has_click_id' => true, 'arrived_at' => now()->subHour()]);

            return $contact;
        });
        $this->{$k} = (object) ['owner' => $owner, 'ws' => $ws, 'contact' => $contact, 'api' => "/api/w/{$ws->publicId()}/measurement/whatsapp-ads"];
    }
});

it('no deja ver ni cambiar los avisos de los chats de otro espacio de trabajo', function () {
    [$a, $b] = [$this->a, $this->b];
    $this->actingAs($b->owner)->getJson($a->api)->assertNotFound();
    $this->actingAs($b->owner)->putJson($a->api, ['enabled' => true])->assertNotFound();
    $this->actingAs($b->owner)->putJson($b->api, ['enabled' => true])->assertOk();
    app(ConversionLog::class)->record(['workspace_ch' => $b->ws->ch_id, 'destination_id' => '', 'target' => 'meta_messaging', 'platform' => 'meta', 'conversion' => 'Purchase', 'source_event' => 'order.paid',
        'source_event_id' => '0193a7b2-6c1e-7f3a-9a51-2f6d1c0e4b7a', 'match_keys' => ['phone'], 'attempt' => 1, 'test' => false], DeliveryResult::delivered(200), true);

    expect(ChatConversions::chosen($a->ws->refresh()))->toBeNull();
    $this->actingAs($b->owner)->getJson($b->api)->assertOk()->assertJson(['enabled' => true, 'delivered_30d' => 1]);
    $this->actingAs($a->owner)->getJson($a->api)->assertOk()->assertJson(['enabled' => false, 'delivered_30d' => 0, 'last_delivered_at' => null]);
});

it('no usa la llegada de un anuncio de una persona de otro espacio de trabajo', function () {
    [$a, $b] = [$this->a, $this->b];
    $this->actingAs($a->owner)->putJson($a->api, ['enabled' => true])->assertOk();
    $sent = app(CurrentWorkspace::class)->run($a->ws, fn () => app(ChatConversions::class)
        ->sale($a->ws->refresh(), $b->contact, 'order.paid', '0193a7b2-6c1e-7f3a-9a51-2f6d1c0e4b7a', time(), '1000', 'COP', null, 'x'));

    expect($sent)->toBeFalse();
    Http::assertNotSent(fn (Request $r) => str_contains($r->url(), 'graph.facebook.com'));
});
