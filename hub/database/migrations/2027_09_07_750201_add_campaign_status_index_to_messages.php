<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
 * 0.75.0: una campaña no se cierra mientras tenga mensajes en la fila o aplazados. Se pregunta cada minuto por campaña en
 * envío, y al pausarla, reanudarla y ver su avance: sin este índice recorría todos sus mensajes.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('messages', function (Blueprint $table) {
            $table->index(['workspace_id', 'campaign_id', 'status'], 'messages_ws_campaign_status');
        });
    }

    public function down(): void
    {
        Schema::table('messages', function (Blueprint $table) {
            $table->dropIndex('messages_ws_campaign_status');
        });
    }
};
