<?php

use App\Domain\Flows\Models\FlowSuggestion;
use App\Domain\Flows\Suggestions\Rules\CouponFirst;
use App\Domain\Flows\Suggestions\Rules\IdleLast;
use App\Domain\Flows\Suggestions\Rules\LateStart;
use App\Domain\Flows\Suggestions\Rules\MissingChannel;
use App\Domain\Flows\Suggestions\Rules\NoOpens;
use App\Domain\Flows\Suggestions\Rules\SingleTry;
use App\Domain\Flows\Suggestions\Rules\UnseenReplies;
use App\Domain\Flows\Suggestions\SuggestionText;
use App\Domain\Templates\Models\Template;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Feature\Flows\Support\SuggestionFixtures;

uses(SuggestionFixtures::class);

/*
 * Cada regla de mejora (0.89.0, docs/diseno/se-mantiene-solo.md §4): cuándo aplica, qué cambia y que lo que propone se publica sin errores y
 * deja igual lo demás. `published` la aplica de verdad.
 */
beforeEach(fn () => $this->suggestionWorld());

const HOUR = ['value' => 1, 'unit' => 'hours'];

/** Una pregunta cualquiera: si tiene una cotización abierta. */
const ASKS = ['mode' => 'segment', 'definition' => ['op' => 'and', 'conditions' => [['type' => 'lead', 'field' => 'has_open_lead', 'operator' => 'is_true']]]];

/** @return array<string, mixed> */
function waitFor(int $value, string $unit): array
{
    return ['mode' => 'duration', 'duration' => ['value' => $value, 'unit' => $unit]];
}

describe('falta el canal que leen', function () {
    it('pone el WhatsApp antes del correo, y el correo queda para quien no lo acepta', function () {
        $flow = $this->libraryFlow('abandoned_cart', whatsapp: false);
        $this->people($flow, 12, ['em1' => 'opened'], ['whatsapp' => true]);
        $this->people($flow, 8, ['em1' => 'opened']);

        $proposal = $this->propose(new MissingChannel, $flow);
        $graph = $this->published($proposal);

        expect($proposal->facts)->toMatchArray(['entered' => 20, 'people' => 12, 'first' => true])
            ->and($proposal->whatsapp)->toBe(['CO' => 12])
            ->and($proposal->edit->marks())->toBe(['added' => ['wa1'], 'changed' => [], 'removed' => []])
            // Dos momentos, como antes: nadie recibe un mensaje de más.
            ->and($this->messagesOf($graph))->toBe([['em1' => 'abandoned_cart_1', 'wa1' => 'wa_abandoned_cart_1'], ['em2' => 'abandoned_cart_2']])
            ->and($graph->next('wa1', 'failed'))->toBe('em1')
            ->and($graph->next('wa1'))->toBe($graph->next('em1'));
    });

    it('si reparte por canal, suma WhatsApp de primero: también llega a quien no tiene correo', function () {
        $flow = $this->libraryFlow('winback', whatsapp: false);
        $this->people($flow, 25, ['em1' => ''], ['whatsapp' => true]);

        $proposal = $this->propose(new MissingChannel, $flow);
        $graph = $this->published($proposal);
        $split = $graph->nodesOfType('channel_split')[0];

        // El primer correo no tiene un WhatsApp que diga lo mismo; el del descuento, sí.
        expect($split['config']['channels'])->toBe(['whatsapp', 'email'])
            ->and($proposal->facts['first'])->toBeFalse()
            ->and($this->messagesOf($graph))->toEqual([['em1' => 'winback_1'], ['em2' => 'winback_2', 'wa1' => 'wa_winback_coupon']])
            ->and($graph->node($graph->next($split['id'], 'whatsapp'))['type'])->toBe('send_whatsapp')
            ->and($graph->next($graph->next($split['id'], 'whatsapp'), 'failed'))->toBe($graph->next($split['id'], 'email'));
    });

    it('un correo propio del negocio lleva el WhatsApp que corresponde a cómo empieza', function () {
        $own = $this->in(fn () => Template::query()->create(['workspace_id' => $this->ws->id, 'channel' => 'email', 'name' => 'Mi carrito', 'status' => 'ready', 'subject' => 'Tu compra', 'body_html' => '<p>Vuelve cuando quieras.</p>']));
        $flow = $this->handmade('cart.abandoned', ['w1' => ['wait', waitFor(1, 'hours')], 'em1' => ['send_email', ['template_id' => $own->publicId()]]]);
        $this->people($flow, 20, ['em1' => ''], ['whatsapp' => true]);

        expect($this->messagesOf($this->published($this->propose(new MissingChannel, $flow))))->toBe([['em1' => 'Mi carrito', 'wa1' => 'wa_abandoned_cart_1']]);
    });

    it('no propone nada si no hay con qué estar seguros', function (Closure $case) {
        [$flow, $number] = $case->call($this) + [1 => 'meta_cloud'];
        $this->whatsappNumber($number);

        expect($this->propose(new MissingChannel, $flow))->toBeNull();
    })->with([
        'menos de 4 de cada 10 lo aceptan' => [function () {
            $flow = $this->libraryFlow('abandoned_cart', whatsapp: false);
            $this->people($flow, 7, [], ['whatsapp' => true]);
            $this->people($flow, 13);

            return [$flow];
        }],
        'entraron menos de 20 personas' => [function () {
            $flow = $this->libraryFlow('abandoned_cart', whatsapp: false);
            $this->people($flow, 19, [], ['whatsapp' => true]);

            return [$flow];
        }],
        'ya escribe por WhatsApp' => [function () {
            $flow = $this->libraryFlow('abandoned_cart');
            $this->people($flow, 30, [], ['whatsapp' => true]);

            return [$flow];
        }],
        'el número no manda marketing' => [function () {
            $flow = $this->libraryFlow('abandoned_cart', whatsapp: false);
            $this->people($flow, 30, [], ['whatsapp' => true]);

            return [$flow, 'imagina_whats'];
        }],
        'no hay un número conectado' => [function () {
            $flow = $this->libraryFlow('abandoned_cart', whatsapp: false);
            $this->people($flow, 30, [], ['whatsapp' => true]);

            return [$flow, null];
        }],
        'el correo avisa de un pedido' => [function () {
            $this->libraryTemplate('post_purchase');
            $flow = $this->handmade('order.paid', ['em1' => ['send_email', ['template_key' => 'post_purchase', 'kind' => 'transactional', 'reclassify_reason' => 'Es la confirmación de su compra']]]);
            $this->people($flow, 30, [], ['whatsapp' => true]);

            return [$flow];
        }],
        'su correo propio trae un descuento y ese WhatsApp no' => [function () {
            $own = $this->in(fn () => Template::query()->create(['workspace_id' => $this->ws->id, 'channel' => 'email', 'name' => 'Mi cupón', 'status' => 'ready', 'subject' => 'Tu 10 %', 'body_html' => '<p>Usa {{ cupon.codigo }}</p>']));
            $flow = $this->handmade('cart.abandoned', ['cpn' => ['coupon', ['kind' => 'percent', 'amount' => 10, 'expires_in_days' => 3]], 'em1' => ['send_email', ['template_id' => $own->publicId()]]]);
            $this->people($flow, 30, [], ['whatsapp' => true]);

            return [$flow];
        }],
    ]);
});

describe('llega tarde', function () {
    it('deja una sola espera de una hora antes del primer mensaje', function () {
        $flow = $this->libraryFlow('abandoned_cart', whatsapp: false);
        $this->people($flow, 25, ['em1' => 'opened']);

        $proposal = $this->propose(new LateStart, $flow);
        $graph = $this->published($proposal);

        expect($proposal->facts)->toMatchArray(['seconds' => 4 * 3600, 'entered' => 25])
            ->and($graph->node('w1')['config']['duration'])->toBe(HOUR)
            ->and($graph->next('w1'))->toBe('em1')
            ->and($proposal->edit->marks())->toBe(['added' => [], 'changed' => ['w1'], 'removed' => ['w2']])
            ->and($this->messagesOf($graph))->toBe([['em1' => 'abandoned_cart_1'], ['em2' => 'abandoned_cart_2']]);
    });

    it('se queda con la espera que mira si la persona compró', function () {
        $this->libraryTemplate('abandoned_checkout');
        $flow = $this->handmade('checkout.started', [
            'w1' => ['wait', waitFor(5, 'hours')], 'we' => ['wait_event', ['event' => 'order.created', 'timeout' => ['value' => 30, 'unit' => 'minutes'], 'filters' => []]], 'em1' => ['send_email', ['template_key' => 'abandoned_checkout']], 'done' => ['exit'],
        ], [['trigger', 'w1'], ['w1', 'we'], ['we', 'done', 'event'], ['we', 'em1', 'timeout']]);
        $this->people($flow, 25);

        $graph = $this->published($this->propose(new LateStart, $flow));

        expect($graph->node('w1'))->toBeNull()
            ->and($graph->node('we')['config'])->toMatchArray(['event' => 'order.created', 'timeout' => HOUR])
            ->and($this->links($graph))->toBe(['trigger → we', 'we:event → done', 'we:timeout → em1']);
    });

    it('no toca lo que el negocio pensó así', function (string $event, array $steps, ?array $edges = null) {
        $message = $event === 'cart.abandoned' ? 'abandoned_cart_1' : 'post_purchase';
        $this->libraryTemplate($message);
        $flow = $this->handmade($event, $steps + ['em1' => ['send_email', ['template_key' => $message]]], $edges);
        $this->people($flow, 25);

        expect($this->propose(new LateStart, $flow))->toBeNull();
    })->with([
        'sale a las 3 horas' => ['cart.abandoned', ['w1' => ['wait', waitFor(3, 'hours')]]],
        'espera a una hora fija' => ['cart.abandoned', ['w1' => ['wait', waitFor(1, 'days')], 'w2' => ['wait', ['mode' => 'until_time', 'hour' => 9]]]],
        'pregunta algo antes' => ['cart.abandoned', ['w1' => ['wait', waitFor(1, 'days')], 'c1' => ['condition', ASKS]], [['trigger', 'w1'], ['w1', 'c1'], ['c1', 'em1', 'yes']]],
        'es una compra, no un carrito' => ['order.paid', ['w1' => ['wait', waitFor(1, 'days')]]],
    ]);
});

describe('un solo intento', function () {
    it('un carrito con un solo correo recibe otro al día siguiente, con otras palabras y sin descuento', function () {
        $this->libraryTemplate('abandoned_cart_1');
        $flow = $this->handmade('cart.abandoned', ['w1' => ['wait', waitFor(1, 'hours')], 'em1' => ['send_email', ['template_key' => 'abandoned_cart_1', 'kind' => 'marketing']], 't1' => ['tag', ['add' => ['Carrito']]]]);
        $this->people($flow, 22, ['em1' => 'opened']);
        $this->people($flow, 5, ['em1' => 'clicked'], ['won' => true]);

        $proposal = $this->propose(new SingleTry, $flow);
        $graph = $this->published($proposal);
        $second = $this->in(fn () => Template::findByPublicId($graph->node('em2')['config']['template_id']));

        expect($proposal->facts)->toMatchArray(['kind' => 'cart', 'people' => 27, 'missed' => 22, 'channel' => 'email'])
            ->and($proposal->whatsapp)->toBeNull()
            ->and($this->links($graph))->toBe(['em1 → t1', 't1 → w2', 'trigger → w1', 'w1 → em1', 'w2 → em2'])
            ->and($graph->node('w2')['config']['duration'])->toBe(['value' => 1, 'unit' => 'days'])
            ->and($second->subject)->toContain('sigue guardado')->and($second->library_key)->toBeNull()
            ->and($second->body_html)->toContain('escríbenos y te ayudamos')->toContain('Volver a mi carrito')->not->toContain('cupon');
    });

    it('una compra sin terminar por WhatsApp: si la persona escribe, no recibe el segundo', function () {
        $this->noEmail();
        $flow = $this->libraryFlow('abandoned_checkout', email: false);
        $this->people($flow, 30, ['wa1' => '']);

        $proposal = $this->propose(new SingleTry, $flow);
        $graph = $this->published($proposal);
        $wait = $graph->nodesOfType('wait_event')[1];

        expect($proposal->whatsapp)->toBe(['CO' => 30])->and($proposal->facts['channel'])->toBe('whatsapp')
            ->and($this->messagesOf($graph))->toBe([['wa1' => 'wa_abandoned_checkout'], ['wa2' => 'wa_abandoned_cart_1']])
            ->and($wait['config'])->toMatchArray(['event' => 'whatsapp.inbound', 'timeout' => ['value' => 1, 'unit' => 'days']])
            ->and($graph->node($graph->next($wait['id'], 'event'))['type'])->toBe('exit')
            ->and($graph->next($wait['id'], 'timeout'))->toBe('wa2');
    });

    it('un pago pendiente avisa que el pedido se va a cancelar, con la misma clase de mensaje', function () {
        $this->libraryTemplate('payment_pending_1');
        $flow = $this->handmade('order.payment_pending', ['em1' => ['send_email', ['template_key' => 'payment_pending_1', 'kind' => 'utility', 'reclassify_reason' => 'Recuerda un pago que la persona dejó pendiente']]]);
        $this->people($flow, 20, ['em1' => '']);

        $graph = $this->published($this->propose(new SingleTry, $flow));

        expect($this->messagesOf($graph))->toBe([['em1' => 'payment_pending_1'], ['em2' => 'payment_pending_2']])
            ->and($graph->node('em2')['config'])->toMatchArray(['kind' => 'utility', 'reclassify_reason' => 'Recuerda un pago que la persona dejó pendiente']);
    });

    it('una cotización insiste mientras siga abierta y nadie haya respondido', function () {
        $this->libraryTemplate('quote_followup_1');
        $flow = $this->handmade('quote.sent', ['w1' => ['wait', waitFor(2, 'days')], 'em1' => ['send_email', ['template_key' => 'quote_followup_1']]], more: ['goal' => ['event' => 'lead.won', 'window' => ['value' => 30, 'unit' => 'days']]]);
        $this->people($flow, 20, ['em1' => '']);

        $graph = $this->published($this->propose(new SingleTry, $flow));

        expect($this->messagesOf($graph)[1])->toBe(['em2' => 'quote_followup_2'])
            ->and($graph->nodesOfType('wait_event')[0]['config']['event'])->toBe('whatsapp.inbound')
            ->and($graph->nodesOfType('condition')[0]['config'])->toEqual(ASKS)
            ->and($graph->next($graph->nodesOfType('condition')[0]['id'], 'yes'))->toBe('em2');
    });

    it('«no compraron» no incluye a quien pidió contraentrega ni a quien compró en otra vuelta', function () {
        $this->libraryTemplate('abandoned_cart_1');
        $flow = $this->handmade('cart.abandoned', ['em1' => ['send_email', ['template_key' => 'abandoned_cart_1']]]);
        $this->people($flow, 21, ['em1' => '']);
        $cod = $this->people($flow, 9, ['em1' => '']);
        $this->ordered(array_slice($cod, 0, 8), ago: 9);
        $this->ordered([$cod[8]], ago: 9, status: 'cancelled');
        // Cuatro que no compraron la primera vez y sí la segunda.
        $again = $this->people($flow, 4, ['em1' => '']);
        foreach ($this->people($flow, 4, ['em1' => ''], ['won' => true, 'ago' => 3]) as $i => $same) {
            DB::table('flow_runs')->where('contact_id', $same)->update(['contact_id' => $again[$i]]);
            DB::table('messages')->where('contact_id', $same)->update(['contact_id' => $again[$i]]);
        }

        expect($this->propose(new SingleTry, $flow)?->facts)->toMatchArray(['people' => 34, 'missed' => 22]);
    });

    it('dice que no compraron solo si se sabe', function (?string $goal, string $why) {
        $this->libraryTemplate('abandoned_cart_1');
        $flow = $this->handmade('cart.abandoned', ['em1' => ['send_email', ['template_key' => 'abandoned_cart_1']]], more: ['goal' => $goal === null ? null : ['event' => $goal]]);
        $this->people($flow, 30, ['em1' => '']);

        $facts = $this->propose(new SingleTry, $flow)?->facts;

        expect(SuggestionText::why((new FlowSuggestion)->forceFill(['rule' => 'single_try', 'facts' => $facts])))->toBe('En los últimos 30 días, 30 personas recibieron '.$why);
    })->with([
        'la meta es comprar' => ['order.paid', 'el único mensaje y 30 no compraron.'],
        'sin meta, por sus pedidos' => [null, 'el único mensaje y 30 no compraron.'],
        'la meta es que respondan' => ['message.replied', 'un mensaje y nada más.'],
    ]);

    it('no propone el segundo si ya hay más, si algo decide después o si casi todos compran', function (Closure $case) {
        expect($this->propose(new SingleTry, $case->call($this)))->toBeNull();
    })->with([
        'ya manda dos' => [function () {
            $flow = $this->libraryFlow('abandoned_cart');
            $this->people($flow, 30, ['wa1' => '']);

            return $flow;
        }],
        'después espera algo' => [function () {
            $this->libraryTemplate('abandoned_cart_1');
            $flow = $this->handmade('cart.abandoned', ['em1' => ['send_email', ['template_key' => 'abandoned_cart_1']], 'w1' => ['wait', waitFor(1, 'days')], 't1' => ['tag', ['add' => ['Frío']]]]);
            $this->people($flow, 30, ['em1' => '']);

            return $flow;
        }],
        'compraron casi todos' => [function () {
            $this->libraryTemplate('abandoned_cart_1');
            $flow = $this->handmade('cart.abandoned', ['em1' => ['send_email', ['template_key' => 'abandoned_cart_1']]]);
            $this->people($flow, 19, ['em1' => '']);
            $this->people($flow, 30, ['em1' => ''], ['won' => true]);

            return $flow;
        }],
        'es una bienvenida' => [function () {
            $this->libraryTemplate('post_purchase');
            $flow = $this->handmade('order.paid', ['em1' => ['send_email', ['template_key' => 'post_purchase']]]);
            $this->people($flow, 30, ['em1' => '']);

            return $flow;
        }],
        'dos textos distintos según el caso' => [function () {
            $this->libraryTemplate('abandoned_cart_1');
            $this->libraryTemplate('abandoned_cart_2');
            $flow = $this->handmade('cart.abandoned', ['c1' => ['condition', ASKS], 'em1' => ['send_email', ['template_key' => 'abandoned_cart_1']], 'em2' => ['send_email', ['template_key' => 'abandoned_cart_1']]],
                [['trigger', 'c1'], ['c1', 'em1', 'yes'], ['c1', 'em2', 'no']]);
            $this->people($flow, 30, ['em1' => '']);

            return $flow;
        }],
    ]);
});

describe('responden y nadie se entera', function () {
    it('avisa a los dueños cuando alguien responde, y esa persona no recibe lo que seguía', function () {
        $flow = $this->libraryFlow('abandoned_cart');
        $this->people($flow, 5, ['wa1' => 'replied']);

        $proposal = $this->propose(new UnseenReplies, $flow);
        $graph = $this->published($proposal);
        $team = $graph->nodesOfType('notify_team')[0];
        $reply = fn (array $timeout): array => ['event' => 'message.replied', 'timeout' => $timeout, 'filters' => [['prop' => 'flow_id', 'operator' => 'eq', 'value' => $flow->publicId()]]];

        expect($proposal->facts)->toMatchArray(['people' => 5, 'email' => true])
            ->and($graph->node('w2'))->toMatchArray(['type' => 'wait_event', 'config' => $reply(['value' => 3, 'unit' => 'hours'])])
            ->and($graph->next('w2', 'timeout'))->toBe('em1')
            ->and($graph->next('w2', 'event'))->toBe($team['id'])
            ->and($team['config'])->toMatchArray(['channel' => 'email', 'to_owners' => true])
            // La espera de después de un correo se queda como estaba.
            ->and($graph->node('w3')['type'])->toBe('wait')
            ->and($this->messagesOf($graph))->toBe([['wa1' => 'wa_abandoned_cart_1'], ['em1' => 'abandoned_cart_1'], ['wa2' => 'wa_abandoned_cart_coupon', 'em2' => 'abandoned_cart_2']]);
        // Después del último WhatsApp espera tres días por si responden.
        $last = $graph->node($graph->next('wa2'));
        expect($last['config'])->toEqual($reply(['value' => 3, 'unit' => 'days']))->and($graph->next($last['id'], 'event'))->toBe($team['id']);
    });

    it('sin correo conectado, el chat le queda a alguien del equipo', function () {
        $this->noEmail();
        $flow = $this->libraryFlow('abandoned_checkout', email: false);
        $this->people($flow, 6, ['wa1' => 'replied']);

        $graph = $this->published($this->propose(new UnseenReplies, $flow));

        expect($graph->nodesOfType('notify_team'))->toBe([])->and($graph->nodesOfType('assign_agent')[0]['config'])->toMatchArray(['mode' => 'auto']);
    });

    it('si ya terminaba cuando respondían, el aviso queda antes de terminar', function () {
        $flow = $this->libraryFlow('enrollment_followup');
        $first = $this->in(fn () => $flow->currentVersion()->parsed()->nodesOfType('send_whatsapp')[0]['id']);
        $this->people($flow, 5, [$first => 'replied']);

        $graph = $this->published($this->propose(new UnseenReplies, $flow));
        $team = $graph->nodesOfType('notify_team')[0]['id'];

        foreach ($graph->nodesOfType('wait_event') as $wait) {
            expect($graph->next($wait['id'], 'event'))->toBe($team);
        }
        expect($graph->node($graph->next($team))['type'])->toBe('exit');
    });

    it('no cuenta a quien alguien contestó, a quien se dio de baja ni a quien acaba de responder', function (Closure $case) {
        $flow = $this->libraryFlow('abandoned_cart');
        $case->call($this, $flow);

        expect($this->propose(new UnseenReplies, $flow))->toBeNull();
    })->with([
        'el equipo contestó' => [function ($flow) {
            foreach ($this->people($flow, 9, ['wa1' => 'replied']) as $contact) {
                $replied = DB::table('messages')->where('contact_id', $contact)->value('replied_at');
                DB::table('messages')->insert(['id' => strtoupper((string) Str::ulid()), 'workspace_id' => $this->ws->id, 'contact_id' => $contact, 'channel' => 'whatsapp', 'direction' => 'out', 'kind' => 'service', 'source_type' => 'inbox',
                    'idempotency_key' => (string) Str::uuid7(), 'status' => 'read', 'created_at' => CarbonImmutable::parse($replied)->addHours(3), 'updated_at' => now()]);
            }
        }],
        'pidieron la baja' => [function ($flow) {
            $people = $this->people($flow, 9, ['wa1' => 'replied'], ['whatsapp' => true]);
            foreach ($people as $contact) {
                DB::table('contact_consents')->where('contact_id', $contact)->update(['status' => 'revoked', 'revoked_at' => DB::table('messages')->where('contact_id', $contact)->value('replied_at')]);
            }
        }],
        'respondieron hoy' => [function ($flow) {
            $this->people($flow, 9, ['wa1' => 'replied'], ['ago' => 0]);
        }],
        'fueron cuatro' => [function ($flow) {
            $this->people($flow, 4, ['wa1' => 'replied']);
        }],
    ]);

    it('no propone nada si ya hay un paso que avisa', function () {
        $flow = $this->libraryFlow('quote_followup');
        $first = $this->in(fn () => $flow->currentVersion()->parsed()->nodesOfType('send_whatsapp')[0]['id']);
        $this->people($flow, 9, [$first => 'replied']);

        expect($this->propose(new UnseenReplies, $flow))->toBeNull();
    });
});

describe('regala el descuento', function () {
    it('si el último ya lo da, el primero recuerda sin descuento y el cupón sale justo antes del último', function () {
        $this->libraryTemplate('abandoned_cart_2');
        $flow = $this->handmade('cart.abandoned', [
            'w1' => ['wait', waitFor(1, 'hours')], 'cpn' => ['coupon', ['kind' => 'percent', 'amount' => 10, 'expires_in_days' => 3]], 'em1' => ['send_email', ['template_key' => 'abandoned_cart_2']], 'w2' => ['wait', waitFor(1, 'days')], 'em2' => ['send_email', ['template_key' => 'abandoned_cart_2']],
        ]);
        $this->people($flow, 25, ['em1' => '']);

        $proposal = $this->propose(new CouponFirst, $flow);
        $graph = $this->published($proposal);

        expect($this->links($graph))->toBe(['cpn → em2', 'em1 → w2', 'trigger → w1', 'w1 → em1', 'w2 → cpn'])
            ->and($this->messagesOf($graph))->toBe([['em1' => 'abandoned_cart_1'], ['em2' => 'abandoned_cart_2']])
            ->and($graph->node('cpn')['config'])->toMatchArray(['kind' => 'percent', 'amount' => 10, 'expires_in_days' => 3])
            ->and($proposal->facts)->toMatchArray(['people' => 25, 'discount' => '10%']);
    });

    it('si el último no lo da, los dos textos del negocio cambian de lugar', function () {
        $this->libraryTemplate('abandoned_cart_1');
        $this->libraryTemplate('abandoned_cart_2');
        $flow = $this->handmade('cart.abandoned', [
            'cpn' => ['coupon', ['kind' => 'percent', 'amount' => 15, 'expires_in_days' => 3]], 'em1' => ['send_email', ['template_key' => 'abandoned_cart_2', 'kind' => 'marketing']], 'w2' => ['wait', waitFor(1, 'days')], 'em2' => ['send_email', ['template_key' => 'abandoned_cart_1', 'kind' => 'marketing']],
        ]);
        $this->people($flow, 25, ['em1' => '']);

        $graph = $this->published($this->propose(new CouponFirst, $flow));

        expect($this->messagesOf($graph))->toBe([['em1' => 'abandoned_cart_1'], ['em2' => 'abandoned_cart_2']])
            ->and($this->links($graph))->toBe(['cpn → em2', 'em1 → w2', 'trigger → em1', 'w2 → cpn']);
    });

    it('no toca una bienvenida, ni un carrito que ya lo guarda para el final', function (Closure $case) {
        expect($this->propose(new CouponFirst, $case->call($this)))->toBeNull();
    })->with([
        'bienvenida' => [function () {
            $flow = $this->libraryFlow('welcome');
            $this->people($flow, 40, ['em' => '']);

            return $flow;
        }],
        'el carrito de la biblioteca' => [function () {
            $flow = $this->libraryFlow('abandoned_cart');
            $this->people($flow, 40, ['wa1' => '']);

            return $flow;
        }],
        'con un solo mensaje' => [function () {
            $this->libraryTemplate('abandoned_cart_2');
            $flow = $this->handmade('cart.abandoned', ['cpn' => ['coupon', ['kind' => 'percent', 'amount' => 15, 'expires_in_days' => 3]], 'em1' => ['send_email', ['template_key' => 'abandoned_cart_2']]]);
            $this->people($flow, 40, ['em1' => '']);

            return $flow;
        }],
    ]);
});

describe('nadie abre', function () {
    it('prueba otro asunto con la mitad y deja el resto igual', function () {
        $flow = $this->libraryFlow('abandoned_cart', whatsapp: false);
        $this->people($flow, 90, ['em1' => '', 'em2' => 'opened'], ['ago' => 20]);
        $this->people($flow, 10, ['em1' => 'opened', 'em2' => 'opened'], ['ago' => 20]);

        $proposal = $this->propose(new NoOpens, $flow);
        $proposal = $proposal->with(templates: [['subject' => 'Se te quedó algo'] + $proposal->templates[0]]);
        $graph = $this->published($proposal);
        $split = $graph->nodesOfType('ab_split')[0];
        $copy = $this->in(fn () => Template::findByPublicId($graph->node($proposal->facts['b'])['config']['template_id']));

        expect($proposal->facts)->toMatchArray(['sent' => 100, 'opened' => 10, 'a' => 'em1'])
            ->and($split['config']['variants'])->toEqual([['key' => 'a', 'weight' => 50], ['key' => 'b', 'weight' => 50]])
            ->and($graph->next($split['id'], 'a'))->toBe('em1')->and($graph->next($split['id'], 'b'))->toBe($proposal->facts['b'])
            ->and($graph->next($proposal->facts['b']))->toBe($graph->next('em1'))
            ->and($copy->subject)->toBe('Se te quedó algo')->and($copy->library_key)->toBeNull()
            ->and($copy->body_html)->toBe($this->in(fn () => Template::query()->where('library_key', 'abandoned_cart_1')->value('body_html')));
    });

    it('no lo dice si lo abren, si son pocos envíos o si su correo no avisa cuándo lo abren', function (int $none, int $opened, bool $tracks) {
        $flow = $this->libraryFlow('abandoned_cart', whatsapp: false);
        $this->people($flow, $none, ['em1' => ''], ['ago' => 20]);
        $this->people($flow, $opened, ['em1' => 'opened'], ['ago' => 20]);
        if (! $tracks) {
            DB::table('messages')->update(['opened_at' => null]);
        }

        expect($this->propose(new NoOpens, $flow))->toBeNull();
    })->with(['lo abren 15 de cada 100' => [85, 15, true], '99 envíos' => [90, 9, true], 'no hay ninguna apertura' => [120, 5, false]]);
});

describe('mensaje que sobra', function () {
    it('quita el último que no logró nada, con la espera y el cupón que eran suyos', function () {
        $flow = $this->libraryFlow('abandoned_cart');
        $this->people($flow, 60, ['wa1' => 'clicked', 'em1' => 'opened', 'wa2' => ''], ['ago' => 20]);
        $this->people($flow, 45, ['em2' => 'opened'], ['ago' => 20]);

        $proposal = $this->propose(new IdleLast, $flow);
        $graph = $this->published($proposal);

        expect($proposal->facts)->toMatchArray(['sent' => 105, 'before' => 3, 'after' => 2, 'event' => 'order.paid'])
            ->and($proposal->edit->marks()['removed'])->toEqualCanonicalizing(['wa2', 'em2', 'cpn', 'w3'])
            ->and($this->messagesOf($graph))->toBe([['wa1' => 'wa_abandoned_cart_1'], ['em1' => 'abandoned_cart_1']]);
    });

    it('no lo quita si alguien hizo un pedido después, aunque lo pague al recibirlo', function () {
        $flow = $this->libraryFlow('abandoned_cart');
        $people = $this->people($flow, 150, ['wa1' => '', 'em1' => '', 'wa2' => ''], ['ago' => 20]);
        // Antes del último mensaje, mucho después o cancelado: no fue por él.
        $this->ordered([$people[0]], ago: 19);
        $this->ordered([$people[1]], ago: 2);
        $this->ordered([$people[2]], ago: 17, status: 'cancelled');
        expect($this->propose(new IdleLast, $flow))->not->toBeNull();

        $this->ordered([$people[3]], ago: 17);

        expect($this->propose(new IdleLast, $flow))->toBeNull();
    });

    it('no lo quita si alguien compró, hizo clic o respondió después, si son pocos o si no hay una meta', function (string $did, int $n, bool $won, bool $goal) {
        $flow = $this->libraryFlow('abandoned_cart', more: $goal ? [] : ['goal' => null]);
        $this->people($flow, $n, ['wa1' => '', 'em1' => '', 'wa2' => ''], ['ago' => 20]);
        $this->people($flow, 1, ['wa1' => '', 'em1' => '', 'wa2' => $did], ['ago' => 20, 'won' => $won]);

        expect($this->propose(new IdleLast, $flow))->toBeNull();
    })->with(['compró una persona' => ['', 150, true, true], 'una hizo clic' => ['clicked', 150, false, true], 'una respondió' => ['replied', 150, false, true], '99 envíos' => ['', 98, false, true], 'sin meta' => ['', 150, false, false]]);
});
