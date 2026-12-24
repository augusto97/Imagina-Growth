<?php

use App\Domain\Contacts\Models\Contact;
use App\Domain\Inbox\Events\InboundMessageReceived;
use App\Domain\Intelligence\Ai\Agent\Models\ConversationTopic;
use App\Domain\Intelligence\Ai\Agent\Support\ConversationTopics;
use App\Domain\Messaging\Coexistence\BusinessAppMessages;
use App\Domain\Segments\Jobs\EvaluateContactSegmentsJob;
use App\Domain\Segments\Listeners\QueueChatSegmentEvaluation;
use App\Domain\Segments\Models\Segment;
use App\Domain\Segments\Support\DependencyIndex;
use App\Domain\Segments\Support\PendingSegmentEvaluation;
use App\Domain\Segments\Support\SegmentSignals;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Tests\Feature\Strategies\Support\StrategyFixtures;

uses(StrategyFixtures::class);

/*
 * 0.32.0, K5 (docs/revision-modulos-2026-12.md): grupos según los chats (`type: chat`). Escribió por un canal en los
 * últimos N días, la intención y el tema del chat, una etiqueta, si lo atendió la IA, la calificación y «preguntó por
 * comprar y no compró en N días»; todo sobre columnas consultables y recalculado en tiempo real con `chat.changed`.
 */

beforeEach(function () {
    $this->travelTo(CarbonImmutable::parse('2026-12-10 10:00', 'America/Bogota'));
    $this->strategyWorld(channels: ['whatsapp', 'messenger']);
    $this->wa = (string) DB::table('channel_accounts')->where('workspace_id', $this->ws->id)->where('channel', 'whatsapp')->value('id');
    $this->fb = (string) DB::table('channel_accounts')->where('workspace_id', $this->ws->id)->where('channel', 'messenger')->value('id');
    $this->base = "/api/w/{$this->ws->publicId()}/segments";
});

function csContact($test, string $name): Contact
{
    return $test->inWs(fn () => Contact::query()->create(['workspace_id' => $test->ws->id, 'first_name' => $name, 'phone' => '+57300'.random_int(1000000, 9999999)]));
}

/** Un chat del contacto con un mensaje suyo en `$at`; devuelve el ID interno del chat. */
function csChat($test, Contact $contact, CarbonImmutable $at, array $cols = [], ?string $account = null, string $channel = 'whatsapp', ?string $source = 'inbox'): string
{
    $account ??= $test->wa;
    $id = (string) DB::table('conversations')->where('channel_account_id', $account)->where('contact_id', $contact->id)->value('id');
    if ($id === '') {
        $id = strtoupper((string) Str::ulid());
        DB::table('conversations')->insert($cols + ['id' => $id, 'workspace_id' => $test->ws->id, 'contact_id' => $contact->id, 'channel_account_id' => $account,
            'status' => 'open', 'ai_mode' => 'auto', 'last_inbound_at' => $at, 'created_at' => $at, 'updated_at' => $at]);
    }
    DB::table('messages')->insert(['id' => strtoupper((string) Str::ulid()), 'workspace_id' => $test->ws->id, 'contact_id' => $contact->id, 'conversation_id' => $id,
        'channel_account_id' => $account, 'channel' => $channel, 'direction' => 'in', 'kind' => 'service', 'source_type' => $source, 'status' => 'received',
        'created_at' => $at, 'updated_at' => $at]);

    return $id;
}

function csScore($test, string $conversation, Contact $contact, int $score, ?string $topic, CarbonImmutable $at, bool $latest = true): void
{
    DB::table('ai_conversation_scores')->insert(['id' => strtoupper((string) Str::ulid()), 'workspace_id' => $test->ws->id, 'conversation_id' => $conversation,
        'contact_id' => $contact->id, 'latest' => $latest, 'score' => $score, 'resolution' => 'ai', 'sentiment' => 'neutral', 'topic_id' => $topic,
        'scored_at' => $at, 'created_at' => $at, 'updated_at' => $at]);
}

function csCount($test, array $condition): int
{
    return (int) $test->actingAs($test->owner)->postJson($test->base.'/preview', ['definition' => ['op' => 'and', 'conditions' => [['type' => 'chat'] + $condition]]])
        ->assertOk()->json('count');
}

it('segmenta por quién escribió, por canal y en los últimos N días, sin el historial de la app', function () {
    $now = CarbonImmutable::now();
    $ana = csContact($this, 'Ana');
    $beto = csContact($this, 'Beto');
    $caro = csContact($this, 'Caro');
    csContact($this, 'Nunca');
    csChat($this, $ana, $now->subDays(2));
    csChat($this, $ana, $now->subDay());
    csChat($this, $beto, $now->subDays(40), account: $this->fb, channel: 'messenger');
    csChat($this, $caro, $now->subDay(), source: BusinessAppMessages::HISTORY); // historial importado: no cuenta

    expect(csCount($this, ['field' => 'wrote', 'operator' => 'ever']))->toBe(2)
        ->and(csCount($this, ['field' => 'wrote', 'operator' => 'ever', 'window' => ['kind' => 'last_days', 'days' => 7]]))->toBe(1)
        ->and(csCount($this, ['field' => 'wrote', 'operator' => 'never', 'window' => ['kind' => 'last_days', 'days' => 7]]))->toBe(3)
        ->and(csCount($this, ['field' => 'wrote', 'channel' => 'messenger', 'operator' => 'ever']))->toBe(1)
        ->and(csCount($this, ['field' => 'wrote', 'operator' => 'count_gte', 'value' => 2]))->toBe(1);
});

it('segmenta por intención, etiqueta, tema, calificación y si lo atendió la IA', function () {
    $now = CarbonImmutable::now();
    $ana = csContact($this, 'Ana');
    $beto = csContact($this, 'Beto');
    $caro = csContact($this, 'Caro');
    $cAna = csChat($this, $ana, $now->subDay(), ['intent' => 'purchase', 'labels' => json_encode(['mayorista'])]);
    $cBeto = csChat($this, $beto, $now->subDays(3), ['intent' => 'complaint']);
    $cCaro = csChat($this, $caro, $now->subDays(3), ['intent' => 'support', 'labels' => json_encode(['vip', 'mayorista'])]);
    [$envios, $precios] = $this->inWs(fn () => [
        ConversationTopic::query()->create(['workspace_id' => $this->ws->id, 'name' => 'Envíos', 'slug' => 'envios', 'last_seen_at' => now()]),
        ConversationTopic::query()->create(['workspace_id' => $this->ws->id, 'name' => 'Precios', 'slug' => 'precios', 'last_seen_at' => now()]),
    ]);
    csScore($this, $cAna, $ana, 5, $precios->id, $now->subHours(5));
    csScore($this, $cBeto, $beto, 1, $envios->id, $now->subDay());
    csScore($this, $cCaro, $caro, 2, $precios->id, $now->subDays(20), latest: false); // ya no es la vigente
    csScore($this, $cCaro, $caro, 4, $envios->id, $now->subDays(2));
    DB::table('ai_agent_turns')->insert(['id' => strtoupper((string) Str::ulid()), 'workspace_id' => $this->ws->id, 'conversation_id' => $cAna,
        'mode' => 'auto', 'status' => 'replied', 'is_test' => false, 'created_at' => $now->subDay(), 'updated_at' => $now->subDay()]);
    DB::table('ai_agent_turns')->insert(['id' => strtoupper((string) Str::ulid()), 'workspace_id' => $this->ws->id, 'conversation_id' => $cBeto,
        'mode' => 'auto', 'status' => 'failed', 'is_test' => false, 'created_at' => $now->subDay(), 'updated_at' => $now->subDay()]);

    expect(csCount($this, ['field' => 'intent', 'operator' => 'in', 'value' => ['purchase', 'complaint']]))->toBe(2)
        ->and(csCount($this, ['field' => 'intent', 'operator' => 'in', 'value' => ['complaint'], 'window' => ['kind' => 'last_days', 'days' => 2]]))->toBe(0)
        ->and(csCount($this, ['field' => 'intent', 'operator' => 'not_in', 'value' => ['purchase']]))->toBe(2)
        ->and(csCount($this, ['field' => 'label', 'operator' => 'contains_any', 'value' => ['mayorista']]))->toBe(2)
        ->and(csCount($this, ['field' => 'label', 'operator' => 'not_contains', 'value' => ['vip']]))->toBe(2)
        ->and(csCount($this, ['field' => 'topic', 'operator' => 'in', 'value' => [$precios->publicId()]]))->toBe(1)
        ->and(csCount($this, ['field' => 'topic', 'operator' => 'not_in', 'value' => [$envios->publicId()]]))->toBe(1)
        ->and(csCount($this, ['field' => 'rating', 'operator' => 'lte', 'value' => 2]))->toBe(1)
        ->and(csCount($this, ['field' => 'rating', 'operator' => 'between', 'value' => [4, 5]]))->toBe(2)
        ->and(csCount($this, ['field' => 'ai_attended', 'operator' => 'is_true']))->toBe(1)
        ->and(csCount($this, ['field' => 'ai_attended', 'operator' => 'is_false']))->toBe(2);

    // Un tema que se unió a otro sigue sirviendo: apunta al tema vivo (sus calificaciones se movieron allí).
    $this->inWs(fn () => ConversationTopics::merge($precios, $envios));
    expect(csCount($this, ['field' => 'topic', 'operator' => 'in', 'value' => [$precios->publicId()]]))->toBe(3);
});

it('encuentra a quien preguntó por comprar y no compró en N días', function () {
    $now = CarbonImmutable::now();
    $ana = csContact($this, 'Ana');   // preguntó hace 5 días y no compró
    $beto = csContact($this, 'Beto'); // preguntó hace 5 días y compró ayer
    $caro = csContact($this, 'Caro'); // preguntó ayer: aún no pasan los 3 días
    $dani = csContact($this, 'Dani'); // preguntó por soporte
    csChat($this, $ana, $now->subDays(5), ['intent' => 'purchase']);
    csChat($this, $beto, $now->subDays(5), ['intent' => 'purchase']);
    csChat($this, $caro, $now->subDay(), ['intent' => 'purchase']);
    csChat($this, $dani, $now->subDays(5), ['intent' => 'support']);
    DB::table('orders')->insert(['id' => strtoupper((string) Str::ulid()), 'workspace_id' => $this->ws->id, 'site_id' => $this->site->id, 'contact_id' => $beto->id,
        'external_id' => (string) Str::uuid(), 'status' => 'processing', 'is_paid' => true, 'paid_at' => $now->subDay(), 'currency' => 'COP',
        'total' => 1000, 'total_ws' => 1000, 'created_at' => $now->subDay(), 'updated_at' => $now->subDay()]);

    expect(csCount($this, ['field' => 'asked_no_purchase', 'value' => 3]))->toBe(1)
        ->and(csCount($this, ['field' => 'asked_no_purchase', 'value' => 3, 'window' => ['kind' => 'last_days', 'days' => 4]]))->toBe(0);
});

it('valida las condiciones de los chats y ofrece sus opciones', function () {
    $bad = fn (array $c) => $this->actingAs($this->owner)->postJson($this->base.'/preview', ['definition' => ['op' => 'and', 'conditions' => [['type' => 'chat'] + $c]]])
        ->assertUnprocessable();
    $bad(['field' => 'inventado', 'operator' => 'ever']);
    $bad(['field' => 'intent', 'operator' => 'in', 'value' => ['inventada']]);
    $bad(['field' => 'wrote', 'channel' => 'fax', 'operator' => 'ever']);
    $bad(['field' => 'rating', 'operator' => 'gte', 'value' => 9]);
    $bad(['field' => 'asked_no_purchase', 'value' => 500]);
    $bad(['field' => 'topic', 'operator' => 'in', 'value' => ['act_noexiste']]);
    $bad(['field' => 'ai_attended', 'operator' => 'gte', 'value' => 1]);

    $this->actingAs($this->owner)->getJson($this->base.'/options')->assertOk()
        ->assertJsonPath('chat_fields.0.key', 'wrote')
        ->assertJsonPath('chat_channels', ['any', 'whatsapp', 'messenger', 'instagram', 'web', 'email'])
        ->assertJsonPath('relationships.0.key', 'customer');
});

it('los cambios de un chat recalculan en tiempo real los grupos según los chats', function () {
    expect(DependencyIndex::isRelevant([['id' => 'x', 'events' => [], 'kinds' => ['chat']]], SegmentSignals::CHAT_CHANGED))->toBeTrue()
        ->and(DependencyIndex::isRelevant([['id' => 'x', 'events' => [], 'kinds' => ['chat']]], 'order.paid'))->toBeTrue()
        ->and(DependencyIndex::isRelevant([['id' => 'y', 'events' => [], 'kinds' => ['messaging']]], SegmentSignals::CHAT_CHANGED))->toBeFalse();

    $ana = csContact($this, 'Ana');
    $segment = $this->inWs(fn () => Segment::query()->create(['workspace_id' => $this->ws->id, 'name' => 'Escribieron esta semana', 'kind' => Segment::KIND_DYNAMIC,
        'definition' => ['op' => 'and', 'conditions' => [['type' => 'chat', 'field' => 'wrote', 'channel' => 'any', 'operator' => 'ever', 'window' => ['kind' => 'last_days', 'days' => 7]]]],
        'last_computed_at' => now()]));
    DependencyIndex::forget($this->ws->id);
    Queue::fake();

    expect(Event::getRawListeners()[InboundMessageReceived::class] ?? [])->toContain(QueueChatSegmentEvaluation::class);
    app(QueueChatSegmentEvaluation::class)->handle(new InboundMessageReceived($this->ws->id, 'msg', null, $ana->id, false));

    Queue::assertPushed(EvaluateContactSegmentsJob::class, fn ($job) => $job->contactId === $ana->id);
    expect(PendingSegmentEvaluation::take($this->ws->id, $ana->id))->toContain($segment->id);
});
