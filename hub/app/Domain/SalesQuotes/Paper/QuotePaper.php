<?php

declare(strict_types=1);

namespace App\Domain\SalesQuotes\Paper;

use App\Domain\Bookings\Http\Public\PublicBooking;
use App\Domain\Capture\Support\QrImage;
use App\Domain\Contacts\Models\Contact;
use App\Domain\SalesQuotes\Models\SalesQuote;
use App\Domain\SalesQuotes\Page\QuoteTexts;
use App\Domain\SalesQuotes\QuoteDesk;
use App\Domain\SalesQuotes\Support\QuoteContent;
use App\Domain\SalesQuotes\Support\QuoteLink;
use App\Domain\SalesQuotes\Support\QuoteSettings;
use App\Domain\Templates\Support\BusinessProfile;
use App\Domain\Workspaces\Models\Workspace;
use App\Domain\Workspaces\Support\BrandKit;
use App\Support\Tenancy\WorkspaceLocale;
use Brick\Math\BigDecimal;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Support\Str;
use Spatie\LaravelPdf\Facades\Pdf;

/**
 * Una cotización en papel (0.92.0, docs/diseno/venta-en-el-chat.md §2.3): el PDF que descarga el cliente desde su página y el equipo desde el panel, y la
 * vista previa del equipo mientras la hace. Sale de `QuoteContent`, con la cuenta de la página. Se lee impresa en blanco y negro: el color del negocio solo
 * adorna. Tamaño carta, el de las impresoras de Colombia, México y Venezuela.
 *
 * Corre con el espacio de trabajo activo.
 *
 * @phpstan-import-type Content from QuoteContent
 */
final class QuotePaper
{
    public static function pdf(Workspace $ws, SalesQuote $quote): string
    {
        return WorkspaceLocale::run($ws, fn (): string => Pdf::view('sales-quotes.paper', self::data($ws, $quote) + ['screen' => false])->format('letter')->generatePdfContent());
    }

    /** Lo mismo para mirarlo en pantalla, a lo ancho de un celular. */
    public static function html(Workspace $ws, SalesQuote $quote): string
    {
        return WorkspaceLocale::run($ws, fn (): string => view('sales-quotes.paper', self::data($ws, $quote) + ['screen' => true])->render());
    }

    public static function file(SalesQuote $quote): string
    {
        return 'cotizacion-'.($quote->number ?? (Str::slug((string) $quote->title) ?: 'borrador')).'.pdf';
    }

    /** @return array<string, mixed> */
    private static function data(Workspace $ws, SalesQuote $quote): array
    {
        $quote->loadMissing('items');
        $tz = QuoteDesk::timezoneOf($ws);
        $content = QuoteContent::of($quote);
        $profile = BusinessProfile::for($ws);
        $accepted = $quote->status === 'accepted';
        $person = QuoteTexts::person($quote->contact_id !== null ? Contact::query()->find($quote->contact_id) : null);
        $sent = $quote->sent_at !== null && $quote->contact_id !== null;
        $url = $sent && $quote->status !== 'cancelled' ? QuoteLink::url($ws, $quote) : null;
        $included = array_values(array_filter($content['lines'], fn (array $l): bool => ! $l['optional'] || ($accepted && $l['chosen'])));
        $options = $accepted ? [] : array_values(array_filter($content['lines'], fn (array $l): bool => $l['optional']));

        return [
            'lang' => str_replace('_', '-', WorkspaceLocale::of($ws)),
            'color' => BrandKit::colorOrFallback($ws),
            'logo' => PaperImage::logo($ws),
            'business' => self::plain(trim($profile['name']) !== '' ? $profile['name'] : $ws->name),
            'reach' => array_values(array_filter(array_map(fn (string $v): string => self::plain($v), [$profile['address'], $profile['contact']]), fn (string $v): bool => $v !== '')),
            'number' => QuoteTexts::numbered($quote),
            'draft' => ! $sent,
            'sentOn' => $quote->sent_at !== null ? self::date($quote->sent_at, $tz) : null,
            'until' => $accepted || $quote->status === 'cancelled' ? null : self::date($quote->expires_at ?? now()->addDays($quote->valid_days ?? QuoteSettings::VALID_DAYS), $tz),
            'expired' => $quote->state() === 'expired',
            'title' => $quote->title !== null && trim($quote->title) !== '' ? self::plain($quote->title) : null,
            'person' => $person !== null ? self::plain($person) : null,
            'lines' => array_map(fn (array $l): array => self::line($l, $content), $included),
            'options' => array_map(fn (array $l): array => self::line($l, $content) + ['chosen' => $l['chosen']], $options),
            'account' => self::account($content),
            'terms' => $content['terms'] !== null ? self::plain($content['terms'], lines: true) : null,
            'accepted' => $accepted ? [
                'name' => $quote->accepted_name !== null ? self::plain($quote->accepted_name) : null,
                'by' => $quote->accepted_by,
                'at' => $quote->accepted_at !== null ? self::date($quote->accepted_at, $tz).', '.PublicBooking::time(CarbonImmutable::instance($quote->accepted_at), $tz) : null,
                'drawn' => $quote->signature_kind === 'drawn' && $quote->signature !== null ? PaperImage::signature($quote->signature) : null,
                'typed' => $quote->signature_kind === 'typed',
                // Como lo muestra su página.
                'mark' => $quote->accepted_hash !== null ? strtoupper(implode(' ', str_split(substr($quote->accepted_hash, 0, 16), 4))) : null,
            ] : null,
            // De la hoja impresa al celular: para aceptarla o preguntar, mientras se pueda.
            'qr' => $url !== null && $quote->waiting() ? 'data:image/png;base64,'.base64_encode(QrImage::png($url, 240)) : null,
        ];
    }

    /**
     * @param  array<string, mixed>  $l
     * @param  Content  $content
     * @return array<string, mixed>
     */
    private static function line(array $l, array $content): array
    {
        $currency = $content['currency'];
        $free = $l['amount'] !== null && BigDecimal::of($l['amount'])->isZero();
        $saved = $l['saved'] !== null && BigDecimal::of($l['saved'])->isPositive();
        $own = $content['taxes'] !== 'none' && $l['tax_rate'] !== null && ($content['tax_rate'] === null || ! BigDecimal::of($l['tax_rate'])->isEqualTo($content['tax_rate']));

        return [
            'name' => self::plain($l['name']),
            'detail' => $l['detail'] !== null ? self::plain($l['detail'], lines: true) : null,
            'quantity' => self::plain(QuoteTexts::quantity($l['quantity'], $l['unit'])),
            'price' => match (true) {
                $l['price'] === null => __('Por definir'), $free && ! $saved => __('Sin costo'), default => QuoteTexts::price($l['price'], $currency),
            },
            'amount' => match (true) {
                $l['amount'] === null => '—', $free => __('Sin costo'), default => QuoteTexts::money($l['amount'], $currency),
            },
            'saved' => ! $saved ? null : ($l['discount_type'] === 'percent' && $l['discount'] !== null
                ? __('Descuento de :percent: :amount menos', ['percent' => QuoteTexts::percent($l['discount']), 'amount' => QuoteTexts::money($l['saved'], $currency)])
                : __('Descuento: :amount menos', ['amount' => QuoteTexts::money($l['saved'], $currency)])),
            // Solo el renglón que no va con el de todos: para que se entienda la cuenta de abajo.
            'tax' => ! $own ? null : (BigDecimal::of($l['tax_rate'])->isZero() ? __('Sin impuesto') : __('Impuesto :rate', ['rate' => QuoteTexts::percent($l['tax_rate'])])),
        ];
    }

    /**
     * La cuenta, en el orden y con las palabras de la página.
     *
     * @param  Content  $content
     * @return array{rows: list<array{0: string, 1: string}>, total: string, note: string|null, plan: list<array{0: string, 1: string}>}
     */
    private static function account(array $content): array
    {
        $cash = fn (string $v): string => QuoteTexts::money($v, $content['currency']);
        $some = fn (string $v): bool => BigDecimal::of($v)->isPositive();
        $added = $content['taxes'] === 'added' && $some($content['tax']);
        $taxes = array_map(fn (array $t): array => [(string) __('Impuestos (:rate)', ['rate' => QuoteTexts::percent($t['rate'])]), $cash($t['amount'])], $content['tax_lines']);

        return [
            'rows' => [...($added ? [[(string) __('Subtotal'), $cash($content['subtotal'])], ...$taxes] : []), ...($some($content['saved']) ? [[(string) __('Te ahorras'), $cash($content['saved'])]] : [])],
            'total' => $cash($content['total']),
            'note' => match (true) {
                $content['taxes'] !== 'included' => null,
                $some($content['tax']) => (string) __('Incluye :amount de impuestos.', ['amount' => $cash($content['tax'])]),
                default => (string) __('Impuestos incluidos.'),
            },
            'plan' => $some($content['deposit']) && $some($content['balance']) ? [[(string) __('Anticipo para empezar'), $cash($content['deposit'])], [(string) __('Lo que queda después'), $cash($content['balance'])]] : [],
        ];
    }

    /** «24 de diciembre de 2026»: un papel se guarda, así que siempre con el año. */
    private static function date(CarbonInterface $at, string $tz): string
    {
        return PublicBooking::es(CarbonImmutable::instance($at)->setTimezone($tz))->isoFormat('D [de] MMMM [de] YYYY');
    }

    /** Sin emojis ni caracteres que la letra del papel no tiene: saldrían como cuadros. */
    private static function plain(string $text, bool $lines = false): string
    {
        $text = (string) preg_replace('/[\x{FE00}-\x{FE0F}\x{200B}-\x{200F}\x{2028}-\x{202F}\x{10000}-\x{10FFFF}]+/u', '', $text);

        return trim((string) preg_replace($lines ? '/[^\S\n]+/u' : '/\s+/u', ' ', $text));
    }
}
