<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Auditoría de rendimiento (docs/rendimiento.md): índices para las consultas de cada pantalla que hoy recorren la tabla
 * del espacio de trabajo.
 *
 * - `contacts (workspace_id, merged_into_id)`: los contactos que quedaron unidos a otro (perfil, fusiones, listas).
 * - `conversations (workspace_id, contact_id, last_message_at)`: el chat de una persona (perfil, leads, «Hoy»).
 * - `conversations (workspace_id, status, awaiting_since)`: quién espera respuesta (Inicio y bandeja).
 * - `conversations (workspace_id, last_inbound_at)` y `(workspace_id, created_at)`: los chats de un periodo.
 * - `carts (workspace_id, recovered_order_id)` y `(workspace_id, order_id)`: el carrito de los pedidos de un periodo
 *   («Dinero generado» busca solo esos, no todos los carritos).
 * - `ai_agent_turns (workspace_id, cart_id)`: el último turno de la IA con cada carrito.
 * - `conversation_events.message_id`: columna virtual con el `data.message` (el ID público del mensaje), con el índice
 *   `(workspace_id, message_id)`; quién escribió cada mensaje se busca por aquí y no leyendo el JSON de cada fila.
 *   `LEFT(…, 64)`: un `data.message` más largo (nunca un ID, que mide 30) no rompe el índice.
 *
 * En MariaDB la columna virtual se agrega sin copiar la tabla y los índices se construyen en línea.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('contacts', function (Blueprint $table) {
            $table->index(['workspace_id', 'merged_into_id'], 'contacts_ws_merged_into');
        });
        Schema::table('conversations', function (Blueprint $table) {
            $table->index(['workspace_id', 'contact_id', 'last_message_at'], 'conversations_ws_contact_last');
            $table->index(['workspace_id', 'status', 'awaiting_since'], 'conversations_ws_status_awaiting');
            $table->index(['workspace_id', 'last_inbound_at'], 'conversations_ws_last_inbound');
            $table->index(['workspace_id', 'created_at'], 'conversations_ws_created');
        });
        Schema::table('carts', function (Blueprint $table) {
            $table->index(['workspace_id', 'recovered_order_id'], 'carts_ws_recovered_order');
            $table->index(['workspace_id', 'order_id'], 'carts_ws_order');
        });
        Schema::table('ai_agent_turns', function (Blueprint $table) {
            $table->index(['workspace_id', 'cart_id'], 'ai_agent_turns_ws_cart');
        });
        Schema::table('conversation_events', function (Blueprint $table) {
            $table->string('message_id', 64)->collation('utf8mb4_bin')->nullable()
                ->virtualAs("LEFT(JSON_UNQUOTE(JSON_EXTRACT(`data`, '$.message')), 64)")->after('data');
            $table->index(['workspace_id', 'message_id'], 'conversation_events_ws_message');
        });
    }

    public function down(): void
    {
        Schema::table('conversation_events', function (Blueprint $table) {
            $table->dropIndex('conversation_events_ws_message');
            $table->dropColumn('message_id');
        });
        Schema::table('ai_agent_turns', function (Blueprint $table) {
            $table->dropIndex('ai_agent_turns_ws_cart');
        });
        Schema::table('carts', function (Blueprint $table) {
            $table->dropIndex('carts_ws_recovered_order');
            $table->dropIndex('carts_ws_order');
        });
        Schema::table('conversations', function (Blueprint $table) {
            $table->dropIndex('conversations_ws_contact_last');
            $table->dropIndex('conversations_ws_status_awaiting');
            $table->dropIndex('conversations_ws_last_inbound');
            $table->dropIndex('conversations_ws_created');
        });
        Schema::table('contacts', function (Blueprint $table) {
            $table->dropIndex('contacts_ws_merged_into');
        });
    }
};
