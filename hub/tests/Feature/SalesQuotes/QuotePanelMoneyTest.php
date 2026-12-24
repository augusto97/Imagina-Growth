<?php

use App\Domain\Messaging\Models\Conversation;
use App\Domain\Payments\Models\PaymentAccount;
use App\Domain\Payments\Models\PaymentLink;
use App\Domain\SalesQuotes\QuoteAcceptance;
use App\Domain\SalesQuotes\QuoteDesk;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

require_once __DIR__.'/QuotePanelFixtures.php';

/*
 * Cobrar una cotización desde el panel (0.92.0, docs/diseno/venta-en-el-chat.md §2.4): el anticipo por el chat o con un enlace para copiar, y lo que pagaron
 * por fuera. Ninguna puerta cobra dos veces.
 */

beforeEach(fn () => sqtSetup($this));

it('cobra el anticipo por el chat de esa persona, y repetirlo por una red lenta no lo manda otra vez', function () {
    $chat = paidChat($this, $this->ana);
    $quote = sqtSent($this);
    $body = ['send' => true, 'client_id' => (string) Str::uuid()];
    $done = sqpCall($this, 'POST', $quote->publicId().'/charge', $body)->assertCreated();
    expect($done->json('link.amount'))->toBe('600000.00')->and($done->json('link.kind'))->toBe('deposit')->and($done->json('quote.money.link.id'))->toBe($done->json('link.id'))
        ->and($this->mailer->dispatched)->toHaveCount(1)->and(json_encode($this->mailer->dispatched[0], JSON_UNESCAPED_UNICODE))->toContain('600.000');

    $again = sqpCall($this, 'POST', $quote->publicId().'/charge', $body)->assertOk();
    expect($again->json('link.id'))->toBe($done->json('link.id'))->and($this->mailer->dispatched)->toHaveCount(1)->and(sqpIn($this, fn () => PaymentLink::query()->count()))->toBe(1);
    // Desde el chat que se está mirando.
    sqpCall($this, 'POST', $quote->publicId().'/charge', ['send' => true, 'chat' => $chat->publicId(), 'client_id' => (string) Str::uuid()])->assertCreated();
    expect(sqpIn($this, fn () => PaymentLink::query()->count()))->toBe(1, 'el mismo cobro, mandado otra vez porque lo pidió');
});

it('sin chat, el enlace queda para copiarlo; si no se puede cobrar, dice por qué', function () {
    $quote = sqtSent($this);
    $link = sqpCall($this, 'POST', $quote->publicId().'/charge')->assertCreated()->json('link');
    expect($link['url'])->toContain('http')->and($this->mailer->dispatched)->toBe([]);
    expect(sqpCall($this, 'POST', $quote->publicId().'/charge', ['send' => true, 'client_id' => (string) Str::uuid()])->assertCreated()->json())
        ->toMatchArray(['message' => 'Esa persona no tiene un chat por dónde mandárselo. Copia el enlace y mándaselo por donde hablen.'])->toHaveKey('link.id', $link['id']);

    sqpIn($this, fn () => PaymentAccount::query()->update(['currency' => 'USD']));
    expect(sqpCall($this, 'POST', $quote->publicId().'/charge')->assertUnprocessable()->json('reason'))->toBe('currency');
    $draft = sqtDraft($this);
    expect(sqpCall($this, 'POST', $draft->publicId().'/charge')->assertUnprocessable()->json('reason'))->toBe('draft');
});

it('anota lo que pagaron en efectivo o por transferencia, una sola vez, y al pagar el anticipo queda aceptada', function () {
    $quote = sqtSent($this);
    $body = ['amount' => 600000, 'method' => 'transfer', 'note' => 'Bancolombia 123', 'client_id' => (string) Str::uuid()];
    $done = sqpCall($this, 'POST', $quote->publicId().'/payments', $body)->assertCreated();
    expect($done->json('quote.state'))->toBe('accepted')->and($done->json('quote.money'))->toMatchArray(['paid' => '600000.00', 'left' => '600000.00', 'kind' => 'payment']);
    sqpCall($this, 'POST', $quote->publicId().'/payments', $body)->assertOk();
    expect(sqpIn($this, fn () => PaymentLink::query()->count()))->toBe(1);

    // Más de lo que falta no se anota, y lo que falta sí.
    sqpCall($this, 'POST', $quote->publicId().'/payments', ['amount' => 700000, 'method' => 'cash', 'client_id' => (string) Str::uuid()])->assertUnprocessable()->assertJsonValidationErrors('amount');
    expect(sqpCall($this, 'POST', $quote->publicId().'/payments', ['amount' => 600000, 'method' => 'cash', 'client_id' => (string) Str::uuid()])->assertCreated()->json('quote.money.kind'))->toBeNull();
});

it('en el detalle se ve cada pago, con qué lo hizo, y el que se anotó mal se deshace', function () {
    $quote = sqtSent($this);
    expect(sqpCall($this, 'GET', $quote->publicId())->assertOk()->json('quote.payments'))->toBe([]);
    foreach ([['amount' => 600000, 'method' => 'transfer', 'note' => 'Comprobante 123'], ['amount' => 100000, 'method' => 'cash']] as $body) {
        sqpCall($this, 'POST', $quote->publicId().'/payments', $body + ['client_id' => (string) Str::uuid()])->assertCreated();
    }
    $payments = sqpCall($this, 'GET', $quote->publicId())->assertOk()->json('quote.payments');
    expect(array_column($payments, 'paid_amount'))->toBe(['100000.00', '600000.00'])
        ->and($payments[1])->toMatchArray(['payment_method' => 'transferencia', 'note' => 'Comprobante 123', 'can_undo' => true, 'status' => 'paid']);

    sqpCall($this, 'POST', '/payments/links/'.$payments[0]['id'].'/undo')->assertOk();
    $now = sqpCall($this, 'GET', $quote->publicId())->assertOk()->json('quote');
    expect(array_column($now['payments'], 'id'))->toBe([$payments[1]['id']])->and($now['money'])->toMatchArray(['paid' => '600000.00', 'left' => '600000.00']);
});

it('quien atiende cobra las suyas, y no manda nada por el chat que lleva otra persona', function () {
    $quote = sqtSent($this);
    $agent = sqpAgent($this);
    foreach (['charge' => [], 'payments' => ['amount' => 1000, 'method' => 'cash', 'client_id' => (string) Str::uuid()]] as $path => $body) {
        sqpCall($this, 'POST', $quote->publicId().'/'.$path, $body, $agent)->assertNotFound();
    }
    sqpIn($this, fn () => $quote->forceFill(['owner_id' => $agent->id])->save());
    $chat = paidChat($this, $this->ana);
    sqpAssign($this, $chat, $this->owner);
    expect(sqpCall($this, 'POST', $quote->publicId().'/charge', ['send' => true, 'client_id' => (string) Str::uuid()], $agent)->assertCreated()->json())->toHaveKeys(['message', 'link.url'])
        ->and($this->mailer->dispatched)->toBe([]);
    sqpCall($this, 'POST', $quote->publicId().'/charge', ['send' => true, 'chat' => $chat->publicId(), 'client_id' => (string) Str::uuid()], $agent)->assertNotFound();
});

it('en el detalle del chat van las suyas, en una sola consulta si no tiene ninguna', function () {
    $chat = paidChat($this, $this->ana);
    $open = fn ($as = null) => sqpCall($this, 'GET', '/inbox/conversations/'.$chat->publicId(), as: $as)->assertOk();
    $count = function () use ($open): int {
        DB::flushQueryLog();
        DB::enableQueryLog();
        $open();
        $n = count(array_filter(DB::getQueryLog(), fn (array $q): bool => str_contains($q['query'], 'sales_quotes')));
        DB::disableQueryLog();

        return $n;
    };
    $open();
    expect($count())->toBe(1)->and($open()->json('quotes'))->toBe([]);

    sqtDraft($this, ['title' => 'Borrador']);
    $sent = sqtSent($this, ['title' => 'Cocina']);
    $yes = sqtSent($this, ['title' => 'Patio']);
    sqtDo($this, fn (QuoteDesk $d) => $d->accept($yes, QuoteAcceptance::staff($this->owner->id)));
    expect(array_column($open()->json('quotes'), 'title'))->toBe(['Cocina', 'Borrador', 'Patio'])->and($open()->json('quotes.0.id'))->toBe($sent->publicId())
        ->and($open()->json('quotes.2.money.next'))->toBe('600000.00');
    // Quien solo ve a sus personas, y tiene el chat, las ve también.
    $agent = sqpAgent($this);
    sqpIn($this, fn () => Conversation::query()->whereKey($chat->id)->update(['assignee_id' => $agent->id]));
    expect($open($agent)->json('quotes'))->toHaveCount(3);

    // Al lado del chat salen todas, también las que ya no se mueven: con la respuesta del perfil, sin otra petición.
    sqtDo($this, fn (QuoteDesk $d) => $d->cancel($sent, $this->owner->id));
    $side = sqpCall($this, 'GET', '/inbox/conversations/'.$chat->publicId().'/panel')->assertOk()->json('sales_quotes');
    expect(array_column($side, 'title'))->toBe(['Patio', 'Cocina', 'Borrador'])->and(array_column($open()->json('quotes'), 'title'))->toBe(['Borrador', 'Patio']);
});
