<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * «Y además» de una respuesta rápida (0.88.0, docs/diseno/equipo-en-orden.md §2.3) en un envío que se puede deshacer (§8.1): cuál se usó,
 * para hacerlo cuando el mensaje sale de verdad (`Actions\HeldSends::after`) y para volver a ponerla en el editor si se deshace.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('inbox_held_sends', function (Blueprint $table) {
            $table->char('quick_reply_id', 26)->nullable()->after('keep_ai');
        });
    }

    public function down(): void
    {
        Schema::table('inbox_held_sends', function (Blueprint $table) {
            $table->dropColumn('quick_reply_id');
        });
    }
};
