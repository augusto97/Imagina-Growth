<?php

use App\Domain\Contacts\Models\Contact;
use App\Domain\Intelligence\Ai\Agent\Models\AgentLesson;
use App\Domain\Intelligence\Ai\Agent\Models\AgentSettings;
use App\Domain\Intelligence\Ai\Agent\Models\AgentTraining;
use App\Domain\Intelligence\Ai\Agent\Models\AgentTurn;
use App\Domain\Intelligence\Ai\Testing\FakeAiGateway;
use App\Domain\Messaging\Models\ChannelAccount;
use App\Domain\Messaging\Models\Conversation;
use App\Domain\Messaging\Models\Message;
use App\Domain\Workspaces\Enums\WorkspaceRole;
use App\Support\Tenancy\CurrentWorkspace;

/*
 * «En qué se basó» y «Corregir» desde el chat (0.87.0, hub/CLAUDE.md §4): lo abre quien ve ese chat. Nadie de otro negocio, ni del mismo
 * equipo si no ve ese chat, lee en qué se basó una respuesta, la corrige, la comprueba o la deshace.
 */

beforeEach(function () {
    FakeAiGateway::install()->enabled = false;
    foreach (['a', 'b'] as $k) {
        $owner = $this->userWith2fa();
        $ws = $this->workspaceFor($owner, "Tienda {$k}");
        $turn = app(CurrentWorkspace::class)->run($ws, function () use ($ws, $k) {
            AgentSettings::query()->create(['workspace_id' => $ws->id, 'enabled' => true, 'default_mode' => 'auto', 'max_steps' => 6, 'profile' => ['about' => "Tienda {$k}."],
                'handoff_rules' => AgentSettings::defaultHandoff(), 'discount_rules' => ['enabled' => false]]);
            $account = ChannelAccount::query()->create(['workspace_id' => $ws->id, 'channel' => 'whatsapp', 'provider' => 'meta_cloud', 'display_name' => 'WA', 'status' => 'active', 'external_id' => "200{$k}"]);
            $contact = Contact::query()->create(['workspace_id' => $ws->id, 'first_name' => 'Ana', 'phone' => '+57300123456'.($k === 'a' ? '7' : '8')]);
            $chat = Conversation::query()->create(['workspace_id' => $ws->id, 'contact_id' => $contact->id, 'channel_account_id' => $account->id, 'status' => 'open', 'ai_mode' => 'auto', 'last_inbound_at' => now()]);
            $message = fn (string $direction, string $text) => Message::query()->create(['workspace_id' => $ws->id, 'contact_id' => $contact->id, 'channel_account_id' => $account->id, 'channel' => 'whatsapp', 'provider' => 'meta_cloud',
                'provider_message_id' => 'wamid.'.uniqid(), 'direction' => $direction, 'kind' => 'service', 'source_type' => 'inbox', 'status' => 'received', 'payload' => ['type' => 'text', 'text' => $text], 'conversation_id' => $chat->id]);

            return AgentTurn::query()->create(['workspace_id' => $ws->id, 'conversation_id' => $chat->id, 'inbound_message_id' => $message('in', '¿Envían a Cali?')->id, 'reply_message_id' => $message('out', 'No.')->id,
                'mode' => 'auto', 'is_test' => false, 'status' => 'replied']);
        });
        $this->{$k} = (object) ['owner' => $owner, 'ws' => $ws, 'turn' => $turn, 'api' => "/api/w/{$ws->publicId()}/agent/turns/{$turn->publicId()}"];
    }
    $this->message = $this->actingAs($this->a->owner)->postJson("{$this->a->api}/correction", ['text' => 'Sí enviamos a Cali.'])->assertCreated()->json('message.id');
    // Todas las rutas de una respuesta.
    $this->routes = [['get', 'basis'], ['get', 'correction'], ['post', 'correction'], ['post', "correction/{$this->message}/apply"], ['post', "correction/{$this->message}/check"],
        ['post', "correction/{$this->message}/undo"], ['post', "correction/{$this->message}/dismiss"]];
    // Comprobar y deshacer son de quien administra el agente: a los demás se les dice que no, exista o no.
    $this->all = function ($user, string $base, int $status, bool $manages = true): void {
        foreach ($this->routes as [$verb, $path]) {
            $this->actingAs($user)->json($verb, "{$base}/{$path}", $path === 'correction' ? ['text' => 'Hola'] : [])
                ->assertStatus(! $manages && in_array(basename($path), ['check', 'undo'], true) ? 403 : $status);
        }
    };
});

it('otro negocio no lee ni corrige una respuesta', function () {
    // Con su espacio de trabajo y la respuesta del otro, y con el espacio de trabajo del otro.
    ($this->all)($this->b->owner, "/api/w/{$this->b->ws->publicId()}/agent/turns/{$this->a->turn->publicId()}", 404);
    ($this->all)($this->b->owner, $this->a->api, 404);
    // Con su propia respuesta y la corrección del otro.
    foreach (['apply', 'check', 'undo', 'dismiss'] as $step) {
        $this->actingAs($this->b->owner)->postJson("{$this->b->api}/correction/{$this->message}/{$step}")->assertNotFound();
    }
    foreach ([$this->a->ws, $this->b->ws] as $ws) {
        expect(app(CurrentWorkspace::class)->run($ws, fn () => AgentLesson::query()->count()))->toBe(0);
    }
});

it('del mismo equipo, solo quien ve ese chat; y nadie aplica la propuesta de otra persona', function () {
    $agent = $this->addMember($this->a->ws, WorkspaceRole::Agent);
    ($this->all)($agent, $this->a->api, 404, false);
    // Tampoco por «Entrenar»: la conversación trae lo que escribió el cliente.
    $this->actingAs($agent)->postJson("/api/w/{$this->a->ws->publicId()}/agent/training", ['kind' => 'turn', 'turn' => $this->a->turn->publicId()])->assertNotFound();

    app(CurrentWorkspace::class)->run($this->a->ws, fn () => Conversation::query()->whereKey($this->a->turn->conversation_id)->update(['assignee_id' => $agent->id]));
    $this->actingAs($agent)->getJson("{$this->a->api}/basis")->assertOk()->assertJsonPath('can_manage', false);
    $this->actingAs($agent)->getJson("{$this->a->api}/correction")->assertOk()->assertJsonPath('correction', null);
    $this->actingAs($agent)->postJson("{$this->a->api}/correction/{$this->message}/apply")->assertNotFound();
    $this->actingAs($agent)->postJson("{$this->a->api}/correction/{$this->message}/dismiss")->assertNotFound();
    $this->actingAs($agent)->postJson("{$this->a->api}/correction", ['text' => 'Sí.', 'after' => $this->message])->assertNotFound();
    expect(app(CurrentWorkspace::class)->run($this->a->ws, fn () => AgentTraining::query()->count()))->toBe(1);

    // Una respuesta de «Pruébalo» no tiene chat: no se corrige desde aquí.
    $test = app(CurrentWorkspace::class)->run($this->a->ws, fn () => AgentTurn::query()->create(['workspace_id' => $this->a->ws->id, 'mode' => 'assist', 'is_test' => true, 'status' => 'suggested', 'suggestion' => 'Hola.']));
    $this->actingAs($this->a->owner)->getJson("/api/w/{$this->a->ws->publicId()}/agent/turns/{$test->publicId()}/basis")->assertNotFound();
});

it('quien no atiende la bandeja no entra', function () {
    ($this->all)($this->addMember($this->a->ws, WorkspaceRole::Viewer), $this->a->api, 403);
});
