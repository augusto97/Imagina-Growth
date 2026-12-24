<?php

use App\Domain\Payments\Models\PaymentLink;
use App\Domain\SalesQuotes\QuoteAcceptance;
use App\Domain\SalesQuotes\QuoteDesk;
use App\Domain\Services\Leads\Actions\ChangeLeadStage;
use App\Domain\Services\Leads\Models\Lead;
use App\Domain\Services\Leads\Support\Pipelines;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

require_once __DIR__.'/QuotePanelFixtures.php';

/*
 * La cotización donde se vende (0.92.0, docs/diseno/venta-en-el-chat.md §2.4): en Acciones del chat, en «Anotar un pago» del lead y en los resultados, sin
 * contar dos veces la misma.
 */

beforeEach(fn () => sqtSetup($this));

/** Un lead de esa persona, en la etapa que se diga. */
function sqlLeadOf($test, array $more = []): Lead
{
    return sqpIn($test, function () use ($test, $more): Lead {
        $lead = new Lead;
        $lead->forceFill($more + ['workspace_id' => $test->ws->id, 'pipeline_id' => Pipelines::default($test->ws->id)->id, 'contact_id' => $test->ana->id, 'owner_id' => $test->owner->id, 'stage' => 'new',
            'origin' => 'whatsapp', 'source' => ['channel' => 'whatsapp'], 'score' => 10, 'temperature' => 'cold', 'score_reasons' => []])->save();

        return $lead;
    });
}

it('está en Acciones del chat aunque el chat esté cerrado; sin el embudo en el plan, dice por qué no', function () {
    $chat = paidChat($this, $this->ana);
    $quote = fn (): array => collect(sqpCall($this, 'GET', '/inbox/conversations/'.$chat->publicId().'/actions')->assertOk()->json('actions'))->firstWhere('key', 'quote');
    expect($quote())->toBe(['key' => 'quote', 'available' => true, 'reason' => null]);
    sqpIn($this, fn () => $chat->forceFill(['window_expires_at' => now()->subDay(), 'last_inbound_at' => now()->subDays(2)])->save());
    expect($quote()['available'])->toBeTrue();

    $made = sqpMade($this);
    sqpNoFunnel();
    expect($quote())->toMatchArray(['available' => false, 'reason' => 'plan']);
    sqpCall($this, 'POST', '', ['contact' => $this->ana->publicId(), 'client_id' => (string) Str::uuid()] + sqpForm())->assertStatus(402)
        ->assertJsonPath('error', 'plan_required')->assertJsonPath('message', 'Tu plan no incluye el embudo, que es donde se llevan las cotizaciones. Cámbialo en Plan y facturación.');
    // Lo que ya existe se sigue viendo.
    sqpCall($this, 'GET', $made['id'])->assertOk();
    sqpCall($this, 'GET')->assertOk();
});

it('lo que se anota en el lead para una cotización baja de ella, no se cuenta otra vez y la deja aceptada', function () {
    $lead = sqlLeadOf($this);
    $quote = sqtSent($this, with: ['lead' => $lead]);
    $body = ['amount' => 600000, 'method' => 'cash', 'quote_id' => $quote->publicId(), 'client_id' => (string) Str::uuid()];
    $done = sqpCall($this, 'POST', '/leads/'.$lead->publicId().'/payments', $body)->assertCreated();
    expect($done->json('link.status'))->toBe('paid')->and($done->json('links'))->toHaveCount(1)->and(sqtNow($this, $quote)->status)->toBe('accepted');
    sqpCall($this, 'POST', '/leads/'.$lead->publicId().'/payments', $body)->assertOk();
    $link = sqpIn($this, fn () => PaymentLink::query()->sole());
    expect([$link->sales_quote_id, $link->lead_id, $link->kind])->toBe([$quote->id, $lead->id, 'deposit'])->and(sqtMoney($this))->toBe(['total' => '600000.00', 'sales' => 1]);

    // Más de lo que falta no entra, y la de otra persona no es de este lead.
    sqpCall($this, 'POST', '/leads/'.$lead->publicId().'/payments', ['amount' => 900000, 'client_id' => (string) Str::uuid()] + $body)->assertUnprocessable()->assertJsonValidationErrors('amount');
    $other = sqtSent($this, [], bookingContact($this->ws, ['first_name' => 'Luz', 'email' => 'luz@correo.co', 'phone' => '+573009998877']));
    sqpCall($this, 'POST', '/leads/'.$lead->publicId().'/payments', ['quote_id' => $other->publicId(), 'client_id' => (string) Str::uuid()] + $body)->assertNotFound();
    // Con todo pagado, dice por qué.
    sqpCall($this, 'POST', '/leads/'.$lead->publicId().'/payments', ['client_id' => (string) Str::uuid()] + $body)->assertCreated();
    sqpCall($this, 'POST', '/leads/'.$lead->publicId().'/payments', ['amount' => 10, 'client_id' => (string) Str::uuid()] + $body)->assertUnprocessable()->assertJsonValidationErrors('quote_id');
});

it('los resultados cuentan cada cotización una vez, aunque su lead haya pasado por la etapa o se haya ganado', function () {
    $results = function (): array {
        $this->travel(10)->minutes(); // lo que se guarda un rato

        return sqpCall($this, 'GET', '/services/results?days=30')->assertOk()->json('quotes');
    };
    $stage = fn (Lead $lead, string $to, ?string $value = null) => sqpIn($this, fn () => app(ChangeLeadStage::class)->handle($this->ws, $lead->refresh(), $to, 'user', null, $value));
    // Un lead que pasó por «Propuesta» y se ganó, sin una cotización hecha aquí: como siempre.
    $old = sqlLeadOf($this);
    $stage($old, 'proposal');
    $stage($old, 'won', '400000');
    expect($results())->toMatchArray(['sent' => 1, 'proposals' => 1, 'made' => 0, 'accepted' => 1, 'accepted_value' => '400000.00', 'acceptance_rate' => 1]);

    // Otro con una cotización mandada, que también pasa por la etapa y se gana: cuenta por ella y con su valor.
    $lead = sqlLeadOf($this, ['value_ws' => '9999999']);
    $yes = sqtSent($this, with: ['lead' => $lead]);
    $stage($lead, 'proposal');
    expect($results())->toMatchArray(['sent' => 2, 'proposals' => 1, 'made' => 1, 'accepted' => 1, 'acceptance_rate' => 0.5]);
    sqtDo($this, fn (QuoteDesk $d) => $d->accept($yes, QuoteAcceptance::staff($this->owner->id)));
    $stage($lead, 'won', '9999999');
    expect($results())->toMatchArray(['sent' => 2, 'proposals' => 1, 'made' => 1, 'accepted' => 2, 'accepted_value' => '1600000.00', 'acceptance_rate' => 1]);

    // Un borrador, una plantilla y una retirada no son cotizaciones enviadas; una sin lead, sí.
    sqtDraft($this);
    sqtDraft($this, with: ['template' => true]);
    $off = sqtSent($this);
    sqtDo($this, fn (QuoteDesk $d) => $d->cancel($off, $this->owner->id));
    sqtSent($this);
    expect($results())->toMatchArray(['sent' => 3, 'made' => 2, 'accepted' => 2, 'acceptance_rate' => 0.6667]);
    // La del cotizador que después tuvo su cotización: son dos enviadas, y un solo sí.
    DB::table('quotes')->insert(['id' => (string) Str::ulid(), 'workspace_id' => $this->ws->id, 'calculator_id' => (string) Str::ulid(), 'contact_id' => $this->ana->id, 'lead_id' => $lead->id, 'answers' => '{}',
        'estimate_min' => '100000', 'estimate_max' => '200000', 'currency' => 'COP', 'created_at' => now(), 'updated_at' => now()]);
    expect($results())->toMatchArray(['sent' => 4, 'from_calculator' => 1, 'accepted' => 2, 'accepted_value' => '1600000.00']);
});
