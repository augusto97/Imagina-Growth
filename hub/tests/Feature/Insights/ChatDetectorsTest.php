<?php

require_once __DIR__.'/InsightsHelpers.php';

use App\Domain\Messaging\Models\Message;
use App\Support\Tenancy\CurrentWorkspace;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/*
 * Recomendaciones sobre los chats (0.29.0, revisión de módulos R7): los detectores #25 a #28 miran los chats, usan las
 * ventas desde conversaciones de MoneyGenerated (la misma cifra del Inicio), callan con pocos datos y dan una acción
 * que resuelve.
 */

beforeEach(fn () => insightsSetUp($this));

function chatInsight($test, string $key): ?object
{
    insightsRun($test, [$key]);

    return insightsOf($test)->where('detector_key', $key)->first();
}

/** Un mensaje del chat; devuelve su ID. */
function chatMessage($test, string $contactId, string $conversationId, string $direction, CarbonImmutable $at, array $attrs = []): string
{
    $id = strtoupper((string) Str::ulid());
    DB::table('messages')->insert($attrs + ['id' => $id, 'workspace_id' => $test->ws->id, 'contact_id' => $contactId, 'conversation_id' => $conversationId,
        'channel' => 'whatsapp', 'direction' => $direction, 'kind' => 'service', 'source_type' => 'inbox',
        'status' => $direction === 'out' ? 'delivered' : 'received', 'idempotency_key' => Str::random(24),
        'created_at' => $at->utc(), 'updated_at' => $at->utc()]);

    return $id;
}

/** Una venta pagada; con `$messageId` de la bandeja es una venta desde conversaciones. */
function chatSale($test, string $contactId, CarbonImmutable $paidAt, float $total, array $attrs = []): string
{
    return insightsOrder($test, $attrs + ['contact_id' => $contactId, 'paid_at' => $paidAt->utc(), 'total' => $total, 'total_ws' => $total, 'created_at' => $paidAt->utc()]);
}

/**
 * Un chat: escribe la persona y, si `$replyAfter` no es null, se le responde esos segundos después; con `$sale` compra
 * desde esa respuesta al día siguiente.
 */
function cdtChatWith($test, CarbonImmutable $askedAt, ?int $replyAfter, ?float $sale = null): string
{
    $contact = insightsContact($test);
    $conversation = strtoupper((string) Str::ulid());
    chatMessage($test, $contact, $conversation, 'in', $askedAt);
    if ($replyAfter !== null) {
        $reply = chatMessage($test, $contact, $conversation, 'out', $askedAt->addSeconds($replyAfter));
        if ($sale !== null) {
            chatSale($test, $contact, $askedAt->addDay(), $sale, ['attributed_message_id' => $reply]);
        }
    }

    return $contact;
}

describe('#25 los chats que esperaron', function () {
    it('compara la compra de los atendidos rápido con los que esperaron y estima con la venta del chat', function () {
        $at = $this->now->subDays(10);
        for ($i = 0; $i < 20; $i++) {
            cdtChatWith($this, $at->subMinutes($i), 120, $i < 8 ? 200000 : null);
        }
        for ($i = 0; $i < 19; $i++) {
            $who = cdtChatWith($this, $at->subMinutes($i), null);
            if ($i === 0) {
                // Compró por una campaña: no es una venta desde conversaciones y no cuenta.
                chatSale($this, $who, $at->addDay(), 500000, ['attributed_campaign_id' => 'CMP1']);
            }
        }
        cdtChatWith($this, $at, 7200, 200000);            // esperó dos horas y compró
        for ($i = 0; $i < 5; $i++) {
            cdtChatWith($this, $at->subMinutes($i), 1200); // ni rápido ni lento: no cuenta
        }

        $i = chatInsight($this, 'chats_waited');

        // 20 que esperaron × (40 % − 5 %) × $200.000.
        expect($i)->not->toBeNull()
            ->and($i->facts['fast_chats'])->toBe(20)->and($i->facts['fast_buyers'])->toBe(8)
            ->and($i->facts['slow_chats'])->toBe(20)->and($i->facts['slow_buyers'])->toBe(1)
            ->and((float) $i->facts['avg_chat_sale'])->toBe(200000.0)
            ->and((float) $i->estimated_impact_ws)->toBe(1400000.0)
            ->and($i->severity)->toBe('warning')
            ->and($i->recommended_action['to'])->toBe('bandeja/agente?seccion=atiende&parte=horario');
    });

    it('calla si los que esperaron compran igual o si hay pocos chats', function (int $fast, int $fastBuyers, int $slowBuyers) {
        $at = $this->now->subDays(10);
        for ($i = 0; $i < $fast; $i++) {
            cdtChatWith($this, $at->subMinutes($i), 120, $i < $fastBuyers ? 100000 : null);
        }
        for ($i = 0; $i < 20; $i++) {
            cdtChatWith($this, $at->subMinutes($i), 7200, $i < $slowBuyers ? 100000 : null);
        }

        expect(chatInsight($this, 'chats_waited'))->toBeNull();
    })->with([
        'compran igual' => [20, 8, 8],
        'pocos chats rápidos' => [10, 8, 0],
    ]);
});

describe('#26 temas que la IA pasa a una persona', function () {
    beforeEach(function () {
        $this->topic = fn (string $name) => tap(strtoupper((string) Str::ulid()), fn ($id) => DB::table('ai_conversation_topics')->insert(['id' => $id,
            'workspace_id' => $this->ws->id, 'name' => $name, 'slug' => Str::slug($name), 'created_at' => now(), 'updated_at' => now()]));
        $this->scored = function (string $topic, ?string $reason) {
            $conversation = strtoupper((string) Str::ulid());
            DB::table('ai_conversation_scores')->insert(['id' => strtoupper((string) Str::ulid()), 'workspace_id' => $this->ws->id, 'conversation_id' => $conversation,
                'latest' => true, 'score' => 3, 'resolution' => $reason === null ? 'ai' : 'team', 'sentiment' => 'neutral', 'topic_id' => $topic, 'ai_involved' => true,
                'scored_at' => now()->subDays(3), 'created_at' => now(), 'updated_at' => now()]);
            if ($reason !== null) {
                DB::table('conversation_events')->insert(['workspace_id' => $this->ws->id, 'conversation_id' => $conversation, 'kind' => 'handoff', 'actor' => 'ai',
                    'data' => json_encode(['reason' => $reason]), 'created_at' => now()->subDays(3)]);
            }
        };
    });

    it('encuentra el tema que la IA no sabe resolver y lleva a enseñarle', function () {
        $shipping = ($this->topic)('Envíos a otras ciudades');
        $prices = ($this->topic)('Precios');
        foreach (['needs_person', 'needs_person', 'needs_person', 'needs_person', 'unverified_numbers', 'needs_person', 'asked_for_person', 'upset'] as $reason) {
            ($this->scored)($shipping, $reason);
        }
        for ($i = 0; $i < 10; $i++) {
            ($this->scored)($prices, $i < 3 ? 'needs_person' : null);
        }

        insightsRun($this, ['ai_handoff_topics']);
        $found = insightsOf($this)->where('detector_key', 'ai_handoff_topics');

        expect($found)->toHaveCount(1);
        $i = $found->first();
        expect($i->facts['topic'])->toBe('Envíos a otras ciudades')
            ->and($i->facts['handoffs'])->toBe(6)->and($i->facts['ai_chats'])->toBe(8)
            ->and($i->facts['topic_id'])->toStartWith('act_')
            ->and($i->estimated_impact_ws)->toBeNull()
            ->and($i->recommended_action['label'])->toBe('Enséñale esto')
            ->and($i->recommended_action['to'])->toBe('bandeja/agente?seccion=conocimiento&parte=biblioteca');
    });

    it('no cuenta lo que el cliente pidió ni lo que se le puede enseñar en pocos chats', function () {
        $topic = ($this->topic)('Garantía');
        foreach (['asked_for_person', 'asked_for_person', 'ready_to_buy', 'booked', 'upset', 'needs_person', 'needs_person'] as $reason) {
            ($this->scored)($topic, $reason);
        }

        expect(chatInsight($this, 'ai_handoff_topics'))->toBeNull();
    });
});

describe('#27 enlaces de pago del chat sin pagar', function () {
    beforeEach(function () {
        $this->link = function (array $sell = ['kind' => 'cart']): Message {
            $contact = insightsContact($this);
            $at = now()->subDays(5);

            $message = app(CurrentWorkspace::class)->run($this->ws, fn () => Message::query()->create(['workspace_id' => $this->ws->id, 'contact_id' => $contact,
                'conversation_id' => strtoupper((string) Str::ulid()), 'channel' => 'whatsapp', 'direction' => 'out', 'kind' => 'service', 'source_type' => 'inbox',
                'status' => 'delivered', 'idempotency_key' => Str::random(24), 'payload' => ['type' => 'text', 'text' => 'Tu carrito', 'sell' => $sell]]));
            DB::table('messages')->where('id', $message->id)->update(['created_at' => $at, 'updated_at' => $at]);

            return $message;
        };
    });

    it('cuenta los enlaces que siguen sin pagar y estima con la venta del chat', function () {
        $links = [];
        for ($i = 0; $i < 6; $i++) {
            $links[] = ($this->link)();
        }
        // Uno se pagó por su enlace (venta desde conversaciones), otro compró después por una campaña y otro lo abrió.
        chatSale($this, (string) $links[0]->contact_id, CarbonImmutable::now()->subDays(4), 200000, ['attributed_message_id' => $links[0]->id]);
        chatSale($this, (string) $links[1]->contact_id, CarbonImmutable::now()->subDays(3), 900000, ['attributed_campaign_id' => 'CMP1']);
        DB::table('tracked_links')->insert(['code' => Str::random(8), 'workspace_id' => $this->ws->id, 'message_id' => $links[2]->id, 'url' => 'https://tienda.co/carrito', 'clicks' => 2]);

        $i = chatInsight($this, 'chat_links_unpaid');

        // 4 sin pagar × 20 % × $200.000 (la venta de la campaña no es del chat).
        expect($i)->not->toBeNull()
            ->and($i->facts['links_sent'])->toBe(6)->and($i->facts['unpaid'])->toBe(4)->and($i->facts['opened_unpaid'])->toBe(1)
            ->and((float) $i->facts['avg_chat_sale'])->toBe(200000.0)
            ->and((float) $i->estimated_impact_ws)->toBe(160000.0)
            ->and($i->recommended_action['to'])->toBe('bandeja');
    });

    it('calla con pocos enlaces', function () {
        for ($i = 0; $i < 4; $i++) {
            ($this->link)();
        }

        expect(chatInsight($this, 'chat_links_unpaid'))->toBeNull();
    });
});

describe('#28 chats de anuncios sin respuesta', function () {
    beforeEach(function () {
        $this->adChat = function (CarbonImmutable $at, ?int $replyAfter, ?float $sale = null): void {
            $contact = insightsContact($this);
            $conversation = strtoupper((string) Str::ulid());
            $message = chatMessage($this, $contact, $conversation, 'in', $at);
            DB::table('ad_chat_arrivals')->insert(['workspace_id' => $this->ws->id, 'contact_id' => $contact, 'conversation_id' => $conversation,
                'message_id' => $message, 'channel' => 'whatsapp', 'platform' => 'meta', 'source_type' => 'ad', 'ad_id' => 'AD1', 'has_click_id' => true, 'arrived_at' => $at->utc()]);
            if ($replyAfter !== null) {
                $reply = chatMessage($this, $contact, $conversation, 'out', $at->addSeconds($replyAfter));
                if ($sale !== null) {
                    chatSale($this, $contact, $at->addDay(), $sale, ['attributed_message_id' => $reply]);
                }
            }
        };
    });

    it('avisa de los chats de anuncios sin respuesta en la primera hora y estima con los atendidos a tiempo', function () {
        $recent = $this->now->subDays(2);
        ($this->adChat)($recent, null);
        ($this->adChat)($recent->addHour(), null);
        ($this->adChat)($recent->addHours(2), 7200);
        ($this->adChat)($recent->addHours(3), 600);
        ($this->adChat)($recent->addHours(4), 600);
        $old = $this->now->subDays(40);
        for ($i = 0; $i < 10; $i++) {
            ($this->adChat)($old->addHours($i), 300, $i < 4 ? 100000 : null);
        }

        $i = chatInsight($this, 'ad_chats_unanswered');

        // 3 sin respuesta a tiempo × 40 % × $100.000.
        expect($i)->not->toBeNull()
            ->and($i->facts['ad_chats'])->toBe(5)->and($i->facts['unanswered'])->toBe(2)->and($i->facts['answered_late'])->toBe(1)
            ->and($i->facts['base_chats'])->toBe(10)->and($i->facts['base_buyers'])->toBe(4)
            ->and((float) $i->estimated_impact_ws)->toBe(120000.0)
            ->and($i->severity)->toBe('warning')
            ->and($i->recommended_action['label'])->toBe('Prende la atención automática');
    });

    it('sin base para estimar solo cuenta, y calla si se respondieron a tiempo', function (bool $missed) {
        $recent = $this->now->subDays(2);
        for ($i = 0; $i < 4; $i++) {
            ($this->adChat)($recent->addHours($i), $missed ? null : 300);
        }

        $i = chatInsight($this, 'ad_chats_unanswered');
        if (! $missed) {
            expect($i)->toBeNull();

            return;
        }
        expect($i)->not->toBeNull()->and($i->facts['unanswered'])->toBe(4)->and($i->estimated_impact_ws)->toBeNull();
    })->with(['sin respuesta' => true, 'a tiempo' => false]);
});
