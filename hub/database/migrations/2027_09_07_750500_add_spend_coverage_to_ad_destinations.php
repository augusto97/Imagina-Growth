<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Qué días de gasto hay de cada cuenta de anuncios (0.75.0, modelo-de-datos.md §7): los importados sin huecos van de
 * `spend_from` a `spend_through`. Sin esto, con tres días de gasto el retorno de un mes salía diez veces más alto. Las
 * cuentas que ya estaban quedan vacías y se rellenan solas una vez (`igr:ad-spend:import --pending`).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('ad_destinations', function (Blueprint $table) {
            $table->string('spend_account', 64)->nullable()->after('last_delivered_at'); // si cambia la cuenta, se empieza de nuevo
            $table->date('spend_from')->nullable()->after('spend_account');
            $table->date('spend_through')->nullable()->after('spend_from');
            $table->timestamp('spend_tried_at')->nullable()->after('spend_through');
            $table->timestamp('spend_filled_at')->nullable()->after('spend_tried_at');    // ya se trajo la historia
            $table->string('spend_error', 500)->nullable()->after('spend_filled_at');
        });
    }

    public function down(): void
    {
        Schema::table('ad_destinations', function (Blueprint $table) {
            $table->dropColumn(['spend_account', 'spend_from', 'spend_through', 'spend_tried_at', 'spend_filled_at', 'spend_error']);
        });
    }
};
