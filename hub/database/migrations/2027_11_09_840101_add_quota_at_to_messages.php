<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
 * 0.84.0: una promoción cuenta en el cupo de la persona el día en que sale, no el día en que se preparó. `quota_at` es el
 * momento al que se mudó su cupo cuando salió otro día (la noche, el tope de un dominio nuevo o del número, una campaña en
 * pausa que se reanudó); null = el de siempre, `queued_at`. Con él se devuelve el cupo del día correcto si al final no llega.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('messages', function (Blueprint $table) {
            $table->timestamp('quota_at')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('messages', function (Blueprint $table) {
            $table->dropColumn('quota_at');
        });
    }
};
