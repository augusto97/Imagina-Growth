<?php

use App\Domain\Contacts\Models\Contact;
use App\Domain\Messaging\Models\ChannelAccount;
use App\Domain\Messaging\Models\Conversation;
use App\Domain\Messaging\Models\Message;
use App\Domain\Notices\Models\Notice;
use App\Domain\Workspaces\Enums\WorkspaceRole;
use App\Support\Pii\BlindIndex;
use App\Support\Tenancy\CurrentWorkspace;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;

/*
 * «Volver a enviar» un mensaje que no salió (0.84.0, hub/CLAUDE.md §4): nadie manda el de un chat de otro espacio de trabajo ni el de
 * un chat que no ve, y el aviso de que no salió se queda en su espacio de trabajo.
 */

beforeEach(function () {
    config(['igr-messaging.meta.graph_url' => 'https://graph.test']);
    Http::fake(['graph.test/*' => Http::response(['error' => ['message' => '(#131026) Message undeliverable', 'code' => 131026]], 400)]);
    foreach (['a', 'b'] as $k) {
        $owner = $this->userWith2fa();
        $ws = $this->workspaceFor($owner, "Tienda {$k}");
        $chat = app(CurrentWorkspace::class)->run($ws, function () use ($ws, $k) {
            $account = ChannelAccount::query()->create(['workspace_id' => $ws->id, 'channel' => 'whatsapp', 'provider' => 'meta_cloud',
                'display_name' => 'WA', 'status' => 'active', 'quality_rating' => 'GREEN', 'is_default' => true, 'external_id' => "300{$k}",
                'config' => ['waba_id' => "w{$k}", 'phone_number_id' => "300{$k}", 'access_token' => 'EAAB-prueba']]);
            $contact = Contact::query()->create(['workspace_id' => $ws->id, 'first_name' => "Ana {$k}", 'country' => 'CO',
                'phone' => '+573001234567', 'phone_bidx' => BlindIndex::phone($ws->id, '+573001234567')]);

            return Conversation::query()->create(['workspace_id' => $ws->id, 'contact_id' => $contact->id, 'channel_account_id' => $account->id,
                'status' => 'open', 'last_inbound_at' => now(), 'awaiting_since' => now(), 'window_expires_at' => now()->addHours(24)]);
        });
        $api = "/api/w/{$ws->publicId()}/inbox/conversations";
        $message = $this->actingAs($owner)->postJson("{$api}/{$chat->publicId()}/messages", ['type' => 'text', 'text' => "Hola {$k}", 'client_id' => (string) Str::uuid()])
            ->assertCreated()->json('message_id');
        $this->{$k} = (object) compact('owner', 'ws', 'chat', 'api', 'message');
    }
    $this->sends = fn (): int => Http::recorded(fn (Request $r) => str_contains($r->url(), 'graph.test') && isset($r['to']))->count();
    $this->status = fn (object $t) => app(CurrentWorkspace::class)->run($t->ws, fn () => Message::query()->where('direction', 'out')->value('status'));
});

it('no deja volver a enviar lo de otro espacio de trabajo ni lo de un chat que no se ve', function () {
    [$a, $b] = [$this->a, $this->b];
    expect(($this->status)($a))->toBe('failed');
    $sent = ($this->sends)();

    $this->actingAs($b->owner)->postJson("{$b->api}/{$a->chat->publicId()}/messages/{$a->message}/retry")->assertNotFound(); // el chat de A por la ruta de B
    $this->actingAs($b->owner)->postJson("{$b->api}/{$b->chat->publicId()}/messages/{$a->message}/retry")->assertNotFound(); // lo de A desde el chat de B
    $this->actingAs($b->owner)->postJson("{$a->api}/{$a->chat->publicId()}/messages/{$a->message}/retry")->assertNotFound(); // no es de A
    // Un asesor de A no ve los chats sin dueño.
    $agent = $this->addMember($a->ws, WorkspaceRole::Agent, true);
    $this->actingAs($agent)->postJson("{$a->api}/{$a->chat->publicId()}/messages/{$a->message}/retry")->assertNotFound();

    expect(($this->sends)())->toBe($sent)->and(($this->status)($a))->toBe('failed');
    $this->actingAs($a->owner)->postJson("{$a->api}/{$a->chat->publicId()}/messages/{$a->message}/retry")->assertCreated();
    expect(($this->sends)())->toBe($sent + 1);
});

it('el aviso de que no salió queda en su espacio de trabajo', function () {
    foreach ([$this->a, $this->b] as $t) {
        $notices = app(CurrentWorkspace::class)->run($t->ws, fn () => Notice::query()->where('kind', 'conversation.undelivered')->get(['user_id', 'subject_id'])->toArray());
        expect($notices)->toBe([['user_id' => $t->owner->id, 'subject_id' => $t->chat->id]]);
    }
});
