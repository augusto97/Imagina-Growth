<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * El identificador que manda el panel al cobrar (0.84.0): si la respuesta se pierde y se toca otra vez, es el mismo cobro y
 * no otro. Y el índice de la revisión: los que están por vencer y los que vencieron hace poco.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('payment_links', function (Blueprint $table) {
            $table->uuid('client_id')->nullable();
            $table->unique(['workspace_id', 'client_id'], 'payment_links_ws_client_unique');
            $table->index(['status', 'expires_at'], 'payment_links_status_expires_idx');
        });
    }

    public function down(): void
    {
        Schema::table('payment_links', function (Blueprint $table) {
            $table->dropIndex('payment_links_status_expires_idx');
            $table->dropUnique('payment_links_ws_client_unique');
            $table->dropColumn('client_id');
        });
    }
};
