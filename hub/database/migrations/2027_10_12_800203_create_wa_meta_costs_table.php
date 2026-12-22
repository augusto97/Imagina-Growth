<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Lo que Meta dice que cobra por los mensajes de cada número de WhatsApp en el mes (0.80.0, «Consumo»). Por teléfono y no
 * por cuenta conectada: si el número se vuelve a conectar, el mes no se cuenta dos veces ni pierde su historia.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('wa_meta_costs', function (Blueprint $table) {
            $table->id();
            $table->char('workspace_id', 26);
            $table->string('phone', 20);
            $table->char('month', 7);
            $table->unsignedInteger('messages')->default(0);
            $table->decimal('cost', 14, 4)->nullable(); // null: Meta no la muestra (la cuenta paga por medio de un socio)
            $table->char('currency', 3)->nullable();
            $table->timestamp('synced_at');
            $table->unique(['workspace_id', 'phone', 'month']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('wa_meta_costs');
    }
};
