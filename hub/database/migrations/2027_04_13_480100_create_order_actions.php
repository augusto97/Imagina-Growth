<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Pedidos desde el chat (0.48.0, competencia-funciones-2026-12.md, modulos.md M11).
 *
 * `order_actions`: lo que el equipo, el agente con IA o la contraentrega piden hacer con un pedido de WooCommerce y que
 * el cliente confirma con un botón en el chat antes de que el sitio lo haga (`kind`: `cancel`, `address` o `prepay`, la
 * contraentrega que pasa a pago anticipado). `status`: asked → done | declined | expired | failed | withdrawn, y en el
 * pago anticipado asked → link_sent → paid | reverted. `payload` (cifrado) guarda la dirección nueva o el descuento y se
 * borra al terminar; `discount` y `total` quedan para las cifras. Sin datos personales en claro.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('order_actions', function (Blueprint $table) {
            $table->char('id', 26)->primary();
            $table->char('workspace_id', 26);
            $table->char('order_id', 26);
            $table->char('contact_id', 26)->nullable();
            $table->char('conversation_id', 26)->nullable();
            $table->string('kind', 12);
            $table->string('status', 12)->default('asked');
            $table->string('requested_by', 40);            // usr_… | ai | auto
            $table->text('payload')->nullable();           // cifrado
            $table->decimal('total', 14, 2)->nullable();    // el total del pedido al pedirlo
            $table->decimal('discount', 14, 2)->nullable(); // el descuento del pago anticipado
            $table->string('currency', 3)->nullable();
            $table->char('message_id', 26)->nullable();    // la pregunta con los botones
            $table->string('reason', 64)->nullable();      // por qué falló o venció
            $table->timestamp('expires_at')->nullable();
            $table->timestamp('answered_at')->nullable();
            $table->timestamp('done_at')->nullable();
            $table->timestamps();
            $table->index(['workspace_id', 'order_id', 'kind', 'status'], 'order_actions_ws_order_idx');
            $table->index(['status', 'expires_at'], 'order_actions_status_expires_idx');
            $table->index(['workspace_id', 'kind', 'created_at'], 'order_actions_ws_kind_created_idx');
            $table->index(['workspace_id', 'contact_id'], 'order_actions_ws_contact_idx');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('order_actions');
    }
};
