<?php

declare(strict_types=1);

namespace App\Domain\SalesQuotes\Page;

use App\Domain\Bookings\Http\Public\PublicBooking;
use App\Domain\Commerce\Support\OrderActions;
use App\Domain\Contacts\Models\Contact;
use App\Domain\SalesQuotes\Models\SalesQuote;
use App\Support\Money\NumberStyle;
use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;

/**
 * Cómo se escriben para el cliente las cifras, las fechas y lo que cambió en una cotización (0.92.0): lo mismo en la página, en su copia y
 * en los mensajes. Corre en el idioma del negocio (`PublicBooking::run`).
 */
final class QuoteTexts
{
    public static function money(string $amount, string $currency): string
    {
        return OrderActions::money($amount, $currency);
    }

    /** El precio de uno, con sus centavos si los tiene: mil volantes a $85,50. */
    public static function price(string $price, string $currency): string
    {
        $cents = ! BigDecimal::of($price)->isEqualTo(BigDecimal::of($price)->toScale(0, RoundingMode::Down));

        return $cents && in_array(strtoupper($currency), ['COP', 'CLP'], true) ? '$'.NumberStyle::format((float) $price, 2).(strtoupper($currency) !== 'COP' ? ' '.strtoupper($currency) : '') : self::money($price, $currency);
    }

    /** «1.000 unidades», «2,5 m²» o «3». */
    public static function quantity(string $quantity, ?string $unit): string
    {
        $value = BigDecimal::of($quantity)->strippedOfTrailingZeros();

        return trim(NumberStyle::format((float) (string) $value, max(0, $value->getScale())).' '.($unit ?? ''));
    }

    /** «2», «2.5» o «189900»: para un campo que se escribe, sin ceros de más. */
    public static function plain(string $value): string
    {
        return (string) BigDecimal::of($value)->strippedOfTrailingZeros();
    }

    /** «19 %», «7,5 %». */
    public static function percent(string $rate): string
    {
        return self::quantity($rate, null)."\u{A0}%"; // no se parte al final del renglón
    }

    /** Cómo se llama la cotización: su nombre o su número. */
    public static function name(SalesQuote $quote): string
    {
        return $quote->title !== null && $quote->title !== '' ? $quote->title : self::numbered($quote);
    }

    /** «Cotización 1042». Un borrador todavía no tiene número. */
    public static function numbered(SalesQuote $quote): string
    {
        return $quote->number !== null ? (string) __('Cotización :number', ['number' => (string) $quote->number]) : (string) __('Cotización');
    }

    /** Para quién es. Solo el nombre: uno que en realidad es un teléfono o un correo no se muestra, porque el enlace se puede reenviar. */
    public static function person(?Contact $contact): ?string
    {
        $name = $contact?->displayName() ?? '';

        return $name === '' || str_contains($name, '@') || preg_match('/\d[\d\s().-]{5,}\d/', $name) === 1 ? null : $name;
    }

    /** «martes 19 de enero», con el año si no es el de ahora. */
    public static function day(CarbonInterface $at, string $timezone): string
    {
        $local = CarbonImmutable::instance($at)->setTimezone($timezone);
        $day = PublicBooking::day($local, $timezone);

        return $local->year === CarbonImmutable::now($timezone)->year ? $day : (string) __(':day de :year', ['day' => $day, 'year' => $local->year]);
    }

    /** «lunes 4 de enero, 8:00 am». */
    public static function moment(CarbonInterface $at, string $timezone): string
    {
        return self::day($at, $timezone).', '.PublicBooking::time(CarbonImmutable::instance($at), $timezone);
    }

    /** «Vence hoy», «Vence mañana» o «Quedan 5 días». Null si falta más de un mes, porque no apura a nadie. */
    public static function left(CarbonInterface $until, string $timezone): ?string
    {
        $days = (int) CarbonImmutable::now($timezone)->startOfDay()->diffInDays(CarbonImmutable::instance($until)->setTimezone($timezone)->startOfDay());

        return match (true) {
            $days < 0, $days > 31 => null,
            $days === 0 => (string) __('Vence hoy'),
            $days === 1 => (string) __('Vence mañana'),
            default => (string) __('Quedan :count días', ['count' => $days]),
        };
    }

    /**
     * Lo que cambió, en frases cortas (`QuoteContent::changes`).
     *
     * @param  list<array<string, string|null>>  $changes  `what` y, según el caso, `name`, `from` y `to`
     * @return list<string>
     */
    public static function changes(array $changes, string $currency, string $timezone): array
    {
        $cash = fn (?string $v): string => self::money($v ?? '0', $currency);
        $none = fn (?string $v): bool => $v === null || BigDecimal::of($v)->isZero();

        return array_map(function (array $c) use ($cash, $none, $currency, $timezone): string {
            [$from, $to] = [$c['from'] ?? null, $c['to'] ?? null];
            $name = ['name' => $c['name'] ?? ''];

            return (string) match ($c['what'] ?? null) {
                'total' => __('El total pasó de :from a :to.', ['from' => $cash($from), 'to' => $cash($to)]),
                'added' => __('Ahora incluye «:name».', $name),
                'removed' => __('Ya no incluye «:name».', $name),
                'price' => $from === null ? __('«:name» cuesta :to.', $name + ['to' => self::price((string) $to, $currency)])
                    : __('«:name»: el precio pasó de :from a :to.', $name + ['from' => self::price($from, $currency), 'to' => self::price((string) $to, $currency)]),
                'quantity' => __('«:name»: la cantidad pasó de :from a :to.', $name + ['from' => self::quantity((string) $from, null), 'to' => self::quantity((string) $to, null)]),
                'discount' => match (true) {
                    $none($to) => __('«:name» ya no tiene descuento.', $name),
                    $none($from) => __('«:name» ahora tiene un descuento de :to.', $name + ['to' => $cash($to)]),
                    default => __('«:name»: el descuento pasó de :from a :to.', $name + ['from' => $cash($from), 'to' => $cash($to)]),
                },
                'text' => $from !== null && $to !== null ? __('«:from» ahora es «:to».', ['from' => $from, 'to' => $to]) : __('Cambió la descripción de «:name».', $name),
                'optional' => $to === '1' ? __('«:name» ahora es opcional.', $name) : __('«:name» ya no es opcional: va incluido.', $name),
                'taxes' => __('Cambiaron los impuestos.'),
                'deposit' => match (true) {
                    $none($to) => __('Ya no pide anticipo.'),
                    $none($from) => __('Ahora pide un anticipo de :to.', ['to' => $cash($to)]),
                    default => __('El anticipo pasó de :from a :to.', ['from' => $cash($from), 'to' => $cash($to)]),
                },
                'terms' => __('Cambiaron las condiciones.'),
                'title' => $to !== null ? __('Ahora se llama «:to».', ['to' => $to]) : __('Cambió el nombre de la cotización.'),
                'valid_until' => $to !== null ? __('Ahora vale hasta el :day.', ['day' => self::day(CarbonImmutable::parse($to, $timezone), $timezone)]) : __('Cambió hasta cuándo vale.'),
                default => __('Cambió un detalle.'),
            };
        }, $changes);
    }
}
