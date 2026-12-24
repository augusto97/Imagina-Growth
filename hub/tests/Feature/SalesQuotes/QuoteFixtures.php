<?php

use App\Domain\Agency\Queries\MoneyGenerated;
use App\Domain\Contacts\Models\Contact;
use App\Domain\Messaging\Testing\FakeMessageDispatcher;
use App\Domain\Notices\Jobs\DeliverTeamNotice;
use App\Domain\Payments\Actions\CreatePaymentLink;
use App\Domain\Payments\Models\PaymentLink;
use App\Domain\SalesQuotes\Exceptions\QuoteRefused;
use App\Domain\SalesQuotes\Models\SalesQuote;
use App\Domain\SalesQuotes\Models\SalesQuoteEvent;
use App\Domain\SalesQuotes\QuoteCharge;
use App\Domain\SalesQuotes\QuoteDesk;
use App\Domain\SalesQuotes\Support\QuoteInput;
use App\Domain\SalesQuotes\Support\QuoteSettings;
use App\Domain\Workspaces\Models\AuditLog;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Queue;

require_once __DIR__.'/../Bookings/PaidBookingFixtures.php';

/*
 * Ayudas de las pruebas de cotizaciones (0.92.0). Todas llevan el prefijo `sqt`. La de siempre: pintar una casa, $1.200.000, y resane de
 * paredes opcional por $300.000, con el 50 % de anticipo.
 */

/** Un negocio con Mercado Pago de mentiras, Ana y un asesor. Es el lunes 4 de enero de 2027 a las 8 de la mañana. */
function sqtSetup($test): void
{
    $test->useIngestInfrastructure();
    Queue::fake([DeliverTeamNotice::class]);
    $test->travelTo(CarbonImmutable::parse('2027-01-04 08:00', 'America/Bogota'));
    $test->owner = $test->userWith2fa();
    $test->ws = $test->workspaceFor($test->owner);
    $test->connectedSite($test->ws);
    $test->mailer = FakeMessageDispatcher::install();
    paidSetup($test);
    $test->ana = bookingContact($test->ws);
}

/** @return array<string, mixed> */
function sqtData(array $more = []): array
{
    return $more + [
        'title' => 'Pintar la casa',
        'lines' => [
            ['name' => 'Pintar fachada e interiores', 'detail' => 'Dos manos, con materiales', 'quantity' => '1', 'price' => '1200000'],
            ['name' => 'Resane de paredes', 'quantity' => '1', 'price' => '300000', 'optional' => true, 'chosen' => false],
        ],
        'deposit_type' => 'percent', 'deposit' => '50', 'terms' => 'El anticipo aparta la fecha.',
    ];
}

function sqtInput(array $more = []): QuoteInput
{
    return QuoteInput::from(sqtData($more));
}

/** Un paso con el espacio de trabajo activo, como lo da el panel. */
function sqtDo($test, Closure $do): mixed
{
    return bookingIn($test->ws, fn () => $do(app(QuoteDesk::class)));
}

function sqtDraft($test, array $more = [], ?Contact $contact = null, array $with = []): SalesQuote
{
    return sqtDo($test, fn (QuoteDesk $d) => $d->create(sqtInput($more), $contact ?? $test->ana, ...$with + ['userId' => $test->owner->id]));
}

function sqtSent($test, array $more = [], ?Contact $contact = null, array $with = []): SalesQuote
{
    $quote = sqtDraft($test, $more, $contact, $with);

    return sqtDo($test, fn (QuoteDesk $d) => $d->sent($quote, 'whatsapp', $test->owner->id));
}

/** Lo que ya tiene, con algo cambiado: así cambia una parte la API o el agente. */
function sqtChange($test, SalesQuote $quote, array $more): SalesQuote
{
    return sqtDo($test, function (QuoteDesk $d) use ($quote, $more, $test) {
        $now = SalesQuote::query()->with('items')->findOrFail($quote->id);

        return $d->change($now, QuoteInput::from($more + QuoteInput::of($now)), $now->revision, $test->owner->id);
    });
}

/** Como está ahora en la base, con sus renglones. */
function sqtNow($test, SalesQuote $quote): SalesQuote
{
    return bookingIn($test->ws, fn () => SalesQuote::query()->with('items')->findOrFail($quote->id));
}

/** El motivo por el que no se pudo; null si se pudo. */
function sqtRefused(Closure $do): ?QuoteRefused
{
    try {
        $do();
    } catch (QuoteRefused $e) {
        return $e;
    }

    return null;
}

/** @return list<string> la historia, en orden */
function sqtHistory(SalesQuote $quote): array
{
    return SalesQuoteEvent::withoutWorkspaceScope()->where('quote_id', $quote->id)->orderBy('id')->pluck('kind')->all();
}

/** @return list<string> los eventos del contrato que salieron, en orden */
function sqtEvents($test, string $select = 'event', string $like = 'quote.%'): array
{
    return array_column($test->chRows($test->ws, "SELECT {$select} AS x FROM events WHERE workspace_id = {workspace_id:UInt32} AND event LIKE {like:String} ORDER BY occurred_at, event", ['like' => $like]), 'x');
}

/** El cobro que toca ahora: lo pide el cliente en su página, o el equipo. */
function sqtCharge($test, SalesQuote $quote, string $via = 'quote', ?int $seen = null): PaymentLink
{
    return bookingIn($test->ws, fn () => app(QuoteCharge::class)->handle($quote, $via, $via === 'quote' ? null : $test->owner->id, $seen));
}

/** Otro cobro de esa cotización que quedó vivo por fuera de `QuoteCharge`: un enlace viejo que alguien todavía puede pagar. */
function sqtStray($test, SalesQuote $quote, string $amount): PaymentLink
{
    return bookingIn($test->ws, fn () => app(CreatePaymentLink::class)->handle($test->ana, null, null, ['kind' => 'payment', 'concept' => 'Pintar la casa', 'amount' => $amount, 'hours' => 48,
        'sales_quote_id' => $quote->id, 'sales_quote_version' => $quote->version], 'quote', null));
}

/** @return array{total: string, sales: int} lo que vendió el negocio este mes y en cuántas ventas */
function sqtMoney($test): array
{
    $money = app(MoneyGenerated::class)->forWorkspace($test->ws, CarbonImmutable::now()->startOfMonth(), CarbonImmutable::now()->addDay());

    return ['total' => $money['store_total'], 'sales' => $money['store_orders']];
}

/** Lo que quedó en la auditoría con esa acción. */
function sqtAudit($test, string $action): AuditLog
{
    return bookingIn($test->ws, fn () => AuditLog::query()->where('action', $action)->sole());
}

/** @return list<string> lo que se le avisó al equipo */
function sqtNotices(string $kind): array
{
    return Queue::pushed(DeliverTeamNotice::class)->map(fn ($j) => $j->notice)->filter(fn (array $n) => str_starts_with((string) $n['kind'], $kind))->map(fn (array $n) => $n['title'].' '.$n['body'])->values()->all();
}

function sqtSettings($test, array $values): void
{
    QuoteSettings::save($test->ws, $values);
}
