<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Un paquete que compró una persona (0.83.0, docs/diseno/paquetes-sesiones.md §6 y §7), con su copia de lo que compró: nombre,
 * servicios, sesiones, precio, vencimiento y regla de cancelación.
 *
 * - `remaining`: las sesiones disponibles. Es una copia del libro (`package_movements`) y la escribe solo `PackageLedger`.
 * - `price`: lo que se le cobró. `counts` = false: es de antes de usar la plataforma y no suma como venta (sin cobro asociado).
 * - `expires_at`: el final del día en que vence, en la zona del negocio; null, no vence (o todavía no la paga).
 * - `expiring_mark`: el último aviso de «por vencer» que ya salió (30, 15, 7, 3 o 1 días).
 * - `client_id`: el del formulario; repetirlo no vende otra vez.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('package_purchases', function (Blueprint $table) {
            $table->char('id', 26)->primary();
            $table->char('workspace_id', 26);
            $table->char('package_id', 26);
            $table->char('contact_id', 26);
            $table->char('payment_link_id', 26)->nullable();
            $table->string('name', 120);
            $table->json('service_ids');
            $table->unsignedSmallInteger('sessions');
            $table->decimal('price', 18, 2);
            $table->char('currency', 3);
            $table->unsignedSmallInteger('valid_days')->nullable();
            $table->unsignedSmallInteger('return_hours')->nullable();
            $table->boolean('book_after_expiry')->default(false);
            $table->unsignedSmallInteger('remaining')->default(0);
            $table->string('status', 10)->default('pending');
            $table->boolean('counts')->default(true);
            $table->string('via', 10);
            $table->string('method', 40)->nullable();
            $table->text('note')->nullable();
            $table->timestamp('paid_at')->nullable();
            $table->timestamp('expires_at')->nullable();
            $table->unsignedTinyInteger('expiring_mark')->nullable();
            $table->decimal('refunded_amount', 18, 2)->nullable();
            $table->timestamp('refunded_at')->nullable();
            $table->char('created_by', 26)->nullable();
            $table->char('client_id', 36)->nullable();
            $table->timestamps();
            $table->unique(['workspace_id', 'client_id'], 'package_purchases_client');
            $table->index(['contact_id', 'status'], 'package_purchases_contact');
            $table->index(['workspace_id', 'status', 'expires_at'], 'package_purchases_list');
            $table->index(['status', 'expires_at'], 'package_purchases_due');
            $table->index('package_id', 'package_purchases_package');
            $table->index('payment_link_id', 'package_purchases_link');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('package_purchases');
    }
};
