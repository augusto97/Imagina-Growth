<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * El libro de las sesiones de cada paquete comprado (0.83.0, docs/diseno/paquetes-sesiones.md §6.1): nada se cambia ni se borra, solo
 * se agrega. Lo disponible es la suma de `amount`. Lo escribe solo `PackageLedger`.
 *
 * - `kind`: purchase | use | return | adjust | expire | refund. `amount`: con signo (usar una sesión es -1).
 * - Índice único (`appointment_id`, `kind`): una cita descuenta y devuelve una sola vez.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('package_movements', function (Blueprint $table) {
            $table->char('id', 26)->primary();
            $table->char('workspace_id', 26);
            $table->char('purchase_id', 26);
            $table->string('kind', 10);
            $table->smallInteger('amount');
            $table->char('appointment_id', 26)->nullable();
            $table->char('user_id', 26)->nullable();
            $table->text('reason')->nullable();
            $table->timestamp('created_at')->nullable();
            $table->unique(['appointment_id', 'kind'], 'package_movements_once');
            $table->index('purchase_id', 'package_movements_book');
            $table->index('workspace_id', 'package_movements_workspace');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('package_movements');
    }
};
