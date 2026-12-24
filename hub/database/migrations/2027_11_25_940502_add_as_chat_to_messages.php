<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
 * 0.94.0 (docs/diseno/reglas-y-ritmo.md §7): el WhatsApp de una automatización que, con el chat abierto, salió como mensaje del chat y no
 * como plantilla (`OpenChatMessage`). Meta lo cobra como un mensaje del chat; `kind` sigue diciendo qué es para el consentimiento, el
 * horario, la frecuencia y los resultados. Consumo lo cuenta entre los mensajes del chat.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('messages', function (Blueprint $table) {
            $table->boolean('as_chat')->default(false);
        });
    }

    public function down(): void
    {
        Schema::table('messages', function (Blueprint $table) {
            $table->dropColumn('as_chat');
        });
    }
};
