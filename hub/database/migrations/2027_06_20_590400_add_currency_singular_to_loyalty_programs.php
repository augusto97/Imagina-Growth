<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * El nombre de los puntos en singular (0.59.0, modulos.md M13): «1 punto» y no «1 Puntos». Nulo = el que sugiere
 * `Loyalty\Support\PointsName::suggest` a partir del plural.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('loyalty_programs', function (Blueprint $table) {
            $table->string('currency_singular', 60)->nullable()->after('currency_name');
        });
    }

    public function down(): void
    {
        Schema::table('loyalty_programs', function (Blueprint $table) {
            $table->dropColumn('currency_singular');
        });
    }
};
