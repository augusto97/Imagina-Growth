<?php

use App\Domain\Contacts\Models\Contact;
use App\Domain\Intelligence\Ai\Agent\Models\AgentAction;
use App\Domain\Intelligence\Ai\Agent\Models\TeamQuestion;
use App\Domain\Messaging\Models\ChannelAccount;
use App\Domain\Messaging\Models\Conversation;
use App\Support\Tenancy\CurrentWorkspace;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;

/*
 * «El agente le pregunta a tu equipo» (0.87.0, docs/diseno/agente-pregunta-equipo.md §2, hub/CLAUDE.md §4): lo que la IA le preguntó al
 * equipo de un negocio no se ve, no se cuenta ni se contesta desde otro.
 */
beforeEach(function () {
    foreach (['a', 'b'] as $k) {
        $owner = $this->userWith2fa();
        $ws = $this->workspaceFor($owner, "Negocio {$k}");
        $data = app(CurrentWorkspace::class)->run($ws, function () use ($ws, $k) {
            $account = ChannelAccount::query()->create(['workspace_id' => $ws->id, 'channel' => 'whatsapp', 'provider' => 'meta_cloud', 'display_name' => 'WA', 'status' => 'active', 'external_id' => "300{$k}"]);
            $contact = Contact::query()->create(['workspace_id' => $ws->id, 'first_name' => 'Ana', 'phone' => '+57300123456'.($k === 'a' ? '7' : '8')]);
            $conversation = Conversation::query()->create(['workspace_id' => $ws->id, 'contact_id' => $contact->id, 'channel_account_id' => $account->id, 'status' => 'open', 'ai_mode' => 'auto',
                'window_expires_at' => now()->addHours(20), 'last_inbound_at' => now(), 'last_message_at' => now()]);
            $question = TeamQuestion::query()->create(['workspace_id' => $ws->id, 'conversation_id' => $conversation->id, 'contact_id' => $contact->id, 'question' => "¿Abren el domingo en {$k}?",
                'reusable' => true, 'status' => 'pending', 'due_at' => now()->addMinutes(15)]);

            return compact('conversation', 'question');
        });
        $this->{$k} = compact('owner', 'ws') + $data;
    }
});

it('no se contesta la pregunta de otro negocio, ni por su chat ni por el propio', function () {
    [$a, $b] = [$this->a, $this->b];
    [$cnvA, $cnvB, $atqB] = [$a['conversation']->publicId(), $b['conversation']->publicId(), $b['question']->publicId()];
    foreach (["/api/w/{$a['ws']->publicId()}/inbox/conversations/{$cnvB}", "/api/w/{$a['ws']->publicId()}/inbox/conversations/{$cnvA}", "/api/w/{$b['ws']->publicId()}/inbox/conversations/{$cnvB}"] as $chat) {
        $this->actingAs($a['owner'])->postJson("{$chat}/ai-question/{$atqB}/answer", ['answer' => 'Sí', 'remember' => true])->assertNotFound();
    }
    $q = app(CurrentWorkspace::class)->run($b['ws'], fn () => $b['question']->fresh());
    expect($q->status)->toBe('pending')->and($q->answer)->toBeNull()->and(DB::table('knowledge_sources')->count())->toBe(0);
});

it('lo que la IA de un negocio pide permiso para hacer no se autoriza ni se niega desde otro', function () {
    [$a, $b] = [$this->a, $this->b];
    Http::fake();
    $action = app(CurrentWorkspace::class)->run($b['ws'], fn () => AgentAction::query()->create(['workspace_id' => $b['ws']->id, 'key' => 'reservar', 'name' => 'Reservar', 'kind' => 'write', 'permission' => 'team', 'when' => 'Cuando pida un cupo.',
        'fields' => [], 'request' => ['method' => 'POST', 'url' => 'https://erp.test/reservas', 'headers' => [], 'body' => '{}'], 'response_fields' => [], 'status' => 'active', 'version_hash' => 'v1', 'uses_count' => 0]));
    app(CurrentWorkspace::class)->run($b['ws'], fn () => $b['question']->forceFill(['kind' => 'approval', 'proposal' => ['action' => $action->id, 'key' => 'reservar', 'name' => 'Reservar', 'type' => 'http', 'kind' => 'write',
        'version' => 'v1', 'system' => 'erp.test', 'values' => [], 'fields' => []]])->save());
    [$cnvA, $cnvB, $atqB] = [$a['conversation']->publicId(), $b['conversation']->publicId(), $b['question']->publicId()];
    foreach (["/api/w/{$a['ws']->publicId()}/inbox/conversations/{$cnvB}", "/api/w/{$a['ws']->publicId()}/inbox/conversations/{$cnvA}", "/api/w/{$b['ws']->publicId()}/inbox/conversations/{$cnvB}"] as $chat) {
        $this->actingAs($a['owner'])->postJson("{$chat}/ai-question/{$atqB}/allow")->assertNotFound();
        $this->actingAs($a['owner'])->postJson("{$chat}/ai-question/{$atqB}/deny", ['why' => 'No'])->assertNotFound();
    }
    Http::assertNothingSent();
    expect(app(CurrentWorkspace::class)->run($b['ws'], fn () => $b['question']->fresh()->status))->toBe('pending')->and(DB::table('ai_agent_action_runs')->count())->toBe(0);
});

it('la lista, los números, el chat, el Inicio y los resultados solo cuentan las propias', function () {
    [$a, $b] = [$this->a, $this->b];
    $api = "/api/w/{$a['ws']->publicId()}";
    $list = $this->actingAs($a['owner'])->getJson("{$api}/inbox/conversations?ai_question=1")->assertOk();
    expect(collect($list->json('data'))->pluck('id')->all())->toBe([$a['conversation']->publicId()])->and($list->json('counts.ai_question'))->toBe(1);
    $this->actingAs($a['owner'])->getJson("{$api}/inbox/conversations/{$a['conversation']->publicId()}")->assertOk()
        ->assertJsonCount(1, 'ai_questions')->assertJsonPath('ai_questions.0.id', $a['question']->publicId());
    $this->actingAs($a['owner'])->getJson("{$api}/inbox/badge")->assertOk()->assertJsonPath('waiting', 1);
    $this->actingAs($a['owner'])->getJson("{$api}/home")->assertOk()->assertJsonPath('conversations.waiting.questions', 1);
    $this->actingAs($a['owner'])->getJson("{$api}/agent/performance?days=7")->assertOk()->assertJsonPath('team_questions.asked', 1);
    $this->actingAs($a['owner'])->getJson("/api/w/{$b['ws']->publicId()}/inbox/conversations?ai_question=1")->assertNotFound();

    // El plazo de un negocio no toca lo de otro.
    app(CurrentWorkspace::class)->run($a['ws'], fn () => TeamQuestion::query()->update(['due_at' => now()->subMinute()]));
    $this->artisan('igr:agent:team-questions')->assertSuccessful();
    expect(app(CurrentWorkspace::class)->run($a['ws'], fn () => $a['question']->fresh()->status))->not->toBe('pending')
        ->and(app(CurrentWorkspace::class)->run($b['ws'], fn () => $b['question']->fresh()->status))->toBe('pending');
});
