<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * 0.41.0 «Embudo para todos» (modulos.md M18): un lead abierto pasa solo a ganado cuando la persona paga un pedido en la
 * tienda. `leads.won_order_id` guarda ese pedido: la venta ya cuenta como pedido en «Dinero generado» y no se suma otra
 * vez como lead, ni se manda la conversión offline (la compra ya salió a los anuncios). `lead_settings.win_on_order` es
 * el interruptor de Leads → Ajustes (encendido de fábrica).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('leads', function (Blueprint $table) {
            $table->char('won_order_id', 26)->nullable()->after('won_at');
            $table->index(['workspace_id', 'won_order_id']);
        });
        Schema::table('lead_settings', function (Blueprint $table) {
            $table->boolean('win_on_order')->default(true)->after('chat_leads');
        });
    }

    public function down(): void
    {
        Schema::table('leads', function (Blueprint $table) {
            $table->dropIndex(['workspace_id', 'won_order_id']);
            $table->dropColumn('won_order_id');
        });
        Schema::table('lead_settings', function (Blueprint $table) {
            $table->dropColumn('win_on_order');
        });
    }
};
