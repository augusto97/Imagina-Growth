<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Los datos que escribió quien llenó el formulario de PQR (0.91.0, docs/diseno/casos-pqr-ayuda.md §5): nombre, correo y teléfono, cifrados.
 * Nadie comprobó que sean suyos, así que no cambian la ficha de un contacto que ya existe: quedan aquí, para que el equipo sepa a nombre de
 * quién llegó y para reconocer a quien perdió su enlace.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('support_cases', function (Blueprint $table) {
            $table->text('sender')->nullable()->after('known');
        });
    }

    public function down(): void
    {
        Schema::table('support_cases', function (Blueprint $table) {
            $table->dropColumn('sender');
        });
    }
};
