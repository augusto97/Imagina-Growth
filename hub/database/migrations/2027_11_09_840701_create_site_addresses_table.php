<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Las otras direcciones desde las que llegaron datos con las claves de una tienda (0.84.0, docs/api-connector.md §4.5): casi
 * siempre una copia de prueba o la tienda que cambió de dominio. Lo que llega de una dirección sin respuesta no se aplica:
 * queda en `site_held_batches` hasta que el dueño diga qué es.
 *
 * - `address`: sin esquema, `www.` ni barra final (`staging.tienda.co`, `tienda.co/copia`); `address_key` es su huella.
 * - `status`: pending (sin respuesta) | copy (copia de prueba: no entra nada) | allowed (también es la tienda) | current (la
 *   tienda se mudó aquí) | former (la que tenía antes de mudarse).
 * - `held_events` y `held_bytes`: lo que hay guardado hoy. `lost_events` y `lost_from`: lo que se borró sin aplicar (venció
 *   sin respuesta o se dijo que era una copia) y desde qué fecha, para volver a pedirlo si la respuesta cambia.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('site_addresses', function (Blueprint $table) {
            $table->char('id', 26)->primary();
            $table->char('workspace_id', 26);
            $table->char('site_id', 26);
            $table->string('address', 255);
            $table->char('address_key', 64);
            $table->string('url', 255);
            $table->string('environment', 20)->nullable();
            $table->string('status', 10)->default('pending');
            $table->unsignedInteger('held_events')->default(0);
            $table->unsignedBigInteger('held_bytes')->default(0);
            $table->unsignedInteger('lost_events')->default(0);
            $table->timestamp('lost_from')->nullable();
            $table->timestamp('first_seen_at');
            $table->timestamp('last_seen_at')->nullable();
            $table->timestamp('former_at')->nullable();
            $table->timestamp('alerted_at')->nullable();
            $table->timestamp('decided_at')->nullable();
            $table->char('decided_by', 26)->nullable();
            $table->timestamps();
            $table->unique(['site_id', 'address_key'], 'site_addresses_key');
            $table->index(['workspace_id', 'status'], 'site_addresses_status');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('site_addresses');
    }
};
