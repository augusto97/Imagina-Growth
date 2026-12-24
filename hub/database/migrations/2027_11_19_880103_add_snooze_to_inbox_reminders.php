<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * «Posponer» un chat (0.88.0, docs/diseno/equipo-en-orden.md §2.2) usa «Recuérdame»: `inbox_reminders.snooze` marca los que tienen el chat
 * en espera hasta esa hora. Hay uno por chat (posponer otra vez cambia la hora), el aviso le llega a quien lo tenga en ese momento y, si
 * alguien ya reabrió o cerró el chat, no hace nada.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('inbox_reminders', function (Blueprint $table) {
            $table->boolean('snooze')->default(false)->after('cancel_on_reply');
        });
    }

    public function down(): void
    {
        Schema::table('inbox_reminders', function (Blueprint $table) {
            $table->dropColumn('snooze');
        });
    }
};
