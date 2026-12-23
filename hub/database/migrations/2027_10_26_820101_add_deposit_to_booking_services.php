<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Anticipos (0.82.0, docs/diseno/anticipos-citas.md §2): cuánto se paga para reservar un servicio que se paga antes. De
 * fábrica `full`: los servicios que ya cobran siguen cobrando todo.
 *
 * - `deposit_type`: `full` (todo), `percent` (un porcentaje del precio) o `fixed` (un valor fijo).
 * - `deposit_value`: el porcentaje (10 a 90) o el valor; null con `full`.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('booking_services', function (Blueprint $table) {
            $table->string('deposit_type', 8)->default('full');
            $table->decimal('deposit_value', 18, 2)->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('booking_services', function (Blueprint $table) {
            $table->dropColumn(['deposit_type', 'deposit_value']);
        });
    }
};
