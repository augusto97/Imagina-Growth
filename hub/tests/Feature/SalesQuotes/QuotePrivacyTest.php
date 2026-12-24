<?php

use App\Domain\Contacts\Actions\MergeContacts;
use App\Domain\Payments\Models\PaymentLink;
use App\Domain\Privacy\Actions\DeleteContactData;
use App\Domain\Privacy\Actions\ExportContactData;
use App\Domain\Privacy\Support\ContactDataPdf;
use App\Domain\SalesQuotes\Models\SalesQuote;
use App\Domain\SalesQuotes\QuoteAcceptance;
use App\Domain\SalesQuotes\QuoteDesk;
use App\Domain\SalesQuotes\Support\QuoteLink;
use App\Domain\SalesQuotes\Support\QuoteSettings;
use Illuminate\Support\Facades\DB;

require_once __DIR__.'/QuoteFixtures.php';

/*
 * Las cotizaciones (0.92.0) y los datos de la persona: se descargan, pasan a la ficha con la que se une y, si pide borrar sus datos, quedan
 * el número, las fechas y el total, que son del negocio, sin nada de ella.
 */

beforeEach(fn () => sqtSetup($this));

it('se borran con la persona: quedan el número, las fechas y el total, y la venta sigue contando', function () {
    $paid = sqtSent($this);
    sqtDo($this, fn (QuoteDesk $d) => $d->accept($paid, QuoteAcceptance::contact(1, [], 'Ana Ruiz')));
    paidPay($this, sqtCharge($this, $paid));
    $open = sqtSent($this, ['title' => 'La casa de Ana']);
    $waiting = sqtCharge($this, $open);
    $no = sqtSent($this);
    sqtDo($this, fn (QuoteDesk $d) => $d->decline($no, 'contact', 'price', 'Ana dice que está caro'));
    $draft = sqtDraft($this, ['title' => 'Otra para Ana']);
    $luis = bookingContact($this->ws, ['first_name' => 'Luis', 'email' => 'luis@example.com', 'phone' => '+573007654321']);
    $other = sqtSent($this, contact: $luis);
    $counts = bookingIn($this->ws, fn () => app(DeleteContactData::class)->handle($this->ws, $this->ana->refresh()));

    $rows = DB::table('sales_quotes')->where('workspace_id', $this->ws->id)->orderBy('number')->get()->keyBy('id');
    expect($counts['sales_quotes'])->toBe(4)->and($rows)->toHaveCount(4)->and($rows)->not->toHaveKey($draft->id)
        ->and([$rows[$paid->id]->status, $rows[$open->id]->status, $rows[$no->id]->status])->toBe(['accepted', 'cancelled', 'declined'])
        ->and([$rows[$paid->id]->number, $rows[$paid->id]->total, $rows[$paid->id]->deposit])->toBe([1, '1200000.00', '600000.00'])
        ->and($rows[$paid->id]->accepted_at)->not->toBeNull();
    foreach ([$paid, $open, $no] as $quote) {
        expect(array_filter((array) $rows[$quote->id], fn ($v, $k) => $v !== null && in_array($k, ['contact_id', 'conversation_id', 'lead_id', 'title', 'terms', 'accepted_name', 'signature', 'accepted_hash', 'decline_note'], true), ARRAY_FILTER_USE_BOTH))->toBe([])
            ->and(DB::table('sales_quote_items')->where('quote_id', $quote->id)->pluck('name')->unique()->all())->toBe(['—'])
            ->and(DB::table('sales_quote_items')->where('quote_id', $quote->id)->whereNotNull('detail')->exists())->toBeFalse()
            ->and(DB::table('sales_quote_events')->where('quote_id', $quote->id)->where(fn ($q) => $q->whereNotNull('data')->orWhereNotNull('snapshot'))->exists())->toBeFalse()
            ->and(bookingIn($this->ws, fn () => QuoteLink::find($this->ws, QuoteLink::token($quote))))->toBeNull(); // su enlace ya no abre
    }
    expect(DB::table('sales_quote_items')->where('quote_id', $draft->id)->exists())->toBeFalse()
        ->and($waiting->refresh()->status)->toBe('cancelled')
        ->and(sqtMoney($this))->toBe(['total' => '600000.00', 'sales' => 1])
        // La de Luis sigue igual, y la próxima empieza con sus condiciones, no con las de alguien que se borró.
        ->and($rows[$other->id]->contact_id)->toBe($luis->id)->and($rows[$other->id]->title)->toBe('Pintar la casa')
        ->and(bookingIn($this->ws, fn () => QuoteSettings::start($this->ws)['terms']))->toBe('El anticipo aparta la fecha.')
        ->and(sqtSent($this, contact: $luis)->number)->toBe(5);
});

it('lo que pagó dos veces se avisa antes de borrarla', function () {
    $quote = sqtSent($this);
    [$one, $two] = [sqtStray($this, $quote, '1200000'), sqtStray($this, $quote, '1200000')];
    paidPay($this, $one);
    paidPay($this, $two, '9002');
    bookingIn($this->ws, fn () => app(DeleteContactData::class)->handle($this->ws, $this->ana->refresh()));

    expect(implode(' ', sqtNotices('appointment.unplaced')))->toContain('una cotización que ya estaba pagada')->toContain('9002')->not->toContain('una cita');
});

it('la persona recibe las que le mandaron, con lo que contestó, y no los borradores', function () {
    $quote = sqtSent($this);
    sqtDo($this, fn (QuoteDesk $d) => $d->accept($quote, QuoteAcceptance::contact(1, [$quote->items[1]->publicId()], 'Ana Ruiz')));
    sqtDraft($this, ['title' => 'Un apunte del negocio']);
    $data = bookingIn($this->ws, fn () => app(ExportContactData::class)->handle($this->ws, $this->ana->refresh()));
    $page = bookingIn($this->ws, fn () => json_encode(ContactDataPdf::view($this->ws, $data), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));

    expect($data['sales_quotes'])->toHaveCount(1)
        ->and($data['sales_quotes'][0])->toMatchArray(['number' => 1, 'title' => 'Pintar la casa', 'status' => 'accepted', 'total' => '1500000.00', 'accepted_name' => 'Ana Ruiz'])
        ->and(array_column($data['sales_quotes'][0]['items'], 'chosen', 'name'))->toBe(['Pintar fachada e interiores' => false, 'Resane de paredes' => true])
        ->and($page)->toContain('Cotizaciones que recibiste')->toContain('1 × Resane de paredes')->toContain('La aceptaste el')->not->toContain('Un apunte del negocio');
});

it('al unir dos fichas pasan a la que queda', function () {
    $twin = bookingContact($this->ws, ['email' => null, 'phone' => '+573005550000']);
    $quote = sqtSent($this, contact: $twin);
    bookingIn($this->ws, fn () => app(MergeContacts::class)->handle($this->ana->refresh(), $twin, 'manual'));

    expect(SalesQuote::withoutWorkspaceScope()->findOrFail($quote->id)->contact_id)->toBe($this->ana->id)->and(PaymentLink::withoutWorkspaceScope()->count())->toBe(0);
});
