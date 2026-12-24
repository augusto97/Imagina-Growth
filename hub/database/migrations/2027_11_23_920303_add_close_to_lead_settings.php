<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Los ajustes de lo que pasa al cerrar o dejar un lead (0.92.0, docs/diseno/venta-en-el-chat.md §4 y §5).
 *
 * - `lost_reasons`: `{on, list: [{key, label, off?}]}`. Null: la lista de fábrica, apagada; al perder uno se escribe el motivo, como antes.
 * - `ask_outcome`: preguntar «¿Cómo te fue?» al terminar una llamada o una tarea.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('lead_settings', function (Blueprint $table) {
            $table->json('lost_reasons')->nullable()->after('assistant');
            $table->boolean('ask_outcome')->default(true)->after('lost_reasons');
        });
    }

    public function down(): void
    {
        Schema::table('lead_settings', function (Blueprint $table) {
            $table->dropColumn(['lost_reasons', 'ask_outcome']);
        });
    }
};
