<?php

use App\Domain\Contacts\Models\Contact;
use App\Domain\Inbox\Outcomes\CloseOutcomes;
use App\Domain\Inbox\Outcomes\OutcomeFacts;
use App\Domain\Messaging\Models\ChannelAccount;
use App\Domain\Messaging\Models\Conversation;
use App\Domain\Payments\Models\PaymentLink;
use App\Domain\Workspaces\Enums\WorkspaceRole;
use App\Support\Tenancy\CurrentWorkspace;
use Carbon\CarbonImmutable;

/*
 * Cerrar con un resultado (0.88.0, hub/CLAUDE.md §4): la lista, la propuesta y las cifras son de cada negocio. Quien atiende en dos no ve en
 * uno cómo terminaron los chats del otro.
 */

beforeEach(function () {
    $this->travelTo(CarbonImmutable::parse('2026-12-10 10:00:00', 'America/Bogota'));
    $this->laura = $this->userWith2fa();
    foreach (['a', 'b'] as $k) {
        $owner = $this->userWith2fa();
        $ws = $this->workspaceFor($owner, "Tienda {$k}");
        $ws->users()->attach($this->laura->id, ['role' => WorkspaceRole::Agent->value]);
        $chat = app(CurrentWorkspace::class)->run($ws, function () use ($ws, $k) {
            $account = ChannelAccount::query()->create(['workspace_id' => $ws->id, 'channel' => 'whatsapp', 'provider' => 'meta_cloud', 'display_name' => 'WA', 'status' => 'active', 'is_default' => true, 'external_id' => "500{$k}", 'config' => []]);
            $contact = Contact::query()->create(['workspace_id' => $ws->id, 'first_name' => "Cliente {$k}", 'country' => 'CO']);

            return Conversation::query()->create(['workspace_id' => $ws->id, 'contact_id' => $contact->id, 'channel_account_id' => $account->id, 'status' => 'open', 'assignee_id' => $this->laura->id, 'last_message_at' => now()]);
        });
        $this->{$k} = (object) ['owner' => $owner, 'ws' => $ws, 'chat' => $chat, 'api' => "/api/w/{$ws->publicId()}/inbox"];
    }
});

it('nadie pregunta, cierra ni corrige el resultado de un chat de otro negocio', function () {
    $foreign = "{$this->a->api}/conversations/{$this->b->chat->publicId()}";
    $this->actingAs($this->laura)->getJson("{$foreign}/outcome")->assertNotFound();
    $this->actingAs($this->laura)->postJson("{$foreign}/outcome/ai")->assertNotFound();
    $this->actingAs($this->laura)->patchJson($foreign, ['status' => 'closed', 'outcome' => 'sold'])->assertNotFound();
    // Y quien no está en ese negocio, ni con su dirección.
    $this->actingAs($this->a->owner)->getJson("{$this->b->api}/conversations/{$this->b->chat->publicId()}/outcome")->assertNotFound();
    $this->actingAs($this->a->owner)->getJson("{$this->b->api}/outcomes")->assertNotFound();
    $this->actingAs($this->a->owner)->putJson("{$this->b->api}/outcomes", ['mode' => 'skip'])->assertNotFound();
    $this->actingAs($this->a->owner)->getJson("{$this->b->api}/outcomes/stats")->assertNotFound();
    expect($this->b->chat->refresh()->status)->toBe('open');
});

it('la lista de un negocio no vale en el otro', function () {
    $key = $this->actingAs($this->b->owner)->putJson("{$this->b->api}/outcomes", ['mode' => 'required', 'outcomes' => [['name' => 'Agendó', 'color' => 'pink'], ['key' => 'sold']]])->assertOk()->json('outcomes.0.key');
    $this->actingAs($this->laura)->patchJson("{$this->a->api}/conversations/{$this->a->chat->publicId()}", ['status' => 'closed', 'outcome' => $key])->assertStatus(422)->assertJsonValidationErrors('outcome');
    expect($this->actingAs($this->laura)->getJson("{$this->a->api}/settings")->json('close.mode'))->toBe('ask')
        ->and($this->actingAs($this->laura)->getJson("{$this->a->api}/settings")->json('close.outcomes.*.name'))->not->toContain('Agendó');
    $this->actingAs($this->laura)->patchJson("{$this->b->api}/conversations/{$this->b->chat->publicId()}", ['status' => 'closed', 'outcome' => $key])->assertOk();
    app(CurrentWorkspace::class)->run($this->a->ws, fn () => expect(CloseOutcomes::used($this->a->ws->id))->toBe([]));
});

it('las cifras y la lista que abren son del negocio donde está', function () {
    foreach (['a' => 'sold', 'b' => 'expensive'] as $k => $outcome) {
        $this->actingAs($this->laura)->patchJson("{$this->{$k}->api}/conversations/{$this->{$k}->chat->publicId()}", ['status' => 'closed', 'outcome' => $outcome])->assertOk();
    }
    foreach (['a' => 'sold', 'b' => 'expensive'] as $k => $outcome) {
        $s = $this->actingAs($this->laura)->getJson("{$this->{$k}->api}/outcomes/stats?days=7")->assertOk()->json();
        expect($s['total'])->toBe(1)->and($s['cells'][0]['outcome'])->toBe($outcome);
        $list = $this->actingAs($this->laura)->getJson("{$this->{$k}->api}/conversations?view=all&status=all&closed_by={$this->laura->publicId()}")->assertOk()->json('data.*.id');
        expect($list)->toBe([$this->{$k}->chat->publicId()]);
    }
});

it('lo que pagó en otro negocio no propone nada en este', function () {
    app(CurrentWorkspace::class)->run($this->b->ws, fn () => PaymentLink::query()->create(['workspace_id' => $this->b->ws->id, 'provider' => 'mercadopago', 'contact_id' => $this->a->chat->contact_id, 'conversation_id' => $this->a->chat->id, 'kind' => 'payment',
        'concept' => 'Asesoría', 'amount' => '80000', 'currency' => 'COP', 'status' => 'paid', 'paid_at' => now(), 'created_via' => 'inbox']));
    app(CurrentWorkspace::class)->run($this->a->ws, fn () => expect(OutcomeFacts::propose($this->a->ws, $this->a->chat->refresh()))->toBe([null, null]));
});
