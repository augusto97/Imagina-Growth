<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Ventas que se quedaron en los chats (0.50.0, competencia-funciones-2026-12.md, modulos.md M11).
 *
 * `conversations.purchase_intent_at`: la última vez que el cliente escribió con intención de compra (lo deja
 * `ClassifyInboundMessage`). Los chats que ya estaban marcados como compra se llenan con su último mensaje entrante.
 *
 * `chat_recoveries`: cada mensaje para recuperar una venta que se quedó (desde «Escribirles uno por uno» de la lista),
 * con la causa y el valor estimado, para contar lo que se recuperó. Sin datos personales.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('conversations', function (Blueprint $table) {
            $table->timestamp('purchase_intent_at')->nullable()->after('intent_confidence');
            $table->index(['workspace_id', 'purchase_intent_at'], 'conversations_ws_purchase_idx');
        });

        DB::table('conversations')->where('intent', 'purchase')
            ->where(fn ($q) => $q->whereNull('intent_confidence')->orWhere('intent_confidence', '>=', 0.6))
            ->update(['purchase_intent_at' => DB::raw('COALESCE(last_inbound_at, updated_at)')]);

        Schema::create('chat_recoveries', function (Blueprint $table) {
            $table->char('id', 26)->primary();
            $table->char('workspace_id', 26);
            $table->char('contact_id', 26);
            $table->char('conversation_id', 26)->nullable();
            $table->string('cause', 20);
            $table->decimal('value_ws', 14, 2)->nullable();      // el valor estimado al escribirle
            $table->string('channel', 12)->nullable();
            $table->char('message_id', 26)->nullable();
            $table->char('user_id', 26)->nullable();
            $table->timestamp('sent_at');
            $table->timestamps();
            $table->index(['workspace_id', 'sent_at'], 'chat_recoveries_ws_sent_idx');
            $table->index(['workspace_id', 'contact_id'], 'chat_recoveries_ws_contact_idx');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('chat_recoveries');
        Schema::table('conversations', function (Blueprint $table) {
            $table->dropIndex('conversations_ws_purchase_idx');
            $table->dropColumn('purchase_intent_at');
        });
    }
};
