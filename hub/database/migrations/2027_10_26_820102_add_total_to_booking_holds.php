<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Anticipos (0.82.0, docs/diseno/anticipos-citas.md §5.2): el precio completo de una hora que se aparta con una parte.
 * `price` sigue siendo lo que cobra el enlace. Null: el enlace cobra todo (también todas las de antes).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('booking_holds', function (Blueprint $table) {
            $table->decimal('total', 18, 2)->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('booking_holds', function (Blueprint $table) {
            $table->dropColumn('total');
        });
    }
};
