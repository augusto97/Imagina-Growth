<?php

use App\Domain\Capture\Support\TeamOptIn;
use App\Domain\Contacts\Models\Contact;
use App\Domain\Messaging\Enums\MessageKind;
use App\Domain\Messaging\Models\Conversation;
use App\Domain\Messaging\Testing\FakeMessageDispatcher;
use App\Domain\Services\Leads\Jobs\ExtractLeadBrief;
use App\Domain\Services\Leads\Jobs\QualifyLeadWithAi;
use App\Domain\Services\Leads\Jobs\RescoreLeadHistory;
use App\Domain\Workspaces\Enums\WorkspaceRole;
use App\Support\Pii\BlindIndex;
use App\Support\Tenancy\CurrentWorkspace;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Tests\Feature\Messaging\Support\MessagingFixtures;

/*
 * 0.32.0, K12: «Pedir permiso» de promociones por WhatsApp desde el perfil y la bandeja, con la misma pregunta y la
 * misma prueba de consentimiento de los chats con atribución (WhatsAppOptIn), solo con la ventana de 24 h abierta.
 */
uses(MessagingFixtures::class);

beforeEach(function () {
    $this->travelTo(CarbonImmutable::parse('2026-11-30 09:00', 'America/Bogota'));
    $this->setUpMessaging(); // WhatsApp oficial y Ana (+57 300 123 4567) con consentimiento
    $this->travelTo(CarbonImmutable::parse('2026-11-30 10:00', 'America/Bogota'));
    Queue::fake([ExtractLeadBrief::class, QualifyLeadWithAi::class, RescoreLeadHistory::class]);
    $this->api = "/api/w/{$this->ws->publicId()}";
    $this->sent = FakeMessageDispatcher::install();
});

function toiWebhook(object $test, array $message, string $from): void
{
    $body = json_encode(['object' => 'whatsapp_business_account', 'entry' => [['id' => '2222', 'changes' => [['field' => 'messages', 'value' => [
        'messaging_product' => 'whatsapp', 'metadata' => ['phone_number_id' => '1111'],
        'contacts' => [['wa_id' => $from, 'profile' => ['name' => 'Luisa']]],
        'messages' => [['from' => $from, 'id' => 'wamid.IN'.Str::random(10), 'timestamp' => (string) now()->getTimestamp()] + $message],
    ]]]]]]);
    $test->call('POST', '/webhooks/meta', [], [], [], [
        'CONTENT_TYPE' => 'application/json',
        'HTTP_X_HUB_SIGNATURE_256' => 'sha256='.hash_hmac('sha256', (string) $body, 'meta-app-secret'),
    ], (string) $body)->assertOk();
}

function toiSays(object $test, string $text, string $from = '573009998877'): void
{
    toiWebhook($test, ['type' => 'text', 'text' => ['body' => $text]], $from);
}

function toiTaps(object $test, string $id, string $title, string $from = '573009998877'): void
{
    toiWebhook($test, ['type' => 'interactive', 'interactive' => ['type' => 'button_reply', 'button_reply' => ['id' => $id, 'title' => $title]]], $from);
}

/** @return array{0: Contact, 1: Conversation} */
function toiChat(object $test, string $phone = '+573009998877'): array
{
    return app(CurrentWorkspace::class)->run($test->ws, function () use ($test, $phone) {
        $contact = Contact::query()->where('phone_bidx', BlindIndex::phone($test->ws->id, $phone))->firstOrFail();

        return [$contact, Conversation::query()->where('contact_id', $contact->id)->firstOrFail()];
    });
}

it('pide el permiso en un chat abierto con dos botones y el «Sí, quiero» registra el consentimiento con su prueba', function () {
    toiSays($this, 'Hola, ¿tienen envíos a Pereira?');
    [$luisa, $chat] = toiChat($this);
    $chatUrl = "{$this->api}/inbox/conversations/{$chat->publicId()}/whatsapp-optin";

    $this->actingAs($this->owner)->getJson($chatUrl)->assertOk()->assertJsonPath('state', 'available');
    $this->actingAs($this->owner)->getJson("{$this->api}/contacts/{$luisa->publicId()}/whatsapp-optin")->assertOk()
        ->assertJsonPath('state', 'available')->assertJsonPath('conversation', $chat->publicId());

    $before = count($this->sent->dispatched);
    $this->actingAs($this->owner)->postJson("{$this->api}/contacts/{$luisa->publicId()}/whatsapp-optin")->assertOk()
        ->assertJsonPath('state', 'asked_recently')->assertJsonPath('status', 'queued');
    expect(count($this->sent->dispatched))->toBe($before + 1);
    $ask = collect($this->sent->dispatched)->last();
    expect($ask->kind)->toBe(MessageKind::Service)->and($ask->sourceType)->toBe('inbox')->and($ask->sourceId)->toBe($chat->id)
        ->and($ask->context['interactive']['body']['text'])->toContain('Al tocar «Sí, quiero» aceptas');
    $buttons = $ask->context['interactive']['action']['buttons'];
    expect($buttons[0]['reply']['id'])->toBe('igr_optin:y:t'.$chat->id)->and($buttons[1]['reply']['id'])->toBe('igr_optin:n:t'.$chat->id);
    $asked = DB::table('conversation_events')->where('conversation_id', $chat->id)->where('kind', TeamOptIn::ASKED)->sole();
    expect($asked->actor)->toBe((string) $this->owner->id);

    // No se pregunta dos veces en la semana.
    $this->actingAs($this->owner)->getJson($chatUrl)->assertOk()->assertJsonPath('state', 'asked_recently');
    $this->actingAs($this->owner)->postJson($chatUrl)->assertStatus(409)->assertJsonPath('state', 'asked_recently');

    // El toque de otra persona no vale.
    toiTaps($this, 'igr_optin:y:t'.$chat->id, 'Sí, quiero', '573005550000');
    expect(DB::table('contact_consents')->where('contact_id', $luisa->id)->where('channel', 'whatsapp')->exists())->toBeFalse();

    toiTaps($this, 'igr_optin:y:t'.$chat->id, 'Sí, quiero');
    $consent = DB::table('contact_consents')->where('contact_id', $luisa->id)->where('channel', 'whatsapp')->where('purpose', 'marketing')->first();
    expect($consent->status)->toBe('granted')->and($consent->source)->toBe('whatsapp_button');
    $evidence = json_decode((string) DB::table('consent_events')->where('contact_id', $luisa->id)->orderByDesc('id')->value('evidence'), true);
    expect($evidence)->toMatchArray(['prompt' => 'team_request', 'conversation' => $chat->publicId(), 'asked_by' => (string) $this->owner->id, 'button_payload' => 'igr_optin:y:t'.$chat->id])
        ->and($evidence['legal_text'])->not->toBeEmpty();
    expect(collect($this->sent->dispatched)->last()->context['text'])->toContain('responde «baja»');
    $this->actingAs($this->owner)->getJson($chatUrl)->assertOk()->assertJsonPath('state', 'granted');
    expect(DB::table('conversation_events')->where('conversation_id', $chat->id)->where('kind', TeamOptIn::ANSWERED)->value('data'))->toContain('yes');
    // La historia del chat dice quién preguntó y qué respondió.
    $events = collect($this->actingAs($this->owner)->getJson("{$this->api}/inbox/conversations/{$chat->publicId()}")->assertOk()->json('events'));
    expect($events->pluck('kind')->all())->toContain(TeamOptIn::ASKED, TeamOptIn::ANSWERED)
        ->and($events->firstWhere('kind', TeamOptIn::ANSWERED)['data'])->toBe(['answer' => 'yes']);
});

it('«No, gracias» no da consentimiento y no se vuelve a ofrecer; sin preguntar, un toque no vale', function () {
    toiSays($this, 'Hola');
    [$luisa, $chat] = toiChat($this);
    // Un botón escrito a mano sin la pregunta: no hace nada.
    toiTaps($this, 'igr_optin:y:t'.$chat->id, 'Sí, quiero');
    expect(DB::table('contact_consents')->where('contact_id', $luisa->id)->exists())->toBeFalse();

    $chatUrl = "{$this->api}/inbox/conversations/{$chat->publicId()}/whatsapp-optin";
    $this->actingAs($this->owner)->postJson($chatUrl)->assertOk();
    toiTaps($this, 'igr_optin:n:t'.$chat->id, 'No, gracias');
    expect(DB::table('contact_consents')->where('contact_id', $luisa->id)->exists())->toBeFalse()
        ->and(collect($this->sent->dispatched)->last()->context['text'])->toContain('Solo te escribiremos para responder');

    $this->travel(8)->days();
    toiSays($this, '¿Y el precio?');
    $this->actingAs($this->owner)->getJson($chatUrl)->assertOk()->assertJsonPath('state', 'declined');
});

it('no lo ofrece con la ventana cerrada, a quien ya aceptó ni a quien no es cliente', function () {
    toiSays($this, 'Hola');
    [$luisa, $chat] = toiChat($this);
    $chatUrl = "{$this->api}/inbox/conversations/{$chat->publicId()}/whatsapp-optin";

    $this->travel(25)->hours();
    $this->actingAs($this->owner)->getJson($chatUrl)->assertOk()->assertJsonPath('state', 'window_closed');
    $this->actingAs($this->owner)->postJson($chatUrl)->assertStatus(409)->assertJsonPath('state', 'window_closed');

    toiSays($this, 'Hola de nuevo');
    app(CurrentWorkspace::class)->run($this->ws, fn () => $luisa->forceFill(['relationship' => 'personal'])->save());
    $this->actingAs($this->owner)->getJson($chatUrl)->assertOk()->assertJsonPath('state', 'not_business');

    toiSays($this, 'Hola', '573001234567'); // Ana ya aceptó
    [, $anaChat] = toiChat($this, '+573001234567');
    $this->actingAs($this->owner)->getJson("{$this->api}/inbox/conversations/{$anaChat->publicId()}/whatsapp-optin")->assertOk()->assertJsonPath('state', 'granted');
});

it('pide la bandeja y ver el chat', function () {
    toiSays($this, 'Hola');
    [$luisa, $chat] = toiChat($this);
    $viewer = $this->addMember($this->ws, WorkspaceRole::Viewer);
    $agent = $this->addMember($this->ws, WorkspaceRole::Agent);

    $this->actingAs($viewer)->getJson("{$this->api}/inbox/conversations/{$chat->publicId()}/whatsapp-optin")->assertForbidden();
    $this->actingAs($agent)->postJson("{$this->api}/inbox/conversations/{$chat->publicId()}/whatsapp-optin")->assertNotFound();
    // Por el perfil, el agente no ve el chat de otro: no hay chat que usar.
    app(CurrentWorkspace::class)->run($this->ws, fn () => $chat->forceFill(['assignee_id' => $this->owner->id])->save());
    app(CurrentWorkspace::class)->run($this->ws, fn () => $luisa->forceFill(['first_source' => ['channel' => 'manual', 'via' => 'team', 'by' => $agent->publicId()]])->save());
    $this->actingAs($agent)->postJson("{$this->api}/contacts/{$luisa->publicId()}/whatsapp-optin")->assertStatus(409)->assertJsonPath('state', 'no_whatsapp');
    expect(DB::table('conversation_events')->where('kind', TeamOptIn::ASKED)->count())->toBe(0);
});

it('el toque queda respondido: el chat deja de esperar al equipo, salvo que el cliente haya escrito algo más (0.73.0)', function () {
    $setup = function (bool $wroteMore): Conversation {
        toiSays($this, 'Hola, ¿tienen envíos a Pereira?');
        [, $chat] = toiChat($this);
        $this->travel(5)->minutes();
        // El equipo respondió y preguntó: el chat ya no espera.
        app(CurrentWorkspace::class)->run($this->ws, fn () => $chat->forceFill(['awaiting_since' => null, 'last_outbound_at' => now()])->save());
        $this->actingAs($this->owner)->postJson("{$this->api}/inbox/conversations/{$chat->publicId()}/whatsapp-optin")->assertOk();
        $this->travel(5)->minutes();
        if ($wroteMore) {
            toiSays($this, '¿Y cuánto demora?');
            $this->travel(1)->minutes();
        }
        toiTaps($this, 'igr_optin:y:t'.$chat->id, 'Sí, quiero');

        return app(CurrentWorkspace::class)->run($this->ws, fn () => $chat->refresh());
    };

    $chat = $setup(false);
    expect($chat->awaiting_since)->toBeNull()->and($chat->last_outbound_at?->getTimestamp())->toBe(now()->getTimestamp());

    DB::table('contact_consents')->where('contact_id', $chat->contact_id)->delete();
    $this->travel(8)->days();
    expect($setup(true)->awaiting_since)->not->toBeNull();
});
