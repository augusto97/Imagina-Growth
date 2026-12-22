<?php

use App\Domain\Contacts\Models\Contact;
use App\Domain\Inbox\Models\InboxReminder;
use App\Domain\Inbox\Models\ScheduledInboxMessage;
use App\Domain\Messaging\Models\ChannelAccount;
use App\Domain\Messaging\Models\Conversation;
use App\Domain\Messaging\Models\Message;
use App\Support\Pii\BlindIndex;
use App\Support\Tenancy\CurrentWorkspace;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;

/*
 * «Recuérdame» y «Enviar más tarde» (0.32.0, C7, hub/CLAUDE.md §4): nadie ve, cancela ni envía lo programado en un chat
 * de otro espacio de trabajo, y el comando manda cada mensaje por la cuenta de su propio espacio de trabajo.
 */

beforeEach(function () {
    config(['igr-messaging.meta.graph_url' => 'https://graph.test']);
    Http::fake(['graph.test/*' => Http::response(['messages' => [['id' => 'wamid.T'.random_int(1000, 9999)]]])]);
    $this->travelTo(CarbonImmutable::parse('2026-12-10 10:00:00', 'America/Bogota'));
    foreach (['a', 'b'] as $k) {
        $owner = $this->userWith2fa();
        $ws = $this->workspaceFor($owner, "Tienda {$k}");
        $ws->forceFill(['country' => 'CO', 'timezone' => 'America/Bogota'])->save();
        $chat = app(CurrentWorkspace::class)->run($ws, function () use ($ws, $k) {
            $account = ChannelAccount::query()->create(['workspace_id' => $ws->id, 'channel' => 'whatsapp', 'provider' => 'meta_cloud',
                'display_name' => 'WA', 'status' => 'active', 'quality_rating' => 'GREEN', 'is_default' => true, 'external_id' => "300{$k}",
                'config' => ['waba_id' => "w{$k}", 'phone_number_id' => "300{$k}", 'access_token' => 'EAAB-prueba']]);
            $contact = Contact::query()->create(['workspace_id' => $ws->id, 'first_name' => 'Ana', 'country' => 'CO',
                'phone' => '+573001234567', 'phone_bidx' => BlindIndex::phone($ws->id, '+573001234567')]);

            return Conversation::query()->create(['workspace_id' => $ws->id, 'contact_id' => $contact->id, 'channel_account_id' => $account->id,
                'status' => 'open', 'last_inbound_at' => now(), 'window_expires_at' => now()->addHours(24)]);
        });
        $api = "/api/w/{$ws->publicId()}/inbox/conversations";
        $reminder = $this->actingAs($owner)->postJson("{$api}/{$chat->publicId()}/reminders", ['preset' => 'in_1h'])->assertCreated()->json('data.id');
        $scheduled = $this->actingAs($owner)->postJson("{$api}/{$chat->publicId()}/scheduled", ['type' => 'text', 'text' => "Hola {$k}", 'preset' => 'in_1h'])
            ->assertCreated()->json('data.id');
        $this->{$k} = (object) compact('owner', 'ws', 'chat', 'api', 'reminder', 'scheduled');
    }
});

it('no deja ver, cancelar ni enviar lo programado en otro espacio de trabajo', function () {
    $a = $this->a;
    $b = $this->b;

    // El chat de A por la ruta de B.
    $this->actingAs($b->owner)->getJson("{$b->api}/{$a->chat->publicId()}/later")->assertNotFound();
    $this->actingAs($b->owner)->postJson("{$b->api}/{$a->chat->publicId()}/reminders", ['preset' => 'in_1h'])->assertNotFound();
    $this->actingAs($b->owner)->postJson("{$b->api}/{$a->chat->publicId()}/scheduled", ['type' => 'text', 'text' => 'x', 'preset' => 'in_1h'])->assertNotFound();
    // Lo de A desde el chat de B.
    $this->actingAs($b->owner)->deleteJson("{$b->api}/{$b->chat->publicId()}/reminders/{$a->reminder}")->assertNotFound();
    $this->actingAs($b->owner)->patchJson("{$b->api}/{$b->chat->publicId()}/scheduled/{$a->scheduled}", ['text' => 'Otro'])->assertNotFound();
    $this->actingAs($b->owner)->deleteJson("{$b->api}/{$b->chat->publicId()}/scheduled/{$a->scheduled}")->assertNotFound();
    $this->actingAs($b->owner)->postJson("{$b->api}/{$b->chat->publicId()}/scheduled/{$a->scheduled}/send-now")->assertNotFound();
    // Quien no es miembro de A no llega.
    $this->actingAs($b->owner)->getJson("{$a->api}/{$a->chat->publicId()}/later")->assertNotFound();

    $later = $this->actingAs($b->owner)->getJson("{$b->api}/{$b->chat->publicId()}/later")->assertOk();
    expect(collect($later->json('data.scheduled'))->pluck('id')->all())->toBe([$b->scheduled])
        ->and(collect($later->json('data.reminders'))->pluck('id')->all())->toBe([$b->reminder])
        ->and(DB::table('inbox_scheduled_messages')->where('status', 'scheduled')->count())->toBe(2)
        ->and(DB::table('inbox_reminders')->where('status', 'pending')->count())->toBe(2);
});

it('el comando manda cada mensaje y cada recordatorio dentro de su espacio de trabajo', function () {
    $this->travel(61)->minutes();
    $this->artisan('igr:inbox:later')->assertSuccessful();

    foreach (['a', 'b'] as $k) {
        $x = $this->{$k};
        $message = Message::withoutGlobalScopes()->where('conversation_id', $x->chat->id)->where('direction', 'out')->sole();
        expect($message->workspace_id)->toBe($x->ws->id)
            ->and($message->channel_account_id)->toBe($x->chat->channel_account_id)
            ->and(ScheduledInboxMessage::withoutGlobalScopes()->where('conversation_id', $x->chat->id)->sole()->workspace_id)->toBe($x->ws->id)
            ->and(InboxReminder::withoutGlobalScopes()->where('conversation_id', $x->chat->id)->sole()->status)->toBe('done');
        $notice = DB::table('notices')->where('kind', 'conversation.reminder')->where('user_id', $x->owner->id)->sole();
        expect($notice->workspace_id)->toBe($x->ws->id);
    }
    Http::assertSent(fn ($r) => str_contains($r->url(), '/300a/'));
    Http::assertSent(fn ($r) => str_contains($r->url(), '/300b/'));
});
