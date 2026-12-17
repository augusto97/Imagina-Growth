<?php

use App\Domain\Consent\Models\ContactConsent;
use App\Domain\Contacts\Models\Contact;
use App\Domain\Messaging\Models\ChannelAccount;
use App\Domain\Messaging\Models\Message;
use App\Domain\Messaging\Support\WebhookUrlToken;
use App\Support\Pii\BlindIndex;
use App\Support\Tenancy\CurrentWorkspace;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Tests\Feature\Messaging\Support\MessagingFixtures;

/*
 * SMS por Infobip y BulkGate (0.58.0) entre espacios de trabajo: la URL del aviso de una cuenta (su token) solo toca
 * los mensajes y los contactos de esa cuenta, el token de A no abre la cuenta de B, y la cuenta de A no se ve ni se
 * comprueba desde B.
 */

uses(MessagingFixtures::class);

beforeEach(function () {
    $this->setUpMessaging(); // espacio A, con Ana (+573001234567) y su consentimiento de SMS
    $this->travelTo(CarbonImmutable::parse('2026-11-17 10:00:00', 'America/Bogota'));
    Http::fake(['*.api.infobip.com/*' => Http::response(['messages' => [['messageId' => 'conf', 'status' => ['groupName' => 'PENDING']]]])]);

    $this->ownerB = $this->userWith2fa();
    $this->wsB = $this->workspaceFor($this->ownerB, 'Tienda B');
    $this->wsB->forceFill(['country' => 'CO', 'timezone' => 'America/Bogota'])->save();

    $this->accountA = smsTenancyAccount($this->ws);
    $this->accountB = smsTenancyAccount($this->wsB);
    // La misma persona (mismo número) también es contacto de B, con su consentimiento de SMS.
    $this->contactB = app(CurrentWorkspace::class)->run($this->wsB, function () {
        $contact = Contact::query()->create([
            'workspace_id' => $this->wsB->id, 'first_name' => 'Ana B', 'country' => 'CO',
            'phone' => '+573001234567', 'phone_bidx' => BlindIndex::phone($this->wsB->id, '+573001234567'),
        ]);
        $this->grant($contact, 'sms');

        return $contact;
    });
});

function smsTenancyAccount($workspace): ChannelAccount
{
    return app(CurrentWorkspace::class)->run($workspace, fn () => ChannelAccount::query()->create([
        'workspace_id' => $workspace->id, 'channel' => 'sms', 'provider' => 'infobip', 'display_name' => 'SMS', 'status' => 'active', 'is_default' => true,
        'external_id' => 'TIENDA', 'identity' => 'TIENDA',
        'config' => ['base_url' => 'https://abc123.api.infobip.com', 'api_key' => 'clave-de-infobip-'.$workspace->id, 'from' => 'TIENDA'],
    ]));
}

function smsTenancySent($workspace, Contact $contact, ChannelAccount $account, string $providerId): Message
{
    return app(CurrentWorkspace::class)->run($workspace, function () use ($workspace, $contact, $account, $providerId) {
        $m = new Message;
        $m->forceFill([
            'workspace_id' => $workspace->id, 'contact_id' => $contact->id, 'channel_account_id' => $account->id, 'channel' => 'sms', 'provider' => 'infobip',
            'provider_message_id' => $providerId, 'direction' => 'out', 'kind' => 'transactional', 'source_type' => 'flow', 'source_id' => 'fl_1',
            'status' => 'sent', 'queued_at' => now()->subMinute(), 'sent_at' => now()->subMinute(), 'payload' => ['to' => 'x'],
        ])->save();

        return $m;
    });
}

it('el token de la cuenta de A no sirve con la cuenta de B, ni al revés', function () {
    $tokenA = WebhookUrlToken::for($this->accountA);
    expect($tokenA)->not->toBe(WebhookUrlToken::for($this->accountB))
        ->and(WebhookUrlToken::valid($this->accountB, $tokenA))->toBeFalse();
    $this->postJson('/webhooks/infobip/'.$this->accountB->publicId().'/'.$tokenA, ['results' => []])->assertUnauthorized();
    $this->postJson('/webhooks/infobip/'.$this->accountA->publicId().'/'.WebhookUrlToken::for($this->accountB), ['results' => []])->assertUnauthorized();
});

it('un reporte por la URL de A solo cambia el mensaje de A aunque B tenga uno con el mismo ID del proveedor', function () {
    $messageA = smsTenancySent($this->ws, $this->contact, $this->accountA, 'msg_01SAME');
    $messageB = smsTenancySent($this->wsB, $this->contactB, $this->accountB, 'msg_01SAME');

    $this->postJson('/webhooks/infobip/'.$this->accountA->publicId().'/'.WebhookUrlToken::for($this->accountA), ['results' => [
        ['messageId' => 'msg_01SAME', 'doneAt' => '2026-11-17T15:00:05.000+0000', 'status' => ['groupName' => 'DELIVERED', 'name' => 'DELIVERED_TO_HANDSET']],
    ]])->assertOk();

    expect(Message::withoutWorkspaceScope()->find($messageA->id)->status)->toBe('delivered')
        ->and(Message::withoutWorkspaceScope()->find($messageB->id)->status)->toBe('sent');
});

it('un STOP por la URL de A da de baja a la persona solo en A', function () {
    $this->postJson('/webhooks/infobip/'.$this->accountA->publicId().'/'.WebhookUrlToken::for($this->accountA), ['results' => [
        ['messageId' => 'ib-mo-t1', 'from' => '573001234567', 'to' => '447491163443', 'text' => 'STOP', 'receivedAt' => '2026-11-17T15:00:00.000+0000'],
    ]])->assertOk();

    $status = fn ($ws, Contact $c) => app(CurrentWorkspace::class)->run($ws, fn () => ContactConsent::query()->where('contact_id', $c->id)->where('channel', 'sms')->value('status'));
    expect($status($this->ws, $this->contact))->toBe('revoked')
        ->and($status($this->wsB, $this->contactB))->toBe('granted')
        ->and(Message::withoutWorkspaceScope()->where('direction', 'in')->where('workspace_id', $this->wsB->id)->count())->toBe(0);
});

it('la cuenta de SMS de A no se ve, no se comprueba y no se borra desde B', function () {
    $apiB = "/api/w/{$this->wsB->publicId()}";
    $list = $this->actingAs($this->ownerB)->getJson("{$apiB}/channels")->assertOk();
    expect(collect($list->json('data'))->pluck('id')->all())->toBe([$this->accountB->publicId()])
        ->and($list->getContent())->not->toContain(WebhookUrlToken::for($this->accountA));
    $this->actingAs($this->ownerB)->postJson("{$apiB}/channels/{$this->accountA->publicId()}/sync")->assertNotFound();
    $this->actingAs($this->ownerB)->deleteJson("{$apiB}/channels/{$this->accountA->publicId()}")->assertNotFound();
    expect(ChannelAccount::withoutWorkspaceScope()->find($this->accountA->id)->status)->toBe('active');
    Http::assertNothingSent();
});

it('B no regenera la URL del aviso de la cuenta de SMS de A, y regenerar la de B no toca la de A (0.67.0, C4/D2)', function () {
    $apiB = "/api/w/{$this->wsB->publicId()}";
    $tokenA = WebhookUrlToken::for($this->accountA);
    $this->actingAs($this->ownerB)->postJson("{$apiB}/channels/{$this->accountA->publicId()}/webhook-token")->assertNotFound();
    expect(WebhookUrlToken::for(ChannelAccount::withoutWorkspaceScope()->findOrFail($this->accountA->id)))->toBe($tokenA);

    $this->actingAs($this->ownerB)->postJson("{$apiB}/channels/{$this->accountB->publicId()}/webhook-token")->assertOk();
    $this->postJson('/webhooks/infobip/'.$this->accountA->publicId().'/'.$tokenA, ['results' => []])->assertOk();
    expect(DB::table('audit_logs')->where('action', 'channel.webhook_token_rotated')->where('workspace_id', $this->ws->id)->count())->toBe(0);
});
