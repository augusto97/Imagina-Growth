<?php

declare(strict_types=1);

namespace App\Analytics\Semantic;

/**
 * Los montos de un pedido que se guardan en su moneda (descuento, envío, impuestos, reembolso, renglones y costos) en la
 * del negocio (0.76.0), con la tasa que ya se usó para ese pedido: `total_ws ÷ total`. Un pedido sin tasa todavía no suma,
 * igual que en las ventas (`igr:fx:fill-missing` lo completa después).
 */
final class OrderMoney
{
    /**
     * @param  literal-string  $amount  columna u operación, en la moneda del pedido
     * @param  literal-string  $orders  tabla o alias de `orders`
     * @return literal-string
     */
    public static function sql(string $amount, string $orders = 'orders'): string
    {
        // Primero se multiplica: dividir antes perdería decimales en las monedas de montos grandes. Un pedido en cero (100 %
        // de descuento) no dice su tasa: solo cuenta si ya está en la moneda del negocio.
        return "CASE WHEN {$orders}.total > 0 THEN {$amount} * {$orders}.total_ws / {$orders}.total
            WHEN {$orders}.currency = (SELECT w.currency FROM workspaces w WHERE w.id = {$orders}.workspace_id) THEN {$amount} END";
    }
}
