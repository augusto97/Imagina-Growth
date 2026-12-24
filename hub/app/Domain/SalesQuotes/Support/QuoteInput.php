<?php

declare(strict_types=1);

namespace App\Domain\SalesQuotes\Support;

use App\Domain\Bookings\Models\BookingService;
use App\Domain\Commerce\Models\Product;
use App\Domain\SalesQuotes\Models\SalesQuote;
use App\Domain\SalesQuotes\Models\SalesQuoteItem;
use App\Domain\SalesQuotes\Totals\QuoteLine;
use App\Domain\SalesQuotes\Totals\QuoteTerms;
use App\Domain\SalesQuotes\Totals\QuoteTotals;
use App\Support\Ids\PrefixedId;
use App\Support\Money\Decimal;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * Lo que alguien escribió para una cotización (0.92.0, docs/diseno/venta-en-el-chat.md §2.1), ya revisado. **La única puerta**: el panel,
 * la API y el agente entran por aquí, con los mismos topes y los mismos mensajes. Lo que falte se completa antes con
 * `QuoteSettings::start` si es nueva o con `QuoteInput::of` si ya existe: `QuoteInput::from($data + QuoteInput::of($quote))`.
 *
 * Un renglón puede venir sin precio (así lo deja la IA cuando no está en el catálogo): se guarda, pero no se puede mandar.
 *
 * @phpstan-type Line array{id: string|null, name: string, detail: string|null, unit: string|null, quantity: string, price: string|null, discount_type: 'percent'|'amount', discount: string|null, tax_rate: string|null, optional: bool, chosen: bool, source: string, product_id: string|null, service_id: string|null}
 */
final readonly class QuoteInput
{
    public const MAX_LINES = 100;

    /** Un año: más allá, los precios ya no son los mismos. */
    public const MAX_VALID_DAYS = 365;

    public const MAX_TERMS = 4000;

    /**
     * @param  list<Line>  $lines
     * @param  int|null  $validDays  cuántos días vale desde que se manda
     * @param  string|null  $validUntil  o hasta qué día (`2027-01-08`), en la fecha del negocio; gana si vienen los dos
     */
    private function __construct(
        public ?string $title,
        public array $lines,
        public string $taxes,
        public ?string $taxRate,
        public string $depositType,
        public ?string $deposit,
        public ?string $terms,
        public ?int $validDays,
        public ?string $validUntil,
        public bool $verify,
    ) {}

    /**
     * @param  array<string, mixed>  $data
     *
     * @throws ValidationException con el campo de cada problema (`lines.2.price`)
     */
    public static function from(array $data): self
    {
        $validator = Validator::make($data, self::rules(), self::messages());
        $validator->after(function ($v) use ($data): void {
            foreach (is_array($data['lines'] ?? null) ? $data['lines'] : [] as $i => $line) {
                if (is_array($line) && ($line['discount_type'] ?? 'percent') === 'percent' && is_numeric($line['discount'] ?? null) && (float) $line['discount'] > 100) {
                    $v->errors()->add("lines.{$i}.discount", __('Un descuento no puede pasar del 100 %.'));
                }
            }
            if (($data['deposit_type'] ?? 'none') === 'percent' && is_numeric($data['deposit'] ?? null) && ((float) $data['deposit'] < 1 || (float) $data['deposit'] > 100)) {
                $v->errors()->add('deposit', __('El anticipo va del 1 al 100 %.'));
            }
        });
        $data = $validator->validate();
        $taxes = (string) ($data['taxes'] ?? 'none');
        $deposit = (string) ($data['deposit_type'] ?? 'none');

        return new self(
            title: self::text($data['title'] ?? null),
            lines: array_map(self::line(...), array_values((array) ($data['lines'] ?? []))),
            taxes: $taxes,
            taxRate: $taxes !== 'none' ? self::decimal($data['tax_rate'] ?? null) : null,
            depositType: $deposit,
            deposit: $deposit !== 'none' ? self::decimal($data['deposit'] ?? null) : null,
            terms: self::text($data['terms'] ?? null),
            validDays: isset($data['valid_days']) ? (int) $data['valid_days'] : null,
            validUntil: isset($data['valid_until']) ? (string) $data['valid_until'] : null,
            verify: (bool) ($data['verify'] ?? false),
        );
    }

    /**
     * Lo que ya tiene una cotización, en la misma forma: para cambiar una parte sin tocar lo demás.
     *
     * @return array<string, mixed>
     */
    public static function of(SalesQuote $quote): array
    {
        return [
            'title' => $quote->title,
            'lines' => array_values($quote->items->map(fn (SalesQuoteItem $i): array => [
                'id' => $i->publicId(), 'name' => $i->name, 'detail' => $i->detail, 'unit' => $i->unit, 'quantity' => $i->quantity, 'price' => $i->price,
                'discount_type' => $i->discount_type, 'discount' => $i->discount, 'tax_rate' => $i->tax_rate, 'optional' => $i->optional, 'chosen' => $i->chosen, 'source' => $i->source,
                'product_id' => $i->product_id !== null ? PrefixedId::encode(Product::ID_PREFIX, $i->product_id) : null,
                'service_id' => $i->booking_service_id !== null ? PrefixedId::encode(BookingService::ID_PREFIX, $i->booking_service_id) : null,
            ])->all()),
            'taxes' => $quote->taxes, 'tax_rate' => $quote->tax_rate, 'deposit_type' => $quote->deposit_type, 'deposit' => $quote->deposit_value, 'terms' => $quote->terms,
            'valid_days' => $quote->valid_until === null ? $quote->valid_days : null, 'valid_until' => $quote->valid_until?->toDateString(), 'verify' => $quote->verify,
        ];
    }

    /**
     * Otra vez como datos, ya limpios: lo que se guarda mientras el equipo o el cliente deciden (`Chat\QuoteRunner`).
     *
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return ['title' => $this->title, 'lines' => $this->lines, 'taxes' => $this->taxes, 'tax_rate' => $this->taxRate, 'deposit_type' => $this->depositType, 'deposit' => $this->deposit,
            'terms' => $this->terms, 'valid_days' => $this->validDays, 'valid_until' => $this->validUntil, 'verify' => $this->verify];
    }

    /** Cuánto suma en esa moneda, antes de guardarla. */
    public function totals(string $currency): QuoteTotals
    {
        return QuoteTotals::of(array_map(fn (array $l): QuoteLine => new QuoteLine($l['quantity'], $l['price'], $l['discount_type'], $l['discount'], $l['tax_rate'], $l['optional'], $l['chosen']), $this->lines),
            new QuoteTerms($currency, $this->taxes, $this->taxRate, $this->depositType, $this->deposit));
    }

    /** @return array<string, list<mixed>> */
    public static function rules(): array
    {
        return [
            'title' => ['nullable', 'string', 'max:120'],
            'lines' => ['present', 'array', 'max:'.self::MAX_LINES],
            'lines.*' => ['array'],
            'lines.*.id' => ['nullable', 'string', 'max:40'],
            'lines.*.name' => ['required', 'string', 'max:200'],
            'lines.*.detail' => ['nullable', 'string', 'max:1000'],
            'lines.*.unit' => ['nullable', 'string', 'max:20'],
            'lines.*.quantity' => ['required', 'numeric', 'decimal:0,3', 'min:0.001', 'max:'.QuoteLine::MAX_QUANTITY],
            'lines.*.price' => ['nullable', 'numeric', 'decimal:0,2', 'min:0', 'max:'.QuoteLine::MAX_PRICE],
            'lines.*.discount_type' => ['nullable', Rule::in(QuoteLine::DISCOUNTS)],
            'lines.*.discount' => ['nullable', 'numeric', 'decimal:0,2', 'min:0', 'max:'.QuoteLine::MAX_PRICE],
            'lines.*.tax_rate' => ['nullable', 'numeric', 'decimal:0,2', 'between:0,100'],
            'lines.*.optional' => ['nullable', 'boolean'],
            'lines.*.chosen' => ['nullable', 'boolean'],
            'lines.*.source' => ['nullable', Rule::in(SalesQuoteItem::SOURCES)],
            'lines.*.product_id' => ['nullable', 'string', 'max:40'],
            'lines.*.service_id' => ['nullable', 'string', 'max:40'],
            'taxes' => ['nullable', Rule::in(QuoteTerms::TAXES)],
            'tax_rate' => ['nullable', 'required_if:taxes,added', 'numeric', 'decimal:0,2', 'between:0,100'],
            'deposit_type' => ['nullable', Rule::in(QuoteTerms::DEPOSITS)],
            'deposit' => ['nullable', 'required_if:deposit_type,percent,amount', 'numeric', 'decimal:0,2', 'min:0.01', 'max:'.QuoteLine::MAX_PRICE],
            'terms' => ['nullable', 'string', 'max:'.self::MAX_TERMS],
            'valid_days' => ['nullable', 'integer', 'between:1,'.self::MAX_VALID_DAYS],
            'valid_until' => ['nullable', 'date_format:Y-m-d', 'before_or_equal:'.now()->addDays(self::MAX_VALID_DAYS + 1)->toDateString()],
            'verify' => ['nullable', 'boolean'],
        ];
    }

    /** @return array<string, string> */
    public static function messages(): array
    {
        return [
            'title' => __('El nombre puede tener hasta 120 letras.'),
            'lines' => __('Una cotización puede tener hasta :max renglones.', ['max' => self::MAX_LINES]),
            'lines.*.name.required' => __('Escribe qué es.'),
            'lines.*.name' => __('Puede tener hasta 200 letras; lo demás va en el detalle.'),
            'lines.*.detail' => __('El detalle puede tener hasta 1.000 letras.'),
            'lines.*.unit' => __('La unidad puede tener hasta 20 letras.'),
            'lines.*.quantity' => __('Escribe una cantidad mayor que cero, con tres decimales como máximo.'),
            'lines.*.price' => __('Escribe el precio, con dos decimales como máximo.'),
            'lines.*.discount' => __('Escribe el descuento, con dos decimales como máximo.'),
            'lines.*.tax_rate' => __('El impuesto va de 0 a 100 %.'),
            'tax_rate.required_if' => __('Escribe el porcentaje del impuesto que se suma.'),
            'tax_rate' => __('El impuesto va de 0 a 100 %.'),
            'deposit.required_if' => __('Escribe de cuánto es el anticipo.'),
            'deposit' => __('Escribe el anticipo, con dos decimales como máximo.'),
            'terms' => __('Las condiciones pueden tener hasta 4.000 letras.'),
            'valid_days' => __('Puede valer entre 1 y :max días.', ['max' => self::MAX_VALID_DAYS]),
            'valid_until' => __('Elige hasta qué día vale: entre hoy y dentro de un año.'),
        ];
    }

    /**
     * @param  array<string, mixed>  $l
     * @return Line
     */
    private static function line(array $l): array
    {
        $optional = (bool) ($l['optional'] ?? false);
        $discount = self::decimal($l['discount'] ?? null);

        return [
            'id' => self::text($l['id'] ?? null),
            'name' => self::text($l['name']) ?? '—',
            'detail' => self::text($l['detail'] ?? null),
            'unit' => self::text($l['unit'] ?? null),
            'quantity' => Decimal::of((string) $l['quantity'], 3),
            'price' => self::decimal($l['price'] ?? null),
            'discount_type' => ($l['discount_type'] ?? null) === 'amount' ? 'amount' : 'percent',
            'discount' => $discount !== null && (float) $discount > 0 ? $discount : null,
            'tax_rate' => self::decimal($l['tax_rate'] ?? null),
            'optional' => $optional,
            'chosen' => $optional && (bool) ($l['chosen'] ?? false),
            'source' => (string) ($l['source'] ?? 'hand'),
            'product_id' => self::text($l['product_id'] ?? null),
            'service_id' => self::text($l['service_id'] ?? null),
        ];
    }

    private static function decimal(mixed $value): ?string
    {
        return is_string($value) && $value !== '' || is_int($value) || is_float($value) ? Decimal::of($value) : null;
    }

    private static function text(mixed $value): ?string
    {
        return is_string($value) && trim($value) !== '' ? trim($value) : null;
    }
}
