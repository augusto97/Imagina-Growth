<?php

use App\Domain\Contacts\Models\Contact;
use App\Domain\Inbox\Media\InboxMedia;
use App\Domain\Inbox\Models\ConversationNote;
use App\Domain\Inbox\Models\MessageAttachment;
use App\Domain\Intelligence\Ai\Agent\Models\ContactMemory;
use App\Domain\Messaging\Models\ChannelAccount;
use App\Domain\Messaging\Models\Conversation;
use App\Domain\Messaging\Models\Message;
use App\Domain\Notices\Models\Notice;
use App\Domain\Workspaces\Enums\WorkspaceRole;
use App\Support\Pii\BlindIndex;
use App\Support\Tenancy\CurrentWorkspace;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

/*
 * «Borrar este archivo» (0.88.0, `EraseClientFile`, hub/CLAUDE.md §4): nadie borra ni pregunta por un archivo de otro negocio, y al borrarlo
 * solo se limpia lo que copió la IA de ese negocio, aunque la misma persona le escriba a los dos.
 */
beforeEach(function () {
    Storage::fake(InboxMedia::DISK);
    foreach (['a', 'b'] as $k) {
        $owner = $this->userWith2fa();
        $ws = $this->workspaceFor($owner, "Tienda {$k}");
        [$chat, $message, $file] = app(CurrentWorkspace::class)->run($ws, function () use ($ws, $k) {
            $account = ChannelAccount::query()->create(['workspace_id' => $ws->id, 'channel' => 'whatsapp', 'provider' => 'meta_cloud',
                'display_name' => 'WA', 'status' => 'active', 'is_default' => true, 'external_id' => "300{$k}", 'config' => ['phone_number_id' => "300{$k}", 'access_token' => 'EAAB-prueba']]);
            $contact = Contact::query()->create(['workspace_id' => $ws->id, 'first_name' => 'Ana', 'phone' => '+573001234567', 'phone_bidx' => BlindIndex::phone($ws->id, '+573001234567')]);
            $chat = Conversation::query()->create(['workspace_id' => $ws->id, 'contact_id' => $contact->id, 'channel_account_id' => $account->id, 'status' => 'open', 'last_inbound_at' => now()]);
            $m = new Message;
            $m->forceFill(['workspace_id' => $ws->id, 'contact_id' => $contact->id, 'conversation_id' => $chat->id, 'channel_account_id' => $account->id, 'channel' => 'whatsapp', 'provider' => 'meta_cloud',
                'provider_message_id' => 'wamid.'.Str::random(8), 'direction' => 'in', 'kind' => 'service', 'source_type' => 'inbox', 'status' => 'received', 'queued_at' => now(),
                'payload' => ['type' => 'image', 'media' => ['id' => 'M1'], 'vision' => ['status' => 'done', 'kind' => 'document', 'description' => 'Cédula número 1012345678']]])->save();
            $path = InboxMedia::putInbound($ws->id, 'foto', 'image/jpeg');
            $file = MessageAttachment::query()->create(['workspace_id' => $ws->id, 'message_id' => $m->id, 'kind' => 'image', 'mime' => 'image/jpeg', 'size' => 4, 'disk_path' => $path, 'created_at' => now()]);
            ContactMemory::query()->create(['workspace_id' => $ws->id, 'contact_id' => $contact->id, 'facts' => [['text' => 'Su cédula es 1012345678', 'quote' => '1012345678']]]);
            ConversationNote::query()->create(['workspace_id' => $ws->id, 'conversation_id' => $chat->id, 'user_id' => null, 'body' => 'Mandó la cédula 1012345678']);

            return [$chat, $m, $file];
        });
        $this->{$k} = (object) ['owner' => $owner, 'ws' => $ws, 'chat' => $chat, 'message' => $message, 'file' => $file, 'api' => "/api/w/{$ws->publicId()}/inbox"];
    }
    $this->url = fn (object $x, ?object $chat = null, ?object $message = null): string => "{$x->api}/conversations/".($chat ?? $x)->chat->publicId().'/messages/'.($message ?? $x)->message->publicId().'/erase';
});

it('no deja preguntar ni borrar el archivo de otro espacio de trabajo', function () {
    [$a, $b] = [$this->a, $this->b];
    $this->actingAs($b->owner);
    foreach ([($this->url)($a), ($this->url)($b, $a, $a), ($this->url)($b, $b, $a)] as $url) {
        $this->getJson($url)->assertNotFound();
        $this->postJson($url, ['reason' => 'id_document'])->assertNotFound();
    }
    expect(MessageAttachment::withoutGlobalScopes()->whereKey($a->file->id)->exists())->toBeTrue()
        ->and(Storage::disk(InboxMedia::DISK)->exists((string) $a->file->getAttribute('disk_path')))->toBeTrue();
});

it('limpia lo suyo y no toca lo del otro negocio, aunque diga lo mismo', function () {
    [$a, $b] = [$this->a, $this->b];
    $admin = $this->addMember($a->ws, WorkspaceRole::Admin, true);
    $agent = $this->addMember($a->ws, WorkspaceRole::Agent, true);
    app(CurrentWorkspace::class)->run($a->ws, fn () => $a->chat->forceFill(['assignee_id' => $agent->id])->save());
    $this->actingAs($agent)->postJson(($this->url)($a), ['reason' => 'id_document'])->assertOk();

    $left = fn (object $x) => [ContactMemory::withoutGlobalScopes()->where('workspace_id', $x->ws->id)->sole()->facts, ConversationNote::withoutGlobalScopes()->where('workspace_id', $x->ws->id)->sole()->body,
        Storage::disk(InboxMedia::DISK)->exists((string) $x->file->getAttribute('disk_path'))];
    expect($left($a))->toBe([[], 'Mandó la cédula •••', false])
        ->and($left($b))->toBe([[['text' => 'Su cédula es 1012345678', 'quote' => '1012345678']], 'Mandó la cédula 1012345678', true])
        // El aviso, a quienes administran ese negocio.
        ->and(Notice::withoutGlobalScopes()->where('kind', 'conversation.file_erased')->pluck('user_id')->sort()->values()->all())->toBe(collect([$a->owner->id, $admin->id])->sort()->values()->all());
});
