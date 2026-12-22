<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * El enlace de pago de una hora apartada (0.79.0, docs/diseno/acciones-chat-citas-pago.md §8.2 y §10): `booking_id` es el
 * del apartado, que también es el de la cita, y `processing_at` es cuándo la pasarela avisó que el pago está en proceso
 * (PSE). `created_via` acepta además `booking`.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('payment_links', function (Blueprint $table) {
            $table->char('booking_id', 26)->nullable();
            $table->timestamp('processing_at')->nullable();
            $table->index(['workspace_id', 'booking_id'], 'payment_links_booking');
        });
    }

    public function down(): void
    {
        Schema::table('payment_links', function (Blueprint $table) {
            $table->dropIndex('payment_links_booking');
            $table->dropColumn(['booking_id', 'processing_at']);
        });
    }
};
