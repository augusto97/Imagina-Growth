<?php

use App\Domain\Contacts\Models\Contact;
use App\Domain\Inbox\Events\InboundMessageReceived;
use App\Domain\Intelligence\Ai\Agent\Data\ActionOutcome;
use App\Domain\Intelligence\Ai\Agent\Listeners\ActionConfirmationReply;
use App\Domain\Intelligence\Ai\Agent\Models\AgentAction;
use App\Domain\Intelligence\Ai\Agent\Models\AgentActionRun;
use App\Domain\Intelligence\Ai\Agent\Models\AgentSettings;
use App\Domain\Intelligence\Ai\Agent\Models\AgentTurn;
use App\Domain\Intelligence\Ai\Agent\Support\ActionConfirmationIds;
use App\Domain\Intelligence\Ai\Agent\Support\ActionHealth;
use App\Domain\Messaging\Models\ChannelAccount;
use App\Domain\Messaging\Models\Conversation;
use App\Domain\Messaging\Models\Message;
use App\Domain\Notices\Models\Notice;
use App\Support\Tenancy\CurrentWorkspace;
use Illuminate\Support\Facades\Http;

/*
 * Acciones propias y revisor (0.22.0, docs/diseno/acciones-revisor.md §4, hub/CLAUDE.md §4): las acciones, sus
 * ejecuciones y la aprobación de respuestas de un espacio de trabajo no se ven ni se tocan desde otro, ni por la API ni
 * con un botón de confirmación con el ID de otro.
 */

beforeEach(function () {
    Http::fake(['erp.test/*' => Http::response(['ticket' => 'X-1'])]);
    foreach (['a', 'b'] as $k) {
        $owner = $this->userWith2fa();
        $ws = $this->workspaceFor($owner, "Tienda {$k}");
        $data = app(CurrentWorkspace::class)->run($ws, function () use ($ws, $k) {
            AgentSettings::query()->create(['workspace_id' => $ws->id, 'enabled' => true, 'default_mode' => 'auto', 'max_steps' => 6,
                'policies' => [], 'handoff_rules' => AgentSettings::defaultHandoff(), 'discount_rules' => ['enabled' => false], 'review' => ['enabled' => true]]);
            $account = ChannelAccount::query()->create(['workspace_id' => $ws->id, 'channel' => 'whatsapp', 'provider' => 'meta_cloud', 'display_name' => 'WA',
                'status' => 'active', 'external_id' => "200{$k}"]);
            $contact = Contact::query()->create(['workspace_id' => $ws->id, 'first_name' => 'Ana', 'phone' => '+57300123456'.($k === 'a' ? '7' : '8')]);
            $conversation = Conversation::query()->create(['workspace_id' => $ws->id, 'contact_id' => $contact->id, 'channel_account_id' => $account->id,
                'status' => 'open', 'ai_mode' => 'auto', 'window_expires_at' => now()->addHours(20), 'last_inbound_at' => now()]);
            $inbound = Message::query()->create(['workspace_id' => $ws->id, 'contact_id' => $contact->id, 'channel_account_id' => $account->id, 'channel' => 'whatsapp',
                'provider' => 'meta_cloud', 'provider_message_id' => 'wamid.'.uniqid(), 'direction' => 'in', 'kind' => 'service', 'source_type' => 'inbox',
                'status' => 'received', 'payload' => ['type' => 'text', 'text' => 'Quiero un reembolso'], 'conversation_id' => $conversation->id]);
            $turn = AgentTurn::query()->create(['workspace_id' => $ws->id, 'conversation_id' => $conversation->id, 'inbound_message_id' => $inbound->id, 'mode' => 'auto',
                'is_test' => false, 'status' => 'awaiting_approval', 'suggestion' => 'Te ayudo con el reembolso.', 'approval_status' => 'pending',
                'approval_topic' => 'refund', 'approval_due_at' => now()->addMinutes(15), 'validation' => ['review' => ['why' => null, 'prior_hold' => null]]]);
            $conversation->forceFill(['ai_hold' => 'review', 'ai_review_turn_id' => $turn->id])->save();
            $action = AgentAction::query()->create(['workspace_id' => $ws->id, 'key' => 'crear_garantia', 'name' => 'Crear una garantía', 'kind' => 'write',
                'when' => 'Cuando pida la garantía.', 'fields' => [['key' => 'pedido', 'label' => 'Pedido', 'type' => 'string', 'required' => true]],
                'request' => ['method' => 'POST', 'url' => 'https://erp.test/garantias', 'headers' => [], 'body' => '{"pedido": "{{pedido}}"}'],
                'auth_type' => 'none', 'confirm_template' => 'Garantía del pedido {{pedido}}. ¿Confirmas?', 'status' => 'active', 'version_hash' => 'v1', 'uses_count' => 0]);
            $run = AgentActionRun::query()->create(['workspace_id' => $ws->id, 'action_id' => $action->id, 'action_key' => $action->key, 'action_name' => $action->name,
                'kind' => 'write', 'conversation_id' => $conversation->id, 'contact_id' => $contact->id, 'status' => 'awaiting_confirmation',
                'input' => ['pedido' => '10683'], 'expires_at' => now()->addMinutes(30), 'is_test' => false]);

            return compact('account', 'contact', 'conversation', 'turn', 'action', 'run');
        });
        $this->{$k} = compact('owner', 'ws') + $data;
    }
});

it('las acciones y sus ejecuciones de otro espacio de trabajo no existen para la API', function () {
    $a = $this->a;
    $b = $this->b;
    $apiA = "/api/w/{$a['ws']->publicId()}";
    $actionB = $b['action']->publicId();
    $runB = $b['run']->publicId();

    $list = $this->actingAs($a['owner'])->getJson("{$apiA}/agent/actions")->assertOk();
    expect(collect($list->json('actions'))->pluck('id')->all())->toBe([$a['action']->publicId()]);
    $this->actingAs($a['owner'])->putJson("{$apiA}/agent/actions/{$actionB}", ['key' => 'x', 'name' => 'x', 'kind' => 'read', 'when' => 'x', 'fields' => [],
        'request' => ['method' => 'GET', 'url' => 'https://erp.test/x']])->assertNotFound();
    $this->actingAs($a['owner'])->deleteJson("{$apiA}/agent/actions/{$actionB}")->assertNotFound();
    $this->actingAs($a['owner'])->postJson("{$apiA}/agent/actions/{$actionB}/test", ['values' => ['pedido' => '1']])->assertNotFound();
    $this->actingAs($a['owner'])->postJson("{$apiA}/agent/actions/{$actionB}/activate")->assertNotFound();
    $this->actingAs($a['owner'])->postJson("{$apiA}/agent/actions/{$actionB}/pause")->assertNotFound();
    $this->actingAs($a['owner'])->getJson("{$apiA}/agent/actions/{$actionB}/runs")->assertNotFound();
    $this->actingAs($a['owner'])->getJson("{$apiA}/agent/actions/runs/{$runB}")->assertNotFound();
    // Por la ruta de B, sin ser miembro: tampoco.
    $this->actingAs($a['owner'])->getJson("/api/w/{$b['ws']->publicId()}/agent/actions")->assertNotFound();
    $this->actingAs($a['owner'])->getJson("/api/w/{$b['ws']->publicId()}/agent/actions/runs/{$runB}")->assertNotFound();

    $b['action']->refresh();
    expect($b['action']->status)->toBe('active')->and($b['action']->trashed())->toBeFalse();
    Http::assertNothingSent();
});

it('la aprobación de una respuesta de otro espacio de trabajo responde 404 y no la toca', function () {
    $a = $this->a;
    $b = $this->b;
    $cnvB = $b['conversation']->publicId();
    foreach (["/api/w/{$a['ws']->publicId()}", "/api/w/{$b['ws']->publicId()}"] as $api) {
        foreach (['approve', 'discard', 'regenerate'] as $what) {
            $this->actingAs($a['owner'])->postJson("{$api}/inbox/conversations/{$cnvB}/ai-review/{$what}")->assertNotFound();
        }
    }
    $turn = app(CurrentWorkspace::class)->run($b['ws'], fn () => $b['turn']->fresh());
    expect($turn->approval_status)->toBe('pending');
    // La bandeja de A no cuenta las revisiones de B.
    $list = $this->actingAs($a['owner'])->getJson("/api/w/{$a['ws']->publicId()}/inbox/conversations?ai_review=1")->assertOk();
    expect(collect($list->json('data'))->pluck('id')->all())->toBe([$a['conversation']->publicId()])->and($list->json('counts.ai_review'))->toBe(1);
});

it('un botón de confirmación con la ejecución de otro espacio de trabajo no hace nada', function () {
    $a = $this->a;
    $b = $this->b;
    $tap = app(CurrentWorkspace::class)->run($a['ws'], fn () => Message::query()->create([
        'workspace_id' => $a['ws']->id, 'contact_id' => $a['contact']->id, 'channel_account_id' => $a['account']->id, 'channel' => 'whatsapp', 'provider' => 'meta_cloud',
        'provider_message_id' => 'wamid.'.uniqid(), 'direction' => 'in', 'kind' => 'service', 'source_type' => 'inbox', 'status' => 'received',
        'payload' => ['type' => 'interactive', 'text' => 'Sí, confirmar', 'button_payload' => ActionConfirmationIds::yes($b['run']->id)], 'conversation_id' => $a['conversation']->id,
    ]));
    app(ActionConfirmationReply::class)->handle(new InboundMessageReceived($a['ws']->id, $tap->id, $a['conversation']->id, $a['contact']->id, false));

    Http::assertNothingSent();
    expect(app(CurrentWorkspace::class)->run($b['ws'], fn () => $b['run']->fresh()->status))->toBe('awaiting_confirmation')
        ->and(app(CurrentWorkspace::class)->run($a['ws'], fn () => $a['run']->fresh()->status))->toBe('awaiting_confirmation');
});

it('la acción que falla en un negocio no pausa la de otro ni le avisa a su equipo (0.87.0)', function () {
    $a = $this->a;
    $b = $this->b;
    app(CurrentWorkspace::class)->run($a['ws'], function () use ($a) {
        foreach (range(1, 3) as $_) {
            app(ActionHealth::class)->record($a['action'], ActionOutcome::failed('http_5xx', 40, 503));
        }
    });
    // Ni con el espacio de trabajo de A activo se puede anotar algo de la acción de B.
    app(CurrentWorkspace::class)->run($a['ws'], fn () => app(ActionHealth::class)->record($b['action'], ActionOutcome::failed('http_5xx', 40, 503)));

    expect($a['action']->fresh()->down_since)->not->toBeNull()
        ->and($b['action']->fresh()->fail_streak)->toBe(0)->and($b['action']->fresh()->down_since)->toBeNull();
    $kinds = fn (array $who) => Notice::withoutWorkspaceScope()->where('user_id', $who['owner']->id)->pluck('workspace_id', 'kind')->all();
    expect($kinds($a))->toBe(['agent.action_down' => $a['ws']->id])->and($kinds($b))->toBe([]);

    $down = fn (array $who) => collect($this->actingAs($who['owner'])->getJson("/api/w/{$who['ws']->publicId()}/agent/actions")->assertOk()->json('actions'))->pluck('down')->filter()->count();
    expect($down($a))->toBe(1)->and($down($b))->toBe(0)
        ->and(collect($this->actingAs($b['owner'])->getJson("/api/w/{$b['ws']->publicId()}/home")->assertOk()->json('today.points'))->pluck('key')->all())->not->toContain('agent_actions');
});
