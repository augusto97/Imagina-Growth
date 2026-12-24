<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * El embudo que se llena solo (0.92.0, docs/diseno/venta-en-el-chat.md §4, §6 y §10).
 *
 * - `lost_reason_key`: el motivo de la lista del negocio (`Close\LostReasons`). `lost_reason`, lo que se escribe, queda como detalle.
 * - `lost_reason_batch`: si el motivo salió de agrupar los textos viejos, de qué vez: con eso se deshace.
 * - `status_line` (cifrada): en qué quedó la conversación, como dato y con su fecha; la frase se escribe al mostrarla (`Close\StatusLine`).
 * - `proposals` (cifrada): lo que la IA leyó en el chat y nadie ha confirmado (el motivo y los campos propios), con la frase de donde salió.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('leads', function (Blueprint $table) {
            $table->string('lost_reason_key', 40)->nullable()->after('lost_reason');
            $table->char('lost_reason_batch', 26)->nullable()->after('lost_reason_key');
            $table->text('status_line')->nullable()->after('next_step_at');
            $table->text('proposals')->nullable()->after('status_line');
            $table->index(['workspace_id', 'lost_at', 'lost_reason_key'], 'leads_lost_reason_idx');
            $table->index(['workspace_id', 'lost_reason_batch'], 'leads_lost_batch_idx');
        });
    }

    public function down(): void
    {
        Schema::table('leads', function (Blueprint $table) {
            $table->dropIndex('leads_lost_reason_idx');
            $table->dropIndex('leads_lost_batch_idx');
            $table->dropColumn(['lost_reason_key', 'lost_reason_batch', 'status_line', 'proposals']);
        });
    }
};
