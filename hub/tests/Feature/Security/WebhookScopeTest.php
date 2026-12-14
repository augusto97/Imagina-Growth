<?php

use App\Domain\Contacts\Models\Contact;
use App\Domain\Messaging\Models\ChannelAccount;
use App\Domain\Messaging\Models\Message;
use App\Domain\Messaging\Models\WaTemplate;
use App\Domain\Workspaces\Models\Workspace;
use App\Support\Pii\BlindIndex;
use App\Support\Tenancy\CurrentWorkspace;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Http;
use Tests\Feature\Messaging\Support\MessagingFixtures;

uses(MessagingFixtures::class);

/*
 * Auditoría de seguridad (0.42.0): el ID de un mensaje o de una plantilla del proveedor no es único entre negocios.
 * Un aviso de Meta solo toca lo de la cuenta que lo manda.
 */

beforeEach(function () {
    $this->setUpMessaging();
    $this->travelTo(CarbonImmutable::parse('2026-11-17 10:00:00', 'America/Bogota'));
    Http::fake(['graph.test/*' => Http::response(['messages' => [['id' => 'wamid.CONFIRM']]])]);
    $this->other = $this->workspaceFor($this->userWith2fa());
    [$this->otherContact, $this->otherWa] = app(CurrentWorkspace::class)->run($this->other, function () {
        $contact = Contact::query()->create(['workspace_id' => $this->other->id, 'first_name' => 'Beto', 'country' => 'CO',
            'phone' => '+573009998877', 'phone_bidx' => BlindIndex::phone($this->other->id, '+573009998877')]);
        $wa = ChannelAccount::query()->create([
            'workspace_id' => $this->other->id, 'channel' => 'whatsapp', 'provider' => 'meta_cloud', 'display_name' => 'Otro WhatsApp',
            'status' => 'active', 'external_id' => '3333', 'identity' => '+57 300 1111111',
            'config' => ['waba_id' => '4444', 'phone_number_id' => '3333', 'access_token' => 'EAAB-otro'],
        ]);

        return [$contact, $wa];
    });
});

function whsOutbound(Workspace $ws, Contact $contact, ChannelAccount $account, string $providerId): Message
{
    return app(CurrentWorkspace::class)->run($ws, function () use ($ws, $contact, $account, $providerId) {
        $m = new Message;
        $m->forceFill([
            'workspace_id' => $ws->id, 'contact_id' => $contact->id, 'channel_account_id' => $account->id, 'channel' => 'whatsapp',
            'provider' => 'meta_cloud', 'provider_message_id' => $providerId, 'direction' => 'out', 'kind' => 'service',
            'source_type' => 'inbox', 'status' => 'sent', 'queued_at' => now()->subMinute(), 'sent_at' => now()->subMinute(), 'payload' => ['to' => 'x'],
        ])->save();

        return $m;
    });
}

function whsPost($test, string $field, array $value, string $waba = '2222')
{
    $body = (string) json_encode(['object' => 'whatsapp_business_account', 'entry' => [['id' => $waba, 'changes' => [['field' => $field, 'value' => $value]]]]]);

    return $test->call('POST', '/webhooks/meta', [], [], [], [
        'CONTENT_TYPE' => 'application/json',
        'HTTP_X_HUB_SIGNATURE_256' => 'sha256='.hash_hmac('sha256', $body, 'meta-app-secret'),
    ], $body);
}

function whsStatus(string $phoneId, string $messageId, string $status): array
{
    return ['metadata' => ['phone_number_id' => $phoneId], 'statuses' => [['id' => $messageId, 'status' => $status, 'timestamp' => (string) now()->getTimestamp()]]];
}

it('un estado solo cambia el mensaje de la cuenta que lo informa', function () {
    $mine = whsOutbound($this->ws, $this->contact, $this->wa, 'wamid.SAME');
    $theirs = whsOutbound($this->other, $this->otherContact, $this->otherWa, 'wamid.SAME');

    whsPost($this, 'messages', whsStatus('1111', 'wamid.SAME', 'delivered'))->assertOk();
    expect(Message::withoutWorkspaceScope()->find($mine->id)->status)->toBe('delivered')
        ->and(Message::withoutWorkspaceScope()->find($theirs->id)->status)->toBe('sent');

    whsPost($this, 'messages', whsStatus('3333', 'wamid.SAME', 'read'), '4444')->assertOk();
    expect(Message::withoutWorkspaceScope()->find($theirs->id)->status)->toBe('read')
        ->and(Message::withoutWorkspaceScope()->find($mine->id)->status)->toBe('delivered');
});

it('un estado de un número que no está conectado no toca nada', function () {
    $mine = whsOutbound($this->ws, $this->contact, $this->wa, 'wamid.LONE');

    whsPost($this, 'messages', whsStatus('9999', 'wamid.LONE', 'failed'), '9999')->assertOk();
    expect(Message::withoutWorkspaceScope()->find($mine->id)->status)->toBe('sent');
});

it('un entrante va a la cuenta activa aunque el número siga en una desconectada más vieja', function () {
    app(CurrentWorkspace::class)->run($this->other, function () {
        $old = new ChannelAccount;
        $old->forceFill([
            'id' => '00000000000000000000000001', 'workspace_id' => $this->other->id, 'channel' => 'whatsapp', 'provider' => 'meta_cloud',
            'display_name' => 'Número de antes', 'status' => 'disconnected', 'external_id' => '1111', 'identity' => '+57 300 0000000',
            'config' => ['waba_id' => '2222', 'phone_number_id' => '1111'],
        ])->save();
    });

    whsPost($this, 'messages', ['messaging_product' => 'whatsapp', 'metadata' => ['phone_number_id' => '1111'],
        'contacts' => [['wa_id' => '573001234567', 'profile' => ['name' => 'Ana']]],
        'messages' => [['from' => '573001234567', 'id' => 'wamid.IN-SCOPE', 'timestamp' => (string) now()->getTimestamp(), 'type' => 'text', 'text' => ['body' => 'Hola']]]])->assertOk();

    $in = Message::withoutWorkspaceScope()->where('provider_message_id', 'wamid.IN-SCOPE')->get();
    expect($in)->toHaveCount(1)
        ->and($in->first()->workspace_id)->toBe($this->ws->id)
        ->and($in->first()->channel_account_id)->toBe($this->wa->id);
});

it('una plantilla sin el ID de Meta solo se actualiza si el nombre y el idioma son de una sola', function () {
    $make = fn (Workspace $ws, ChannelAccount $account, string $name) => app(CurrentWorkspace::class)->run($ws, fn () => WaTemplate::query()->create([
        'workspace_id' => $ws->id, 'channel_account_id' => $account->id, 'name' => $name, 'language' => 'es',
        'category' => 'MARKETING', 'status' => 'PENDING', 'components' => [],
    ]));
    $mine = $make($this->ws, $this->wa, 'bienvenida');
    $theirs = $make($this->other, $this->otherWa, 'bienvenida');
    $unique = $make($this->other, $this->otherWa, 'solo_una');

    whsPost($this, 'message_template_status_update', ['event' => 'REJECTED', 'message_template_name' => 'bienvenida', 'message_template_language' => 'es', 'reason' => 'ABUSIVE_CONTENT'])->assertOk();
    expect(WaTemplate::withoutWorkspaceScope()->find($mine->id)->status)->toBe('PENDING')
        ->and(WaTemplate::withoutWorkspaceScope()->find($theirs->id)->status)->toBe('PENDING');

    whsPost($this, 'message_template_status_update', ['event' => 'APPROVED', 'message_template_name' => 'solo_una', 'message_template_language' => 'es', 'reason' => 'NONE'], '4444')->assertOk();
    expect(WaTemplate::withoutWorkspaceScope()->find($unique->id)->status)->toBe('APPROVED');
});
