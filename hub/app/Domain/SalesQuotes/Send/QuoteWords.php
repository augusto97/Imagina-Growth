<?php

declare(strict_types=1);

namespace App\Domain\SalesQuotes\Send;

use App\Domain\Contacts\Models\Contact;
use App\Domain\SalesQuotes\Models\SalesQuote;
use App\Domain\SalesQuotes\Models\SalesQuoteEvent;
use App\Domain\SalesQuotes\Page\QuoteTexts;
use App\Domain\SalesQuotes\QuoteDesk;
use App\Domain\SalesQuotes\Support\QuoteLink;
use App\Domain\SalesQuotes\Support\QuoteSettings;
use App\Domain\Templates\Support\BrandedMail;
use App\Domain\Workspaces\Models\Workspace;
use Carbon\CarbonImmutable;

/**
 * Lo que dice el mensaje con el que se manda o se recuerda una cotización (0.92.0, docs/diseno/venta-en-el-chat.md §2.2). Es una propuesta: quien la
 * manda la puede cambiar. Lleva los datos de hoy (cuánto y hasta cuándo) y dice si es la primera vez o si cambió. Corre en el idioma del negocio.
 */
final class QuoteWords
{
    /** Lo más largo que se puede escribir: con el enlace cabe en un mensaje de cualquier canal. */
    public const MAX = 700;

    /** @param 'send'|'remind' $for */
    public static function message(Workspace $ws, SalesQuote $quote, Contact $contact, string $for): string
    {
        $tz = QuoteDesk::timezoneOf($ws);
        $until = self::until($quote, $tz);
        // De un contacto que se guardó con su teléfono de nombre no se repite el número.
        $name = QuoteTexts::person($contact) !== null ? trim((string) $contact->first_name) : '';
        $title = $quote->title !== null ? trim($quote->title) : '';
        $with = ['what' => $title, 'total' => QuoteTexts::money($quote->total, $quote->currency)];
        $say = (string) match (true) {
            $for === 'remind' && $quote->first_viewed_at !== null => $title !== '' ? __('¿Qué te pareció la cotización de :what por :total?', $with) : __('¿Qué te pareció la cotización por :total?', $with),
            $for === 'remind' => $title !== '' ? __('¿Pudiste ver la cotización de :what por :total?', $with) : __('¿Pudiste ver la cotización por :total?', $with),
            self::changedSinceSent($quote) => $title !== '' ? __('Actualicé la cotización de :what: ahora son :total.', $with) : __('Actualicé tu cotización: ahora son :total.', $with),
            default => $title !== '' ? __('Te comparto la cotización de :what por :total.', $with) : __('Te comparto tu cotización por :total.', $with),
        };

        return implode(' ', array_filter([
            $name !== '' ? (string) __('Hola, :name.', ['name' => $name]) : (string) __('Hola.'),
            $say,
            self::untilWords($until, $tz, $for),
            $for === 'remind' && $quote->first_viewed_at !== null ? (string) __('Si tienes alguna duda, dime y la resolvemos.') : null,
        ]));
    }

    public static function subject(SalesQuote $quote): string
    {
        return $quote->title !== null && trim($quote->title) !== '' ? (string) __('Tu cotización: :what', ['what' => trim($quote->title)]) : (string) __('Tu cotización está lista');
    }

    /**
     * El correo con la marca del negocio: lo que se escribió, cuánto es y hasta cuándo, y un botón.
     *
     * @param  string  $color  el de la plataforma o la agencia, si el negocio no tiene el suyo
     * @return array{subject: string, text: string, html: string}
     */
    public static function mail(Workspace $ws, string $color, SalesQuote $quote, string $text): array
    {
        $tz = QuoteDesk::timezoneOf($ws);
        $url = QuoteLink::url($ws, $quote);
        $total = QuoteTexts::money($quote->total, $quote->currency);
        $until = (string) __('Vale hasta el :day.', ['day' => QuoteTexts::day(self::until($quote, $tz), $tz)]);
        $subject = self::subject($quote);
        $sum = '<p style="margin:0 0 4px;font-size:26px;line-height:1.25;font-weight:700">'.e($total).'</p><p style="margin:0;font-size:14px;line-height:1.5;color:#4B5563">'.e($until).'</p>';

        return [
            'subject' => $subject,
            'text' => $text."\n\n".QuoteTexts::name($quote).': '.$total.'. '.$until."\n".$url,
            'html' => BrandedMail::frame($ws, $color, $subject, BrandedMail::paragraph($text).$sum, (string) __('Ver la cotización'), $url, (string) __('Ahí ves cada detalle, la aceptas o haces una pregunta.')),
        ];
    }

    /** Hasta cuándo vale si se manda ahora. */
    private static function until(SalesQuote $quote, string $tz): CarbonImmutable
    {
        return $quote->valid_until !== null ? CarbonImmutable::parse($quote->valid_until->toDateString(), $tz)->endOfDay()
            : CarbonImmutable::now($tz)->addDays($quote->valid_days ?? QuoteSettings::VALID_DAYS)->endOfDay();
    }

    /** @param 'send'|'remind' $for */
    private static function untilWords(CarbonImmutable $until, string $tz, string $for): string
    {
        $days = (int) CarbonImmutable::now($tz)->startOfDay()->diffInDays($until->startOfDay());

        return (string) match (true) {
            $days <= 0 => $for === 'remind' ? __('Vence hoy.') : __('Vale hasta hoy.'),
            $days === 1 => $for === 'remind' ? __('Vence mañana.') : __('Vale hasta mañana.'),
            default => __('Vale hasta el :day.', ['day' => QuoteTexts::day($until, $tz)]),
        };
    }

    /** ¿La persona tiene una versión anterior a la de hoy? */
    private static function changedSinceSent(SalesQuote $quote): bool
    {
        return $quote->sent_at !== null && (int) SalesQuoteEvent::query()->where('quote_id', $quote->id)->where('kind', 'sent')->max('version') < $quote->version;
    }
}
