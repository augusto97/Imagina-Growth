<?php

use App\Domain\Inbox\Actions\InboxPresence;
use App\Domain\Messaging\Calls\Jobs\RejectUnansweredCall;
use App\Domain\Messaging\Calls\Jobs\RingEveryone;
use App\Domain\Messaging\Calls\Models\Call;
use App\Domain\Messaging\Calls\Realtime\CallSignal;
use App\Domain\Messaging\Calls\Support\CallingAccount;
use App\Domain\Messaging\Models\ChannelAccount;
use App\Support\Tenancy\CurrentWorkspace;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;

/*
 * Llamadas de WhatsApp (0.35.0; hub/CLAUDE.md §4): una llamada a un número suena solo al equipo de su espacio de
 * trabajo; nadie ve, contesta, rechaza ni cuelga la llamada de otro, ni cambia las llamadas de su número, y las cifras
 * cuentan solo las propias. Nunca se llama a Meta con el token de otro.
 */

beforeEach(function () {
    config([
        'igr-messaging.meta.calls.enabled' => true,
        'igr-messaging.meta.graph_url' => 'https://graph.test',
        'igr-messaging.meta.app_secret' => 'meta-app-secret',
    ]);
    $this->travelTo(CarbonImmutable::parse('2026-11-17 10:00:00', 'America/Bogota'));
    foreach (['a' => '1111', 'b' => '2222'] as $k => $phone) {
        $owner = $this->userWith2fa();
        $ws = $this->workspaceFor($owner, "Negocio {$k}");
        $ws->forceFill(['country' => 'CO', 'timezone' => 'America/Bogota'])->save();
        $wa = app(CurrentWorkspace::class)->run($ws, function () use ($ws, $k, $phone) {
            $wa = ChannelAccount::query()->create([
                'workspace_id' => $ws->id, 'channel' => 'whatsapp', 'provider' => 'meta_cloud', 'display_name' => "WhatsApp {$k}", 'status' => 'active',
                'external_id' => $phone, 'messaging_limit_tier' => 'TIER_2K',
                'config' => ['waba_id' => "waba-{$k}", 'phone_number_id' => $phone, 'access_token' => "token-{$k}"],
            ]);
            CallingAccount::remember($wa, ['enabled' => true]);

            return $wa;
        });
        app(InboxPresence::class)->heartbeat($ws->id, $owner->id, true);
        $this->{$k} = compact('owner', 'ws', 'wa');
    }
    Http::fake(['graph.test/*' => Http::response(['success' => true])]);
    Bus::fake([RingEveryone::class, RejectUnansweredCall::class]);
    Event::fake([CallSignal::class]);
});

it('la llamada al número de un negocio solo suena a su equipo y queda en su espacio de trabajo', function () {
    $body = json_encode(['object' => 'whatsapp_business_account', 'entry' => [['id' => 'waba-b', 'changes' => [[
        'value' => ['messaging_product' => 'whatsapp', 'metadata' => ['display_phone_number' => '573000000002', 'phone_number_id' => '2222'],
            'contacts' => [['profile' => ['name' => 'Ana'], 'wa_id' => '573001234567']],
            'calls' => [['id' => 'wacid.B', 'from' => '573001234567', 'to' => '573000000002', 'event' => 'connect', 'timestamp' => (string) now()->getTimestamp(),
                'direction' => 'USER_INITIATED', 'session' => ['sdp_type' => 'offer', 'sdp' => "v=0\r\ns=-\r\n"]]]],
        'field' => 'calls',
    ]]]]]);
    $this->call('POST', '/webhooks/meta', [], [], [], ['CONTENT_TYPE' => 'application/json',
        'HTTP_X_HUB_SIGNATURE_256' => 'sha256='.hash_hmac('sha256', (string) $body, 'meta-app-secret')], $body)->assertOk();

    $call = Call::withoutWorkspaceScope()->sole();
    expect($call->workspace_id)->toBe($this->b['ws']->id)->and($call->channel_account_id)->toBe($this->b['wa']->id)
        ->and(DB::table('contacts')->where('workspace_id', $this->a['ws']->id)->count())->toBe(0);
    Event::assertDispatched(CallSignal::class, fn (CallSignal $s) => $s->userId === $this->b['owner']->id && $s->workspaceId === $this->b['ws']->id);
    Event::assertNotDispatched(CallSignal::class, fn (CallSignal $s) => $s->userId === $this->a['owner']->id);
});

it('nadie ve, contesta, rechaza ni cuelga la llamada de otro espacio de trabajo, ni cambia las llamadas de su número', function () {
    $insert = function (string $k, string $status, bool $answered) {
        $id = strtoupper((string) Str::ulid());
        DB::table('calls')->insert([
            'id' => $id, 'workspace_id' => $this->{$k}['ws']->id, 'channel_account_id' => $this->{$k}['wa']->id,
            'provider_call_id' => 'wacid.'.$k.Str::random(6), 'direction' => 'in', 'status' => $status,
            'started_at' => now()->subMinute(), 'answered_at' => $answered ? now()->subSeconds(30) : null,
            'answered_by' => $answered ? $this->{$k}['owner']->id : null, 'created_at' => now(), 'updated_at' => now(),
        ]);

        return Call::withoutWorkspaceScope()->find($id);
    };
    $ringing = $insert('b', 'ringing', false);
    $answered = $insert('b', 'answered', true);
    $insert('b', 'missed', false);

    foreach ([$this->a['ws']->publicId(), $this->b['ws']->publicId()] as $ws) {
        $api = "/api/w/{$ws}";
        $this->actingAs($this->a['owner'])->getJson("{$api}/inbox/calls/{$ringing->publicId()}")->assertNotFound();
        $this->actingAs($this->a['owner'])->postJson("{$api}/inbox/calls/{$ringing->publicId()}/answer", ['sdp' => "v=0\r\ns=-\r\n"])->assertNotFound();
        $this->actingAs($this->a['owner'])->postJson("{$api}/inbox/calls/{$ringing->publicId()}/reject")->assertNotFound();
        $this->actingAs($this->a['owner'])->postJson("{$api}/inbox/calls/{$answered->publicId()}/hangup")->assertNotFound();
        $this->actingAs($this->a['owner'])->getJson("{$api}/channels/{$this->b['wa']->publicId()}/calling")->assertNotFound();
        $this->actingAs($this->a['owner'])->putJson("{$api}/channels/{$this->b['wa']->publicId()}/calling", ['enabled' => false])->assertNotFound();
    }
    $list = $this->actingAs($this->a['owner'])->getJson("/api/w/{$this->a['ws']->publicId()}/inbox/calls")->assertOk();
    expect($list->json('data'))->toBe([]);
    $stats = $this->actingAs($this->a['owner'])->getJson("/api/w/{$this->a['ws']->publicId()}/inbox/calls/stats")->assertOk();
    expect($stats->json('data.received'))->toBe(0);

    expect($ringing->fresh()->status)->toBe('ringing')->and($answered->fresh()->status)->toBe('answered')
        ->and(CallingAccount::of($this->b['wa']->fresh())['enabled'])->toBeTrue();
    Http::assertNothingSent();
});
