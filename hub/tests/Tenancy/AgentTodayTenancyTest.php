<?php

use App\Domain\Contacts\Models\Contact;
use App\Domain\Intelligence\Ai\Agent\Queries\AgentToday;
use App\Domain\Knowledge\Models\KnowledgeSource;
use App\Domain\Messaging\Models\ChannelAccount;
use App\Domain\Messaging\Models\Conversation;
use App\Support\Tenancy\CurrentWorkspace;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/*
 * «Lo de hoy» del estudio del agente y el periodo anterior (0.32.0, C5, hub/CLAUDE.md §4): las cifras de un espacio de
 * trabajo nunca cuentan los chats, los turnos ni las ventas de otro, y nadie lee las de otro espacio de trabajo.
 */

beforeEach(function () {
    $this->travelTo(CarbonImmutable::parse('2026-12-11 15:00', 'America/Bogota'));
    foreach (['a', 'b'] as $k) {
        $owner = $this->userWith2fa();
        $ws = $this->workspaceFor($owner, "Tienda {$k}");
        $ws->forceFill(['country' => 'CO', 'timezone' => 'America/Bogota'])->save();
        $chat = app(CurrentWorkspace::class)->run($ws, function () use ($ws, $k) {
            $account = ChannelAccount::query()->create(['workspace_id' => $ws->id, 'channel' => 'whatsapp', 'provider' => 'meta_cloud',
                'display_name' => 'WA', 'status' => 'active', 'quality_rating' => 'GREEN', 'is_default' => true, 'external_id' => "300{$k}",
                'config' => ['waba_id' => "w{$k}", 'phone_number_id' => "300{$k}", 'access_token' => 'EAAB-prueba']]);
            $contact = Contact::query()->create(['workspace_id' => $ws->id, 'first_name' => 'Ana', 'country' => 'CO']);

            return Conversation::query()->create(['workspace_id' => $ws->id, 'contact_id' => $contact->id, 'channel_account_id' => $account->id,
                'status' => 'open', 'ai_hold' => 'handoff', 'last_inbound_at' => now()]);
        });
        $this->{$k} = (object) ['owner' => $owner, 'ws' => $ws, 'chat' => $chat, 'api' => "/api/w/{$ws->publicId()}/agent"];
    }
    // Solo A tiene turnos de la IA hoy y hace 10 días, y algo en la biblioteca.
    foreach ([CarbonImmutable::now(), CarbonImmutable::now()->subDays(10)] as $at) {
        DB::table('ai_agent_turns')->insert(['id' => strtoupper((string) Str::ulid()), 'workspace_id' => $this->a->ws->id, 'conversation_id' => $this->a->chat->id,
            'mode' => 'auto', 'status' => 'replied', 'is_test' => false, 'created_at' => $at->utc(), 'updated_at' => $at->utc()]);
    }
    app(CurrentWorkspace::class)->run($this->a->ws, fn () => KnowledgeSource::query()->create(['workspace_id' => $this->a->ws->id, 'kind' => 'faq',
        'title' => 'Envíos', 'status' => 'ready', 'question' => '¿Hacen envíos?', 'body' => 'Sí.']));
});

it('nadie lee «Lo de hoy» ni el desempeño de otro espacio de trabajo', function () {
    $this->actingAs($this->b->owner)->getJson("{$this->a->api}/today")->assertNotFound();
    $this->actingAs($this->b->owner)->getJson("{$this->a->api}/performance?days=7")->assertNotFound();
});

it('las cifras de un espacio de trabajo no cuentan los chats, los turnos ni la biblioteca de otro', function () {
    $a = $this->actingAs($this->a->owner)->getJson("{$this->a->api}/today")->assertOk()->json();
    $b = $this->actingAs($this->b->owner)->getJson("{$this->b->api}/today")->assertOk()->json();

    expect($a['attending'])->toBe(1)->and($a['waiting'])->toBe(1)->and($a['first_time'])->toBeFalse()
        ->and($b['attending'])->toBe(0)->and($b['waiting'])->toBe(1)->and($b['first_time'])->toBeTrue()
        ->and(app(CurrentWorkspace::class)->run($this->b->ws, fn () => AgentToday::firstTime($this->b->ws->id)))->toBeTrue();

    $prevB = $this->actingAs($this->b->owner)->getJson("{$this->b->api}/performance?days=7")->assertOk()->json('previous');
    expect($prevB['conversations'])->toBe(0);
    $prevA = $this->actingAs($this->a->owner)->getJson("{$this->a->api}/performance?days=7")->assertOk()->json('previous');
    expect($prevA['conversations'])->toBe(1);
});
