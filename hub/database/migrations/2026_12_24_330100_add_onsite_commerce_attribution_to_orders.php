<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Recomendaciones y banners medidos (0.30.0, revisión de módulos W5; hub/CLAUDE.md §9, paso 5): el tipo de recomendación
 * (`attributed_reco_kind`) o el banner (`attributed_banner_id`) que la persona tocó antes de pagar, dentro de la ventana
 * de atribución por clic. Lo llena OnsiteCommerceAttributor desde AttributeOrder; MoneyGenerated lo cuenta solo si ningún
 * módulo anterior (mensajes, widgets, carritos recuperados…) explica el pedido.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('orders', function (Blueprint $table) {
            $table->string('attributed_reco_kind', 32)->nullable()->after('attributed_widget_variant');
            $table->char('attributed_banner_id', 26)->nullable()->after('attributed_reco_kind');
            $table->index(['workspace_id', 'attributed_banner_id'], 'orders_attributed_banner');
        });
    }

    public function down(): void
    {
        Schema::table('orders', function (Blueprint $table) {
            $table->dropIndex('orders_attributed_banner');
            $table->dropColumn(['attributed_reco_kind', 'attributed_banner_id']);
        });
    }
};
