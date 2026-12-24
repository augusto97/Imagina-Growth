<?php

declare(strict_types=1);

namespace App\Domain\SalesQuotes\Support;

use App\Domain\SalesQuotes\Models\SalesQuote;
use App\Domain\SalesQuotes\Totals\QuoteTerms;
use App\Domain\Workspaces\Models\Workspace;
use App\Support\Money\Decimal;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * Los ajustes de las cotizaciones, en `workspaces.settings.sales_quotes` (0.92.0, docs/diseno/venta-en-el-chat.md §2.1): lo que se elige
 * una sola vez. Hasta cuándo vale y el anticipo no están aquí: se recuerdan de la última que se mandó. Las condiciones también, si el negocio no
 * escribió aquí las suyas.
 */
final class QuoteSettings
{
    /** 15 días si no se ha mandado ninguna. */
    public const VALID_DAYS = 15;

    /** @return array{taxes: string, tax_rate: string|null, first_number: int, verify: bool, win_on_accept: bool, pay_by_hand: string|null, terms: string|null} */
    public static function defaults(): array
    {
        return [
            'taxes' => 'none',
            'tax_rate' => null,
            'first_number' => 1,       // para seguir la cuenta que ya llevaban
            'verify' => false,         // pedirle un código antes de aceptar
            'win_on_accept' => false,  // el lead queda ganado al aceptarla, sin esperar el pago
            'pay_by_hand' => null,     // cómo pagar cuando no hay pasarela, escrito por el negocio
            'terms' => null,           // las condiciones con las que empiezan todas; sin ellas, las de la última
        ];
    }

    /** @return array{taxes: string, tax_rate: string|null, first_number: int, verify: bool, win_on_accept: bool, pay_by_hand: string|null, terms: string|null} */
    public static function for(Workspace $workspace): array
    {
        $saved = (array) (($workspace->settings ?? [])['sales_quotes'] ?? []);

        return array_replace(self::defaults(), array_intersect_key($saved, self::defaults()));
    }

    /** @return array<string, list<mixed>> */
    public static function rules(): array
    {
        return [
            'taxes' => ['sometimes', Rule::in(QuoteTerms::TAXES)],
            'tax_rate' => ['sometimes', 'nullable', 'required_if:taxes,added', 'numeric', 'decimal:0,2', 'between:0,100'],
            'first_number' => ['sometimes', 'integer', 'between:1,99999999'],
            'verify' => ['sometimes', 'boolean'],
            'win_on_accept' => ['sometimes', 'boolean'],
            'pay_by_hand' => ['sometimes', 'nullable', 'string', 'max:1000'],
            'terms' => ['sometimes', 'nullable', 'string', 'max:'.QuoteInput::MAX_TERMS],
        ];
    }

    /** @return array<string, string> */
    public static function messages(): array
    {
        return [
            'tax_rate.required_if' => __('Escribe cuánto es el impuesto.'),
            'tax_rate' => __('El impuesto va de 0 a 100 %.'),
            'first_number' => __('Escribe un número entre 1 y 99.999.999.'),
            'pay_by_hand' => __('Puede tener hasta 1.000 letras.'),
            'terms' => __('Las condiciones pueden tener hasta 4.000 letras.'),
        ];
    }

    /** @param array<string, mixed> $values */
    public static function save(Workspace $workspace, array $values): void
    {
        DB::transaction(function () use ($workspace, $values): void {
            $locked = Workspace::query()->lockForUpdate()->findOrFail($workspace->id); // otros módulos escriben en el mismo JSON
            $settings = (array) ($locked->settings ?? []);
            $new = array_replace(self::for($locked), array_intersect_key($values, self::defaults()));
            $new['tax_rate'] = is_numeric($new['tax_rate']) ? Decimal::of((string) $new['tax_rate']) : null;
            // Con lo que ya había: quien solo cambia cómo van los impuestos no manda cuánto son.
            if ($new['taxes'] === 'added' && $new['tax_rate'] === null) {
                throw ValidationException::withMessages(['tax_rate' => __('Escribe cuánto es el impuesto.')]);
            }
            $settings['sales_quotes'] = $new;
            $locked->forceFill(['settings' => $settings])->save();
            $workspace->setRawAttributes($locked->getAttributes(), true);
        });
    }

    /**
     * Con qué empieza una cotización nueva, en la forma que pide `QuoteInput`.
     *
     * @return array{taxes: string, tax_rate: string|null, deposit_type: string, deposit: string|null, terms: string|null, valid_days: int, verify: bool}
     */
    public static function start(Workspace $workspace): array
    {
        $settings = self::for($workspace);
        // Sin la de alguien que se borró, que ya no tiene sus textos.
        $last = SalesQuote::query()->whereNotNull('number')->whereNotNull('contact_id')->orderByDesc('number')->first(['id', 'workspace_id', 'deposit_type', 'deposit_value', 'terms', 'valid_days']);

        return [
            'taxes' => $settings['taxes'],
            'tax_rate' => $settings['tax_rate'],
            'deposit_type' => $last->deposit_type ?? 'none',
            'deposit' => $last?->deposit_value,
            'terms' => $settings['terms'] ?? $last?->terms,
            'valid_days' => $last->valid_days ?? self::VALID_DAYS,
            'verify' => $settings['verify'],
        ];
    }
}
