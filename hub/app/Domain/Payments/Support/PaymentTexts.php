<?php

declare(strict_types=1);

namespace App\Domain\Payments\Support;

use App\Domain\Payments\Models\PaymentAccount;
use App\Domain\Payments\Models\PaymentLink;

/**
 * Los nombres que ve el equipo (0.51.0): la pasarela y el medio con que pagó el cliente, en palabras y no en el código que
 * devuelve Mercado Pago (`payment_type_id` o `payment_method_id`) o Wompi (`payment_method_type`).
 */
final class PaymentTexts
{
    private const METHODS = [
        'pse' => 'PSE',
        'nequi' => 'Nequi',
        'daviplata' => 'Daviplata',
        'bancolombia_transfer' => 'Bancolombia',
        'bancolombia_collect' => 'Bancolombia (corresponsal)',
        'bancolombia_qr' => 'QR Bancolombia',
        'bancolombia' => 'Bancolombia',
        'card' => 'tarjeta',
        'credit_card' => 'tarjeta de crédito',
        'debit_card' => 'tarjeta débito',
        'prepaid_card' => 'tarjeta prepago',
        'visa' => 'tarjeta Visa',
        'master' => 'tarjeta Mastercard',
        'amex' => 'tarjeta American Express',
        'account_money' => 'dinero en Mercado Pago',
        'digital_wallet' => 'billetera digital',
        'efecty' => 'Efecty',
        'oxxo' => 'OXXO',
        'spei' => 'transferencia SPEI',
        'ticket' => 'pago en efectivo',
        'atm' => 'cajero',
        'bank_transfer' => 'transferencia',
        'pcol' => 'Puntos Colombia',
        // Lo que se paga en el negocio (0.82.0).
        'cash' => 'efectivo',
        'transfer' => 'transferencia',
        'card_reader' => 'datáfono',
        'other' => 'otro medio',
    ];

    /** Con qué se paga en el negocio (0.82.0): lo elige quien lo registra. */
    public const MANUAL_METHODS = ['cash', 'transfer', 'card_reader', 'other'];

    public static function provider(string $provider): string
    {
        return match ($provider) {
            PaymentAccount::MERCADO_PAGO => 'Mercado Pago',
            PaymentAccount::WOMPI => 'Wompi',
            PaymentLink::MANUAL => __('En el negocio'),
            PaymentLink::BANK => __('Transferencia'),
            default => $provider,
        };
    }

    /** Qué falta para cobrar en línea: conectar una pasarela que sirva en esa moneda o, si no hay ninguna, decirlo (0.81.0). */
    public static function connectFirst(string $currency): string
    {
        $names = array_map(self::provider(...), Gateways::forCurrency($currency));

        return $names === []
            ? __('Todavía no hay una pasarela que cobre en :currency: los enlaces de pago no están disponibles para tu negocio.', ['currency' => strtoupper($currency)])
            : __('Conecta :providers en Conexiones → Cobros para mandar enlaces de pago.', ['providers' => implode(' '.__('o').' ', $names)]);
    }

    public static function method(string $code): string
    {
        $key = strtolower(trim($code));

        return __(self::METHODS[$key] ?? str_replace('_', ' ', $key));
    }
}
