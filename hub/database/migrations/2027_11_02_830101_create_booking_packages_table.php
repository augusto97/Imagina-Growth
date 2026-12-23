<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Paquetes de sesiones (0.83.0, docs/diseno/paquetes-sesiones.md §2 y §7): lo que vende el negocio («10 clases de yoga»). Cambiar
 * un paquete no toca lo ya vendido: cada compra guarda su copia (`package_purchases`).
 *
 * - `service_ids`: los servicios que descuentan una sesión.
 * - `valid_days`: cuántos días dura desde la compra; null, no vence.
 * - `return_hours`: con cuánta anticipación cancela para recuperar la sesión; null, no la recupera.
 * - `book_after_expiry`: si una cita puede quedar después del vencimiento.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('booking_packages', function (Blueprint $table) {
            $table->char('id', 26)->primary();
            $table->char('workspace_id', 26);
            $table->string('name', 120);
            $table->json('service_ids');
            $table->unsignedSmallInteger('sessions');
            $table->decimal('price', 18, 2);
            $table->unsignedSmallInteger('valid_days')->nullable();
            $table->unsignedSmallInteger('return_hours')->nullable();
            $table->boolean('book_after_expiry')->default(false);
            $table->boolean('on_page')->default(true);
            $table->boolean('on_chat')->default(true);
            $table->string('offer_when', 300)->nullable();
            $table->boolean('active')->default(true);
            $table->timestamp('archived_at')->nullable();
            $table->timestamps();
            $table->index(['workspace_id', 'archived_at'], 'booking_packages_list');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('booking_packages');
    }
};
