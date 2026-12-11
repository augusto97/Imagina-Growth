<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Lote 0.28.0 «WhatsApp de punta a punta en los mensajes» (revisión M1, modulos.md M09).
 *
 * - `flows.waiting_since`: el flujo se prendió desde una estrategia o la biblioteca y espera que Meta apruebe sus textos
 *   de WhatsApp; se activa solo cuando todos quedan aprobados (`ActivateWaitingFlows`). Null: no espera nada.
 * - `flows.waiting_reason`: por qué no se pudo activar todavía (Meta rechazó un texto, falta un canal…), en palabras.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('flows', function (Blueprint $table) {
            $table->timestamp('waiting_since')->nullable()->after('activated_at');
            $table->string('waiting_reason', 500)->nullable()->after('waiting_since');
            $table->index(['status', 'waiting_since']);
        });
    }

    public function down(): void
    {
        Schema::table('flows', function (Blueprint $table) {
            $table->dropIndex(['status', 'waiting_since']);
            $table->dropColumn(['waiting_since', 'waiting_reason']);
        });
    }
};
