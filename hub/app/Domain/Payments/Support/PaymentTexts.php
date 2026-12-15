<?php

declare(strict_types=1);

namespace App\Domain\Payments\Support;

use App\Domain\Payments\Models\PaymentAccount;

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
        'account_money' => 'dinero en Mercado Pago',
        'digital_wallet' => 'billetera digital',
        'efecty' => 'Efecty',
        'oxxo' => 'OXXO',
        'spei' => 'transferencia SPEI',
        'ticket' => 'pago en efectivo',
        'atm' => 'cajero',
        'bank_transfer' => 'transferencia',
        'pcol' => 'Puntos Colombia',
    ];

    public static function provider(string $provider): string
    {
        return match ($provider) {
            PaymentAccount::MERCADO_PAGO => 'Mercado Pago',
            PaymentAccount::WOMPI => 'Wompi',
            default => $provider,
        };
    }

    public static function method(string $code): string
    {
        $key = strtolower(trim($code));

        return __(self::METHODS[$key] ?? str_replace('_', ' ', $key));
    }
}
