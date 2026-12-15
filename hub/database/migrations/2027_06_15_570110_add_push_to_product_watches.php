<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * «Avísame» por el navegador (0.57.0, modulos.md M16).
 *
 * Una vigilancia con `channel = push` llega con la suscripción del navegador (`push_subscription_id`) y puede no tener
 * contacto: quien la pidió no dejó correo ni WhatsApp. Por eso `contact_id` pasa a ser opcional.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('product_watches', function (Blueprint $table) {
            $table->char('contact_id', 26)->nullable()->change();
            $table->char('push_subscription_id', 26)->nullable()->after('contact_id');
            $table->index(['workspace_id', 'push_subscription_id'], 'product_watches_ws_push_idx');
        });
    }

    public function down(): void
    {
        Schema::table('product_watches', function (Blueprint $table) {
            $table->dropIndex('product_watches_ws_push_idx');
            $table->dropColumn('push_subscription_id');
        });
    }
};
