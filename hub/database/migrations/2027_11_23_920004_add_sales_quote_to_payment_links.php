<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * De qué cotización es un cobro (0.92.0, docs/diseno/venta-en-el-chat.md §2.3): el anticipo, todo o lo que faltaba. Y de qué versión: pagar es
 * aceptar esa, y si el negocio la cambió mientras el pago venía en camino, la nueva no queda aceptada sola.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('payment_links', function (Blueprint $table) {
            $table->char('sales_quote_id', 26)->nullable()->after('package_purchase_id');
            $table->unsignedSmallInteger('sales_quote_version')->nullable()->after('sales_quote_id');
            $table->index(['workspace_id', 'sales_quote_id'], 'payment_links_sales_quote');
        });
    }

    public function down(): void
    {
        Schema::table('payment_links', function (Blueprint $table) {
            $table->dropIndex('payment_links_sales_quote');
            $table->dropColumn(['sales_quote_id', 'sales_quote_version']);
        });
    }
};
