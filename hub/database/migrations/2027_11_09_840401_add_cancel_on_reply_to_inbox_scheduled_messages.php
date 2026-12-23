<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** «Cancelar si el cliente escribe antes» en «Enviar más tarde» (0.84.0, modulos.md M11). Lo ya programado sale como antes. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('inbox_scheduled_messages', function (Blueprint $table) {
            $table->boolean('cancel_on_reply')->default(false)->after('keep_ai');
        });
    }

    public function down(): void
    {
        Schema::table('inbox_scheduled_messages', function (Blueprint $table) {
            $table->dropColumn('cancel_on_reply');
        });
    }
};
