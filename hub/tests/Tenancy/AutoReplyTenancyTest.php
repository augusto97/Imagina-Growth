<?php

use App\Domain\Contacts\Models\Contact;
use App\Domain\Inbox\Jobs\SendAutoReply;
use App\Domain\Messaging\Models\ChannelAccount;
use App\Domain\Messaging\Models\Conversation;
use App\Domain\Messaging\Models\Message;
use App\Support\Pii\BlindIndex;
use App\Support\Tenancy\CurrentWorkspace;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;

/*
 * Bienvenida y ausencia sin IA (0.32.0, C10, hub/CLAUDE.md §4): los ajustes de un espacio de trabajo no se leen ni se
 * cambian desde otro, y el trabajo que manda la respuesta automática no toca un chat de otro espacio de trabajo.
 */

beforeEach(function () {
    config(['igr-messaging.meta.graph_url' => 'https://graph.test']);
    Http::fake(['graph.test/*' => Http::response(['messages' => [['id' => 'wamid.T'.random_int(1000, 9999)]]])]);
    $this->travelTo(CarbonImmutable::parse('2026-12-10 10:00:00', 'America/Bogota'));
    foreach (['a', 'b'] as $k) {
        $owner = $this->userWith2fa();
        $ws = $this->workspaceFor($owner, "Tienda {$k}");
        $ws->forceFill(['country' => 'CO', 'timezone' => 'America/Bogota'])->save();
        [$chat, $inbound] = app(CurrentWorkspace::class)->run($ws, function () use ($ws, $k) {
            $account = ChannelAccount::query()->create(['workspace_id' => $ws->id, 'channel' => 'whatsapp', 'provider' => 'meta_cloud',
                'display_name' => 'WA', 'status' => 'active', 'quality_rating' => 'GREEN', 'is_default' => true, 'external_id' => "300{$k}",
                'config' => ['waba_id' => "w{$k}", 'phone_number_id' => "300{$k}", 'access_token' => 'EAAB-prueba']]);
            $contact = Contact::query()->create(['workspace_id' => $ws->id, 'first_name' => 'Ana', 'country' => 'CO',
                'phone' => '+573001234567', 'phone_bidx' => BlindIndex::phone($ws->id, '+573001234567')]);
            $chat = Conversation::query()->create(['workspace_id' => $ws->id, 'contact_id' => $contact->id, 'channel_account_id' => $account->id,
                'status' => 'open', 'last_inbound_at' => now(), 'window_expires_at' => now()->addHours(24), 'awaiting_since' => now()]);
            $inbound = Message::query()->create(['workspace_id' => $ws->id, 'contact_id' => $contact->id, 'conversation_id' => $chat->id,
                'channel_account_id' => $account->id, 'channel' => 'whatsapp', 'direction' => 'in', 'kind' => 'service', 'source_type' => 'inbound',
                'status' => 'received', 'payload' => ['text' => 'Hola']]);

            return [$chat, $inbound];
        });
        $this->{$k} = (object) ['owner' => $owner, 'ws' => $ws, 'chat' => $chat, 'inbound' => $inbound, 'api' => "/api/w/{$ws->publicId()}/inbox"];
    }
});

it('no deja ver ni cambiar la respuesta automática de otro espacio de trabajo', function () {
    $body = ['welcome' => ['enabled' => true, 'text' => 'Hola desde A'], 'away' => ['enabled' => false], 'reply_minutes' => 30];
    $this->actingAs($this->a->owner)->putJson("{$this->a->api}/auto-reply", $body)->assertOk();

    $this->actingAs($this->b->owner)->putJson("{$this->a->api}/auto-reply", $body)->assertNotFound();
    $this->actingAs($this->b->owner)->getJson("{$this->a->api}/settings")->assertNotFound();
    expect($this->actingAs($this->b->owner)->getJson("{$this->b->api}/settings")->assertOk()->json('auto_reply.welcome'))->toBe(['enabled' => false, 'text' => null]);
});

it('el trabajo de un espacio de trabajo no manda nada a un chat de otro', function () {
    $this->a->ws->forceFill(['settings' => ['inbox' => ['auto_reply' => ['welcome' => ['enabled' => true], 'away' => ['enabled' => true], 'reply_minutes' => 30]]]])->save();
    // El trabajo de B con el chat y el mensaje de A.
    SendAutoReply::dispatch($this->b->ws->id, $this->a->chat->id, $this->a->inbound->id, 'welcome');
    expect(DB::table('messages')->where('direction', 'out')->count())->toBe(0);

    // El de A sí sale, en su chat y con su cuenta.
    SendAutoReply::dispatch($this->a->ws->id, $this->a->chat->id, $this->a->inbound->id, 'welcome');
    $out = DB::table('messages')->where('direction', 'out')->get();
    expect($out)->toHaveCount(1)->and($out[0]->workspace_id)->toBe($this->a->ws->id)->and($out[0]->conversation_id)->toBe($this->a->chat->id);
});
