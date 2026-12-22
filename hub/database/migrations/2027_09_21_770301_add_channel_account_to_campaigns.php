<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * El número de WhatsApp desde el que sale una campaña (0.77.0, modelo-de-datos.md §5). Vacío = automático: el del último
 * chat con cada persona y, si no, el principal (`WhatsAppSender`). Las campañas que ya estaban quedan en automático.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('campaigns', function (Blueprint $table) {
            $table->char('channel_account_id', 26)->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('campaigns', function (Blueprint $table) {
            $table->dropColumn('channel_account_id');
        });
    }
};
