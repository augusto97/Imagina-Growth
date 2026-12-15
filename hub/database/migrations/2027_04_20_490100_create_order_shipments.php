<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Envíos (0.49.0, competencia-funciones-2026-12.md, modulos.md M09 y M11).
 *
 * `order_shipments`: la guía de un pedido y en qué va, venga del plugin de seguimiento de la tienda (`shipment.updated`,
 * plugin 0.1.17) o solo del estado del pedido en WooCommerce. `events` (cifrado) guarda la historia corta del envío
 * (estado, detalle y hora); `notified` (JSON) los estados que ya se avisaron, para no avisar dos veces. Sin datos
 * personales en claro: el número de guía no lo es.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('order_shipments', function (Blueprint $table) {
            $table->char('id', 26)->primary();
            $table->char('workspace_id', 26);
            $table->char('site_id', 26)->nullable();
            $table->char('order_id', 26)->nullable();          // null: la guía llegó antes que el pedido
            $table->string('order_external_id', 64)->nullable();
            $table->string('order_number', 64)->nullable();
            $table->char('contact_id', 26)->nullable();
            $table->string('carrier', 100)->nullable();
            $table->string('tracking_number', 100)->nullable();
            $table->string('tracking_key', 100)->nullable();  // el número en mayúsculas y sin espacios, para buscar
            $table->string('tracking_url', 2048)->nullable();
            $table->string('status', 20)->default('created');
            $table->string('status_detail', 200)->nullable();
            $table->string('source', 12);                    // store | status
            $table->text('events')->nullable();              // cifrado: [{status, detail, at, source}]
            $table->json('notified')->nullable();            // {status: hora}
            $table->timestamp('last_event_at')->nullable();
            $table->timestamp('shipped_at')->nullable();
            $table->timestamp('delivered_at')->nullable();
            $table->timestamps();
            $table->index(['workspace_id', 'order_id'], 'order_shipments_ws_order_idx');
            $table->index(['workspace_id', 'tracking_key'], 'order_shipments_ws_tracking_idx');
            $table->index(['workspace_id', 'contact_id'], 'order_shipments_ws_contact_idx');
            $table->index(['workspace_id', 'status', 'updated_at'], 'order_shipments_ws_status_idx');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('order_shipments');
    }
};
