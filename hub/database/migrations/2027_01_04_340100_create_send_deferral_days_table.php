<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
 * Reglas de envío a la vista (0.34.0, revisión de módulos M10): cuántos mensajes se aplazaron cada día y por qué
 * (horario legal, domingo, festivo, límite de frecuencia o tope de la cuenta). Un contador por espacio de trabajo, día
 * local y motivo, sin datos de las personas. El aplazamiento deja el mensaje esperando; aquí solo queda la cuenta.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('send_deferral_days', function (Blueprint $table) {
            $table->id();
            $table->char('workspace_id', 26);
            $table->date('day');
            $table->string('reason', 40);
            $table->unsignedInteger('n')->default(0);
            $table->unique(['workspace_id', 'day', 'reason']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('send_deferral_days');
    }
};
