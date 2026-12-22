<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * «Cobros» (0.81.0, modulos.md M11): qué enlaces hay que revisar y cuándo se recordaron.
 *
 * - `review_reason`: `short` (llegó un pago por menos) o `duplicate` (pagaron dos veces); null cuando no hay nada que mirar.
 * - `received_amount`: lo que ha entrado de un enlace que no se completó.
 * - `reminded_at`: el último «Recordar»; uno por enlace y por día.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('payment_links', function (Blueprint $table) {
            $table->string('review_reason', 12)->nullable();
            $table->decimal('received_amount', 14, 2)->nullable();
            $table->timestamp('reminded_at')->nullable();
            // La lista de «Cobros» va del más nuevo al más viejo: el ID ya viene ordenado por fecha.
            $table->index(['workspace_id', 'id'], 'payment_links_ws_id_idx');
        });
    }

    public function down(): void
    {
        Schema::table('payment_links', function (Blueprint $table) {
            $table->dropIndex('payment_links_ws_id_idx');
            $table->dropColumn(['review_reason', 'received_amount', 'reminded_at']);
        });
    }
};
