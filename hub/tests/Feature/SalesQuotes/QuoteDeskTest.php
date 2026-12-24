<?php

use App\Domain\Bookings\Models\BookingService;
use App\Domain\SalesQuotes\Events\QuoteMoved;
use App\Domain\SalesQuotes\Models\SalesQuote;
use App\Domain\SalesQuotes\Models\SalesQuoteEvent;
use App\Domain\SalesQuotes\QuoteAcceptance;
use App\Domain\SalesQuotes\QuoteDesk;
use App\Domain\SalesQuotes\Support\QuoteContent;
use App\Domain\SalesQuotes\Support\QuoteInput;
use App\Domain\SalesQuotes\Support\QuoteLink;
use App\Domain\SalesQuotes\Support\QuoteSettings;
use App\Domain\Services\Leads\Models\Lead;
use App\Domain\Services\Leads\Support\LeadEvents;
use App\Domain\Workspaces\Models\Workspace;
use App\Support\Ids\PrefixedId;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

require_once __DIR__.'/QuoteFixtures.php';

/*
 * Los pasos de una cotización (0.92.0, docs/diseno/venta-en-el-chat.md §2): hacerla, mandarla, cambiarla, abrirla, aceptarla, decir que no,
 * que venza y renovarla. Repetir un paso no hace nada la segunda vez, y lo que el cliente acepta es siempre lo que estaba viendo.
 */

beforeEach(fn () => sqtSetup($this));

/** Un PNG de un punto: así llega la firma hecha con el dedo. */
const SQT_SIGNATURE = 'data:image/png;base64,iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNk+M9QDwADhgGAWjR9awAAAABJRU5ErkJggg==';

function sqtAccept($test, SalesQuote $quote, ?QuoteAcceptance $by = null): SalesQuote
{
    return sqtDo($test, fn (QuoteDesk $d) => $d->accept($quote, $by ?? QuoteAcceptance::contact($quote->version, [], 'Ana Ruiz')));
}

it('un borrador guarda los renglones y sus totales, sin número, y el cliente todavía no lo ve', function () {
    $quote = sqtDraft($this);

    expect($quote->only(['number', 'status', 'version', 'subtotal', 'total', 'deposit', 'valid_days']))
        ->toBe(['number' => null, 'status' => 'draft', 'version' => 1, 'subtotal' => '1200000.00', 'total' => '1200000.00', 'deposit' => '600000.00', 'valid_days' => 15])
        ->and($quote->items->pluck('name')->all())->toBe(['Pintar fachada e interiores', 'Resane de paredes'])
        ->and(sqtHistory($quote))->toBe(['created'])
        ->and(bookingIn($this->ws, fn () => QuoteLink::find($this->ws, QuoteLink::token($quote))))->toBeNull()
        ->and(sqtEvents($this))->toBe([]);
});

it('al mandarla lleva el número que sigue, hasta cuándo vale y la copia de lo que ve el cliente; mandarla otra vez no repite nada', function () {
    $left = sqtDraft($this); // un borrador que nadie manda no deja un hueco en los números
    $quote = sqtSent($this);
    $again = sqtDo($this, fn (QuoteDesk $d) => $d->sent($quote, 'email', $this->owner->id));
    $next = sqtSent($this, contact: bookingContact($this->ws, ['first_name' => 'Luis', 'email' => 'luis@example.com', 'phone' => '+573007654321']));

    expect($quote->number)->toBe(1)->and($again->number)->toBe(1)->and($next->number)->toBe(2)->and(sqtNow($this, $left)->number)->toBeNull()
        ->and($quote->status)->toBe('sent')->and($quote->owner_id)->toBe($this->owner->id)
        ->and($quote->valid_until?->toDateString())->toBe('2027-01-19')
        ->and($quote->expires_at?->toIso8601ZuluString())->toBe('2027-01-20T04:59:59Z') // el final del 19 en Bogotá
        ->and(sqtHistory($quote))->toBe(['created', 'sent', 'sent'])
        ->and(bookingIn($this->ws, fn () => QuoteContent::atVersion($quote, 1)))->toEqual(bookingIn($this->ws, fn () => QuoteContent::of($quote)))
        ->and(bookingIn($this->ws, fn () => QuoteLink::find($this->ws, QuoteLink::token($quote))?->id))->toBe($quote->id)
        ->and(sqtEvents($this, 'concat(event, \' \', toString(properties.source), \' \', toString(properties.quote_id))'))
        ->toEqualCanonicalizing(["quote.sent document {$quote->publicId()}", "quote.sent document {$next->publicId()}"]);
});

it('sigue la cuenta que el negocio ya llevaba', function () {
    sqtSettings($this, ['first_number' => 841]);

    expect([sqtSent($this)->number, sqtSent($this)->number])->toBe([841, 842]);
});

it('no se manda si le falta algo, y dice qué', function (array $data, bool $someone, string $reason) {
    $quote = sqtDo($this, fn (QuoteDesk $d) => $d->create(sqtInput($data), $someone ? $this->ana : null));
    $this->travel(3)->days();
    $refused = sqtRefused(fn () => sqtDo($this, fn (QuoteDesk $d) => $d->sent($quote, 'whatsapp')));

    expect($refused?->reason)->toBe($reason)->and($refused?->getMessage())->not->toBe('')
        ->and(sqtNow($this, $quote)->only(['status', 'number']))->toBe(['status' => 'draft', 'number' => null])->and(sqtEvents($this))->toBe([]);
})->with([
    'para quién es' => [[], false, 'nobody'],
    'renglones' => [['lines' => []], true, 'empty'],
    'un precio' => [['lines' => [['name' => 'Pintar', 'quantity' => '1', 'price' => '1000'], ['name' => 'Andamios', 'quantity' => '1', 'price' => null]]], true, 'missing_price'],
    'el precio de un opcional' => [['lines' => [['name' => 'Pintar', 'quantity' => '1', 'price' => '1000'], ['name' => 'Andamios', 'quantity' => '1', 'optional' => true]]], true, 'missing_price'],
    'una fecha que no haya pasado' => [['valid_until' => '2027-01-05'], true, 'date'],
]);

it('cambiar algo después de mandarla hace otra versión y dice qué cambió; cambiar solo la fecha, no', function () {
    $quote = sqtSent($this);
    $before = bookingIn($this->ws, fn () => QuoteContent::of($quote));
    $line = QuoteInput::of($quote)['lines'];
    $line[0]['price'] = '1100000';
    $changed = sqtChange($this, $quote, ['lines' => $line, 'terms' => 'El anticipo aparta la fecha. Incluye limpieza.']);

    expect($changed->version)->toBe(2)->and($changed->total)->toBe('1100000.00')->and($changed->number)->toBe(1)
        ->and(bookingIn($this->ws, fn () => QuoteContent::changes($before, QuoteContent::of($changed))))->toEqualCanonicalizing([
            ['what' => 'total', 'from' => '1200000.00', 'to' => '1100000.00'],
            ['what' => 'price', 'name' => 'Pintar fachada e interiores', 'from' => '1200000.00', 'to' => '1100000.00'],
            ['what' => 'deposit', 'from' => '600000.00', 'to' => '550000.00'],
            ['what' => 'terms'],
        ]);

    $moved = sqtChange($this, $quote, ['valid_until' => '2027-02-01']);
    $same = sqtChange($this, $quote, []);
    expect($moved->version)->toBe(2)->and($moved->valid_until?->toDateString())->toBe('2027-02-01')
        ->and($same->version)->toBe(2)->and(sqtHistory($quote))->toBe(['created', 'sent', 'changed', 'renewed'])
        ->and(sqtEvents($this))->toBe(['quote.sent']);
});

it('si dos personas la editan al tiempo, la segunda se entera y no borra lo de la primera', function () {
    $quote = sqtDraft($this);
    sqtDo($this, fn (QuoteDesk $d) => $d->change($quote, sqtInput(['title' => 'Con garantía']), 1));
    $refused = sqtRefused(fn () => sqtDo($this, fn (QuoteDesk $d) => $d->change($quote, sqtInput(['title' => 'Sin garantía']), 1)));

    expect($refused?->reason)->toBe('conflict')->and(sqtNow($this, $quote)->title)->toBe('Con garantía')->and(sqtNow($this, $quote)->revision)->toBe(2);
});

it('el cliente acepta lo que está viendo: con el opcional que marcó, su nombre, su firma y la huella de todo', function () {
    $quote = sqtSent($this);
    $extra = $quote->items[1]->publicId();
    $done = sqtAccept($this, $quote, QuoteAcceptance::contact(1, [$extra, 'sqi_de_otra'], "  Ana   Ruiz\n", SQT_SIGNATURE));
    $snapshot = SalesQuoteEvent::withoutWorkspaceScope()->where('quote_id', $quote->id)->where('kind', 'accepted')->sole()->snapshot;

    expect($done->only(['status', 'accepted_by', 'accepted_version', 'accepted_name', 'signature_kind', 'total', 'deposit']))
        ->toBe(['status' => 'accepted', 'accepted_by' => 'contact', 'accepted_version' => 1, 'accepted_name' => 'Ana Ruiz', 'signature_kind' => 'drawn', 'total' => '1500000.00', 'deposit' => '750000.00'])
        ->and($done->items[1]->chosen)->toBeTrue()
        ->and($snapshot)->toMatchArray(['total' => '1500000.00', 'accepted_name' => 'Ana Ruiz', 'accepted_by' => 'contact'])
        ->and($done->accepted_hash)->toBe(QuoteContent::hash($snapshot)) // lo guardado sigue siendo lo que se aceptó
        ->and(DB::table('sales_quotes')->where('id', $quote->id)->value('accepted_name'))->not->toContain('Ana') // cifrado
        ->and(DB::table('sales_quote_events')->where('quote_id', $quote->id)->where('kind', 'accepted')->value('snapshot'))->not->toContain('Ana')
        ->and(sqtEvents($this, "concat(event, ' ', toString(properties.by), ' ', toString(properties.value))", 'quote.accepted'))->toBe(['quote.accepted contact 1500000.00']);

    // Dos toques en «Aceptar» son uno.
    sqtAccept($this, $quote, QuoteAcceptance::contact(1, [], 'Otra persona'));
    expect(sqtNow($this, $quote)->only(['accepted_name', 'total']))->toBe(['accepted_name' => 'Ana Ruiz', 'total' => '1500000.00'])->and(sqtHistory($quote))->toBe(['created', 'sent', 'accepted']);
});

it('si cambió mientras la persona la estaba viendo, primero le dice qué cambió', function () {
    $quote = sqtSent($this);
    sqtChange($this, $quote, ['deposit' => '30']);
    $refused = sqtRefused(fn () => sqtAccept($this, $quote));

    expect($refused?->reason)->toBe('changed')->and($refused?->changes)->toBe([['what' => 'deposit', 'from' => '600000.00', 'to' => '360000.00']])
        ->and(sqtNow($this, $quote)->status)->toBe('sent')
        ->and(sqtAccept($this, $quote, QuoteAcceptance::contact(2, [], 'Ana Ruiz'))->status)->toBe('accepted');
});

it('no se acepta sin nombre, con una firma que no es una imagen, sin el código que se pidió, ni sin nada marcado', function () {
    $quote = sqtSent($this, ['verify' => true]);
    $extras = sqtSent($this, ['lines' => [['name' => 'Resane', 'quantity' => '1', 'price' => '300000', 'optional' => true, 'chosen' => true]]]);
    $reason = fn (Closure $do) => sqtRefused($do)?->reason;

    expect($reason(fn () => QuoteAcceptance::contact(1, [], ' ')))->toBe('no_name')
        ->and($reason(fn () => QuoteAcceptance::contact(1, [], 'Ana', 'data:image/png;base64,'.base64_encode('<script>'))))->toBe('no_signature')
        ->and($reason(fn () => QuoteAcceptance::contact(1, [], 'Ana', 'https://example.com/firma.png')))->toBe('no_signature')
        ->and($reason(fn () => sqtAccept($this, $quote)))->toBe('no_code')
        ->and($reason(fn () => sqtAccept($this, $extras)))->toBe('empty')
        ->and(sqtNow($this, $quote)->status)->toBe('sent')
        ->and(sqtAccept($this, $quote, QuoteAcceptance::contact(1, [], 'Ana Ruiz', verified: 'whatsapp'))->status)->toBe('accepted')
        ->and(sqtAccept($this, $extras, QuoteAcceptance::contact(1, [$extras->items[0]->publicId()], 'Ana Ruiz'))->total)->toBe('300000.00');
});

it('dice que no una vez, completa el motivo después y se puede arrepentir', function () {
    $quote = sqtSent($this);
    $no = sqtDo($this, fn (QuoteDesk $d) => $d->decline($quote, 'contact'));
    $why = sqtDo($this, fn (QuoteDesk $d) => $d->decline($quote, 'contact', 'price', '  Encontré otro más barato  '));

    expect($no->status)->toBe('declined')->and($why->decline_reason)->toBe('price')->and($why->decline_note)->toBe('Encontré otro más barato')
        ->and(sqtHistory($quote))->toBe(['created', 'sent', 'declined'])
        ->and(DB::table('sales_quotes')->where('id', $quote->id)->value('decline_note'))->not->toContain('barato')
        ->and(json_encode($this->chRows($this->ws, "SELECT properties FROM events WHERE workspace_id = {workspace_id:UInt32} AND event = 'quote.declined'")))->not->toContain('barato')
        ->and(sqtAccept($this, $quote)->only(['status', 'declined_at', 'decline_reason', 'decline_note']))->toBe(['status' => 'accepted', 'declined_at' => null, 'decline_reason' => null, 'decline_note' => null]);
});

it('vence al terminar el día en la hora del negocio, y renovarla la abre otra vez', function () {
    $this->ws->forceFill(['timezone' => 'America/Mexico_City'])->save();
    $quote = sqtSent($this, ['valid_until' => '2027-01-08']);
    $this->travelTo(CarbonImmutable::parse('2027-01-08 23:50', 'America/Mexico_City'));
    $this->artisan('igr:sales-quotes:tick')->assertSuccessful();
    expect(sqtNow($this, $quote)->state())->toBe('sent');

    $this->travelTo(CarbonImmutable::parse('2027-01-09 00:01', 'America/Mexico_City'));
    // Aunque el reloj todavía no haya pasado, ya no vale: el cliente no la acepta con el precio viejo.
    expect(sqtNow($this, $quote)->state())->toBe('expired')->and($quote->status)->toBe('sent')
        ->and(sqtRefused(fn () => sqtAccept($this, $quote))?->reason)->toBe('expired');
    $this->artisan('igr:sales-quotes:tick')->assertSuccessful();
    $this->artisan('igr:sales-quotes:tick')->assertSuccessful();
    expect(sqtNow($this, $quote)->status)->toBe('expired')->and(sqtHistory($quote))->toBe(['created', 'sent', 'expired'])
        ->and(sqtRefused(fn () => sqtDo($this, fn (QuoteDesk $d) => $d->sent($quote, 'whatsapp')))?->reason)->toBe('expired')
        ->and(sqtRefused(fn () => sqtDo($this, fn (QuoteDesk $d) => $d->renew($quote, '2027-01-08')))?->reason)->toBe('date');

    $open = sqtDo($this, fn (QuoteDesk $d) => $d->renew($quote, '2027-01-20', $this->owner->id));
    expect($open->only(['status', 'version', 'number']))->toBe(['status' => 'sent', 'version' => 1, 'number' => 1])->and(sqtAccept($this, $quote)->status)->toBe('accepted');
});

it('avisa el día antes a las 9 de la mañana, una vez por fecha, y no si la acaban de mandar', function () {
    Event::fake([QuoteMoved::class]);
    $warned = fn (): int => Event::dispatched(QuoteMoved::class, fn (QuoteMoved $e) => $e->kind === 'expiring')->count();
    $at = function (string $time) {
        $this->travelTo(CarbonImmutable::parse($time, 'America/Bogota'));
        $this->artisan('igr:sales-quotes:tick')->assertSuccessful();
    };
    $quote = sqtSent($this, ['valid_until' => '2027-01-08']);
    $at('2027-01-07 08:45');
    expect($warned())->toBe(0);
    $at('2027-01-07 09:00');
    $at('2027-01-07 09:15');
    expect($warned())->toBe(1);

    // Con otra fecha se avisa otra vez; una que se manda para mañana no necesita aviso.
    sqtChange($this, $quote, ['valid_until' => '2027-01-12']);
    sqtSent($this, ['valid_until' => '2027-01-08']);
    $at('2027-01-07 15:00');
    expect($warned())->toBe(1);
    $at('2027-01-11 09:10');
    expect($warned())->toBe(2);
    sqtAccept($this, sqtSent($this, ['valid_until' => '2027-01-13']));
    $at('2027-01-12 09:10');
    expect($warned())->toBe(2);
});

it('cuenta las visitas, no las recargas, y el equipo se entera la primera vez y una al día', function () {
    Event::fake([QuoteMoved::class]);
    $told = fn (): int => Event::dispatched(QuoteMoved::class, fn (QuoteMoved $e) => $e->kind === 'viewed' && $e->tell)->count();
    $open = fn (): SalesQuote => sqtDo($this, fn (QuoteDesk $d) => $d->opened($this->quote));
    $this->quote = sqtSent($this);
    expect($open()->only(['status', 'views']))->toBe(['status' => 'viewed', 'views' => 1])->and($told())->toBe(1);
    $this->travel(5)->minutes();
    expect($open()->views)->toBe(1);
    $this->travel(2)->hours();
    expect($open()->views)->toBe(2)->and($told())->toBe(1);

    // Otra versión: que la haya visto cuenta otra vez, aunque sea la misma visita.
    sqtChange($this, $this->quote, ['title' => 'Pintar la casa y la reja']);
    expect(sqtNow($this, $this->quote)->status)->toBe('sent')->and($open()->status)->toBe('viewed')->and($told())->toBe(2);
    $this->travel(1)->days();
    $open();
    expect($told())->toBe(3)
        ->and(sqtEvents($this, "concat(event, ' ', toString(properties.first))", 'quote.viewed'))->toBe(['quote.viewed true', 'quote.viewed false']);

    // Ya aceptada, volver a verla no es noticia.
    sqtAccept($this, sqtNow($this, $this->quote));
    $this->travel(2)->days();
    expect($open()->status)->toBe('accepted')->and($told())->toBe(3)->and(sqtEvents($this, 'event', 'quote.viewed'))->toHaveCount(2);
});

it('el equipo anota que dijo que sí, también de una vencida, y queda quién lo hizo', function () {
    $quote = sqtSent($this, ['valid_until' => '2027-01-05']);
    $this->travel(5)->days();
    $done = sqtAccept($this, $quote, QuoteAcceptance::staff($this->owner->id));
    $log = sqtAudit($this, 'sales_quote.accepted_by_team');

    expect($done->only(['status', 'accepted_by', 'accepted_name', 'signature']))->toBe(['status' => 'accepted', 'accepted_by' => 'staff', 'accepted_name' => null, 'signature' => null])
        ->and($log->user_id)->toBe($this->owner->id)->and($log->changes)->toMatchArray(['number' => 1, 'total' => '1200000.00']);
});

it('una aceptada o retirada no se cambia: se hace otra', function () {
    $done = sqtSent($this);
    sqtAccept($this, $done);
    $gone = sqtSent($this);
    sqtDo($this, fn (QuoteDesk $d) => $d->cancel($gone, $this->owner->id));
    $reason = fn (SalesQuote $q, Closure $do) => sqtRefused(fn () => sqtDo($this, fn (QuoteDesk $d) => $do($d, sqtNow($this, $q))))?->reason;

    foreach ([[$done, 'locked'], [$gone, 'cancelled']] as [$quote, $why]) {
        expect($reason($quote, fn ($d, $q) => $d->change($q, sqtInput(), $q->revision)))->toBe($why)
            ->and($reason($quote, fn ($d, $q) => $d->renew($q, '2027-02-01')))->toBe($why)
            ->and($reason($quote, fn ($d, $q) => $d->decline($q, 'contact')))->toBe($why)
            ->and($reason($quote, fn ($d, $q) => $d->reminded($q, 'whatsapp')))->toBe('locked')
            ->and($reason($quote, fn ($d, $q) => $d->delete($q)))->toBe('locked');
    }
    expect($reason($gone, fn ($d, $q) => $d->accept($q, QuoteAcceptance::contact(1, [], 'Ana Ruiz'))))->toBe('cancelled')
        ->and($reason($gone, fn ($d, $q) => $d->sent($q, 'whatsapp')))->toBe('cancelled')
        ->and($reason($gone, fn ($d, $q) => $d->asked($q, 'question')))->toBe('cancelled');
});

it('se borran solo los borradores y las plantillas, con sus renglones', function () {
    $draft = sqtDraft($this);
    $template = sqtDo($this, fn (QuoteDesk $d) => $d->create(sqtInput(['title' => 'Pintura básica']), $this->ana, template: true));
    expect($template->contact_id)->toBeNull();
    foreach ([$draft, $template] as $quote) {
        sqtDo($this, fn (QuoteDesk $d) => $d->delete($quote, $this->owner->id));
    }

    expect(DB::table('sales_quotes')->count() + DB::table('sales_quote_items')->count() + DB::table('sales_quote_events')->count())->toBe(0)
        ->and(sqtAudit($this, 'sales_quote.template_deleted')->changes)->toMatchArray(['title' => 'Pintura básica']);
});

it('repetir «Crear» con el mismo código devuelve la misma', function () {
    $id = (string) Str::uuid();
    $first = sqtDraft($this, with: ['clientId' => $id]);
    $again = sqtDraft($this, ['title' => 'Otra'], with: ['clientId' => $id]);

    expect($again->id)->toBe($first->id)->and($again->title)->toBe('Pintar la casa')->and($again->items)->toHaveCount(2)->and(SalesQuote::withoutWorkspaceScope()->count())->toBe(1);
});

it('duplicarla copia lo que decía para otra persona, sin su número ni su firma, y recuerda cuánto valía cada cosa', function () {
    $service = bookingIn($this->ws, fn () => BookingService::query()->findOrFail($this->service->id));
    $service->forceFill(['price' => '90000'])->save();
    $line = ['name' => 'Soporte', 'quantity' => '4', 'price' => '85000', 'service_id' => PrefixedId::encode(BookingService::ID_PREFIX, $service->id)];
    $quote = sqtSent($this, ['lines' => [$line]]);
    sqtAccept($this, $quote);
    $service->forceFill(['price' => '110000'])->save();
    $luis = bookingContact($this->ws, ['first_name' => 'Luis', 'email' => 'luis@example.com', 'phone' => '+573007654321']);
    $copy = sqtDo($this, fn (QuoteDesk $d) => $d->duplicate(sqtNow($this, $quote), $luis, userId: $this->owner->id));

    expect($copy->only(['status', 'number', 'version', 'contact_id', 'total', 'deposit', 'accepted_name', 'valid_until', 'valid_days']))
        ->toBe(['status' => 'draft', 'number' => null, 'version' => 1, 'contact_id' => $luis->id, 'total' => '340000.00', 'deposit' => '170000.00', 'accepted_name' => null, 'valid_until' => null, 'valid_days' => 15])
        ->and($copy->items[0]->only(['source', 'price', 'source_price']))->toBe(['source' => 'service', 'price' => '85000.00', 'source_price' => '90000.00']) // hoy vale 110.000
        ->and($copy->items[0]->id)->not->toBe($quote->items[0]->id);

    // Con el negocio en otra moneda, los precios de antes no sirven.
    $this->ws->forceFill(['currency' => 'USD'])->save();
    $other = sqtDo($this, fn (QuoteDesk $d) => $d->duplicate(sqtNow($this, $quote), $luis));
    expect($other->currency)->toBe('USD')->and($other->items[0]->price)->toBeNull()->and($other->total)->toBe('0.00')
        ->and(sqtRefused(fn () => sqtDo($this, fn (QuoteDesk $d) => $d->sent($other, 'link')))?->reason)->toBe('missing_price');
});

it('va con el lead abierto de la persona, y moverlo a «Cotizado» no lo cuenta dos veces', function () {
    $lead = bookingIn($this->ws, fn () => Lead::query()->create(['workspace_id' => $this->ws->id, 'contact_id' => $this->ana->id, 'origin' => 'manual', 'stage' => 'new']));
    $quote = sqtSent($this);
    bookingIn($this->ws, fn () => app(LeadEvents::class)->quoteSent($this->ws, $lead, 'proposal', 1));

    expect($quote->lead_id)->toBe($lead->id)
        ->and(sqtEvents($this, "concat(event, ' ', toString(properties.source), ' ', toString(properties.lead_id))"))->toBe(["quote.sent document {$lead->publicId()}"]);
});

it('tocar «Tengo una pregunta» varias veces el mismo día es un solo aviso', function () {
    Event::fake([QuoteMoved::class]);
    $quote = sqtSent($this);
    $asks = fn (): int => Event::dispatched(QuoteMoved::class, fn (QuoteMoved $e) => $e->kind === 'asked')->count();
    $ask = fn (string $what) => sqtDo($this, fn (QuoteDesk $d) => $d->asked($quote, $what));
    $ask('question');
    $ask('question');
    expect($asks())->toBe(1);
    $ask('renew');
    $this->travel(1)->days();
    $ask('question');
    expect($asks())->toBe(3);
});

it('la dirección no se adivina ni sirve en otro negocio', function () {
    $quote = sqtSent($this);
    $token = QuoteLink::token($quote);
    $other = $this->workspaceFor($this->userWith2fa());
    $find = fn (Workspace $ws, string $t) => bookingIn($ws, fn () => QuoteLink::find($ws, $t)?->id);
    $flip = substr($token, 0, -1).(str_ends_with($token, 'a') ? 'b' : 'a');

    expect($find($this->ws, $token))->toBe($quote->id)
        ->and($find($this->ws, $flip))->toBeNull()
        ->and($find($this->ws, strtolower($token)))->toBeNull()
        ->and($find($this->ws, $token.'0'))->toBeNull()
        ->and($find($other, $token))->toBeNull()
        ->and(bookingIn($this->ws, fn () => QuoteLink::url($this->ws, $quote)))->toContain('/cotizacion/'.$token);
});

it('los ajustes se revisan con lo que ya había, y una nueva empieza con lo de la última que se mandó', function () {
    expect(fn () => sqtSettings($this, ['taxes' => 'added']))->toThrow(ValidationException::class);
    sqtSettings($this, ['taxes' => 'added', 'tax_rate' => '19']);
    sqtSettings($this, ['verify' => true]);
    $quote = sqtSent($this, ['valid_days' => 7]);
    sqtDraft($this, ['terms' => 'Un borrador no cuenta']);
    $start = bookingIn($this->ws, fn () => QuoteSettings::start($this->ws->refresh()));

    expect($start)->toBe(['taxes' => 'added', 'tax_rate' => '19.00', 'deposit_type' => 'percent', 'deposit' => '50.00', 'terms' => $quote->terms, 'valid_days' => 7, 'verify' => true])
        ->and(sqtDraft($this, $start)->only(['tax', 'total', 'verify']))->toBe(['tax' => '228000.00', 'total' => '1428000.00', 'verify' => true]);
});

it('un total que no se puede cobrar no se guarda', function () {
    $huge = fn () => sqtDraft($this, ['lines' => [['name' => 'x', 'quantity' => '99999', 'price' => '9999999999']]]);

    expect(sqtRefused($huge)?->reason ?? 'sí')->toBe('too_big')->and(SalesQuote::withoutWorkspaceScope()->count())->toBe(0);
});

it('un oyente que falla no deshace el paso', function () {
    Event::listen(QuoteMoved::class, fn () => throw new RuntimeException('sin red'));

    expect(sqtNow($this, sqtSent($this))->status)->toBe('sent');
});
