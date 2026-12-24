<?php

use App\Domain\Contacts\Models\Contact;
use App\Domain\Intelligence\Ai\Agent\Models\ConversationScore;
use App\Domain\Messaging\Models\ChannelAccount;
use App\Domain\Messaging\Models\Conversation;
use App\Support\Tenancy\CurrentWorkspace;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Cache;
use Tests\Feature\Messaging\Support\MessagingFixtures;

/*
 * Los filtros de la lista de chats solo con lo que existe (0.59.2, `InboxFilterOptions`): los canales conectados, las
 * intenciones que ya tiene algún chat, la nota si hay chats calificados y las vistas «Con IA» y «No son clientes».
 */

uses(MessagingFixtures::class);

beforeEach(function () {
    $this->setUpMessaging();
    $this->now = CarbonImmutable::parse('2026-12-15 10:00:00', 'UTC');
    $this->travelTo($this->now);
    $this->api = "/api/w/{$this->ws->publicId()}/inbox";
    $this->in = fn (callable $fn) => app(CurrentWorkspace::class)->run($this->ws, $fn);
});

function optionsChat($test, array $attrs = [], array $contact = []): Conversation
{
    return ($test->in)(function () use ($test, $attrs, $contact): Conversation {
        $person = Contact::query()->create($contact + ['workspace_id' => $test->ws->id, 'first_name' => 'Cliente '.uniqid(), 'country' => 'CO']);

        return Conversation::query()->create($attrs + ['workspace_id' => $test->ws->id, 'contact_id' => $person->id, 'channel_account_id' => $test->wa->id,
            'status' => 'open', 'last_message_at' => $test->now->subMinutes(1)]);
    });
}

function optionsAccount($test, string $channel, string $status, ?string $workspaceId = null): ChannelAccount
{
    $ws = $workspaceId ?? $test->ws->id;

    return ChannelAccount::withoutWorkspaceScope()->create(['workspace_id' => $ws, 'channel' => $channel, 'provider' => $channel === 'web' ? 'web' : 'meta_'.$channel,
        'display_name' => ucfirst($channel), 'status' => $status, 'external_id' => uniqid(), 'is_default' => false]);
}

it('solo ofrece los canales conectados y lo que ya existe en los chats', function () {
    // WhatsApp (de las pruebas) activo, Instagram con error (sigue conectado), Messenger desconectado y el correo no es un chat.
    optionsAccount($this, 'instagram', 'error');
    optionsAccount($this, 'messenger', 'disconnected');
    optionsChat($this);

    $first = $this->actingAs($this->owner)->getJson("{$this->api}/conversations")->assertOk();
    expect($first->json('available'))->toBe(['channels' => ['whatsapp', 'instagram'], 'intents' => [], 'quality' => false, 'ai' => false, 'personal' => false, 'outcomes' => [], 'mentioned' => false]);

    // Con chats clasificados, calificados, con la IA y de la familia.
    $sale = optionsChat($this, ['intent' => 'complaint', 'ai_mode' => 'auto']);
    optionsChat($this, ['intent' => 'purchase']);
    optionsChat($this, [], ['relationship' => 'personal']);
    ($this->in)(fn () => ConversationScore::query()->create(['workspace_id' => $this->ws->id, 'conversation_id' => $sale->id, 'contact_id' => $sale->contact_id,
        'latest' => true, 'score' => 2, 'resolution' => 'ai', 'sentiment' => 'neutral', 'ai_involved' => true, 'messages' => 4, 'source' => 'ai', 'scored_at' => now()]));
    Cache::flush();

    $again = $this->actingAs($this->owner)->getJson("{$this->api}/conversations")->assertOk();
    expect($again->json('available'))->toBe(['channels' => ['whatsapp', 'instagram'], 'intents' => ['purchase', 'complaint'], 'quality' => true, 'ai' => true, 'personal' => true, 'outcomes' => [], 'mentioned' => false]);

});

it('ofrece solo los resultados con los que ya terminó algún chat, y «sin resultado» si alguno se cerró así (0.88.0)', function () {
    $ended = fn (Conversation $c, ?string $outcome) => ($this->in)(fn () => $c->forceFill(['outcome' => $outcome, 'outcome_at' => $this->now])->save());
    $ended(optionsChat($this, ['status' => 'closed']), 'quoted');
    // El que se volvió a abrir conserva cómo terminó la última vez.
    $ended(optionsChat($this), 'sold');
    // Cerrado antes de la 0.88.0: nadie dijo cómo terminó, y no cuenta como «sin resultado».
    optionsChat($this, ['status' => 'closed']);
    $offered = fn (): array => $this->actingAs($this->owner)->getJson("{$this->api}/conversations")->assertOk()->json('available.outcomes');
    expect($offered())->toEqualCanonicalizing(['quoted', 'sold']);

    $ended(optionsChat($this, ['status' => 'closed']), null);
    Cache::flush();
    expect($offered())->toEqualCanonicalizing(['quoted', 'sold', 'none']);
});

it('se guarda un minuto y nunca mezcla los canales de otro negocio', function () {
    $other = $this->workspaceFor($this->userWith2fa());
    optionsAccount($this, 'messenger', 'active', $other->id);
    optionsAccount($this, 'web', 'active', $other->id);

    expect($this->actingAs($this->owner)->getJson("{$this->api}/conversations")->assertOk()->json('available.channels'))->toBe(['whatsapp']);

    // Un canal nuevo aparece al pasar el minuto de la caché.
    optionsAccount($this, 'web', 'active');
    expect($this->actingAs($this->owner)->getJson("{$this->api}/conversations")->json('available.channels'))->toBe(['whatsapp']);
    $this->travel(61)->seconds();
    expect($this->actingAs($this->owner)->getJson("{$this->api}/conversations")->json('available.channels'))->toBe(['whatsapp', 'web']);
});
