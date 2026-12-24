<?php

use App\Domain\Connections\Mail\ConnectionAlertMail;
use App\Domain\Contacts\Models\Contact;
use App\Domain\Inbox\Contracts\InboundClassifier;
use App\Domain\Inbox\Support\HeuristicInboundClassifier;
use App\Domain\Messaging\Models\ChannelAccount;
use App\Domain\Messaging\Models\Conversation;
use App\Domain\Messaging\Models\Message;
use App\Domain\Services\Leads\Jobs\ExtractLeadBrief;
use App\Support\Pii\BlindIndex;
use App\Support\Tenancy\CurrentWorkspace;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Queue;

/*
 * Otro asistente en un número de WhatsApp (0.87.0): la misma persona le escribe a dos negocios. Lo que Meta avisa del número de uno no
 * marca los chats, los números ni los avisos del otro, y nadie cambia los avisos de un número ajeno.
 */

beforeEach(function () {
    config(['igr-messaging.meta.app_secret' => 'meta-app-secret']);
    Mail::fake();
    Queue::fake([ExtractLeadBrief::class]);
    app()->instance(InboundClassifier::class, new HeuristicInboundClassifier);
    foreach (['a', 'b'] as $k) {
        $owner = $this->userWith2fa();
        $ws = $this->workspaceFor($owner, "Tienda {$k}");
        $data = app(CurrentWorkspace::class)->run($ws, function () use ($ws, $k) {
            $account = ChannelAccount::query()->create(['workspace_id' => $ws->id, 'channel' => 'whatsapp', 'provider' => 'meta_cloud', 'display_name' => 'WA', 'status' => 'active',
                'external_id' => "200{$k}", 'identity' => '+57300000000'.($k === 'a' ? '1' : '2')]);
            $contact = Contact::query()->create(['workspace_id' => $ws->id, 'first_name' => 'Ana', 'phone' => '+573001234567']);
            $contact->forceFill(['phone_bidx' => BlindIndex::phone($ws->id, '+573001234567')])->save();
            $chat = Conversation::query()->create(['workspace_id' => $ws->id, 'contact_id' => $contact->id, 'channel_account_id' => $account->id, 'status' => 'open', 'ai_mode' => 'auto',
                'window_expires_at' => now()->addHours(20), 'last_inbound_at' => now()->subMinute()]);

            return compact('account', 'contact', 'chat');
        });
        $this->{$k} = compact('owner', 'ws') + $data;
    }
});

function otherAssistantWaits($test, string $number): void
{
    $body = (string) json_encode(['object' => 'whatsapp_business_account', 'entry' => [['id' => '2222', 'changes' => [['field' => 'standby', 'value' => ['messaging_product' => 'whatsapp',
        'metadata' => ['phone_number_id' => $number], 'standby' => ['messages' => [['from' => '573001234567', 'id' => 'wamid.SB', 'timestamp' => (string) now()->getTimestamp(), 'type' => 'text', 'text' => ['body' => 'Hola']]]]]]]]]]);
    $test->call('POST', '/webhooks/meta', [], [], [], ['CONTENT_TYPE' => 'application/json', 'HTTP_X_HUB_SIGNATURE_256' => 'sha256='.hash_hmac('sha256', $body, 'meta-app-secret')], $body)->assertOk();
}

it('lo que pasa en el número de un negocio no marca los chats ni los avisos del otro', function () {
    otherAssistantWaits($this, '200b');
    $in = fn (array $side, callable $fn) => app(CurrentWorkspace::class)->run($side['ws'], $fn);
    expect($in($this->b, fn () => $this->b['chat']->refresh()->other_assistant_at))->not->toBeNull()
        ->and($in($this->a, fn () => $this->a['chat']->refresh()->other_assistant_at))->toBeNull()
        ->and($in($this->a, fn () => $this->a['account']->refresh()->other_assistant))->toBeNull()
        ->and($in($this->a, fn () => Message::query()->count()))->toBe(0);
    $alerts = fn (array $side) => $this->actingAs($side['owner'])->getJson("/api/w/{$side['ws']->publicId()}/connections/alerts")->assertOk()->json('data');
    expect($alerts($this->a))->toBe([])->and($alerts($this->b))->toHaveCount(1);
    Mail::assertSent(ConnectionAlertMail::class, fn (ConnectionAlertMail $m) => $m->hasTo($this->b['owner']->email));
    Mail::assertNotSent(ConnectionAlertMail::class, fn (ConnectionAlertMail $m) => $m->hasTo($this->a['owner']->email));
});

it('nadie apaga los avisos del número de otro negocio', function () {
    otherAssistantWaits($this, '200b');
    $url = fn (array $side) => "/api/w/{$side['ws']->publicId()}/channels/{$this->b['account']->publicId()}/other-assistant";
    $this->actingAs($this->a['owner'])->postJson($url($this->a), ['quiet' => true])->assertNotFound();
    $this->actingAs($this->a['owner'])->postJson($url($this->b), ['quiet' => true])->assertNotFound();
    expect(app(CurrentWorkspace::class)->run($this->b['ws'], fn () => $this->b['account']->refresh()->other_assistant['quiet'] ?? false))->toBeFalse();
});
